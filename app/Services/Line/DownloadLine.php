<?php

namespace App\Services\Line;

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Jobs\StartDownloadsJob;
use App\Models\DownloadGroup;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Settings\MaintenanceSettings;
use App\Support\DownloadCancelledException;
use App\Support\LinkKey;
use Carbon\CarbonInterface;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The line downloads wait in. Each site has a lane of its own (see
 * LaneResolver), and its next link goes to a worker only when the site has a
 * free slot: running downloads take one each, and so does the wait after
 * every download that ended. A site that refuses a download for asking too
 * often is paused.
 *
 * A download is a queue_items row: queued (waiting), starting (handed to a
 * worker), downloading, cancelling, and failed or skipped at the end. Every
 * time it is handed to a worker it gets a new run token, and only the job
 * holding that token can change the row. So a job that was given up on and
 * still runs does nothing.
 *
 * The downloads of a pasted list or a playlist form a group. They wait behind
 * the links the user adds one by one, and one that failed stays until it is
 * retried or dismissed.
 *
 * @phpstan-type DownloadRow array{id: string, url: string, method: string, status: string, added_at: ?string, progress: ?float, album_progress: ?string, error: ?string, group_id: ?int}
 */
class DownloadLine
{
    use DetectsConcurrencyErrors;

    public const PRIORITY_USER = 0;

    public const PRIORITY_GROUP = 5;

    public const PRIORITY_BACKGROUND = 10;

    /** How often a site may refuse one link before the link fails. */
    public const MAX_PAUSES = 3;

    /**
     * How often a download may be interrupted while it runs before it fails.
     * One that kills its worker each time would otherwise start again for
     * ever, and hold up its site.
     */
    private const MAX_INTERRUPTIONS = 3;

    private const PAUSE_SECONDS = 3600;

    private const PAUSE_EXTRA_SECONDS = 900;

    /**
     * How long the lock lives, and how long to wait for it. A process that
     * dies holding the lock leaves it behind until it expires. finish() and
     * recover() wait longer than that. Should finish() give up, the outcome
     * would be lost and the download would run again; recover() runs only
     * once, after a restart that may have left the lock behind. start() and
     * recoverStale() can give up, as they are called every minute; resume(),
     * cancel() and cancelAll() are buttons to press again.
     */
    private const LOCK_SECONDS = 15;

    private const LOCK_WAIT_SECONDS = 10;

    private const LONG_LOCK_WAIT_SECONDS = 20;

    /** The statuses of a download that takes up one of its site's slots. */
    private const RUNNING = ['starting', 'downloading', 'cancelling'];

    /** The statuses of one that is over, and kept only for its message. */
    private const ENDED = ['failed', 'skipped'];

    /** How old a running download's last sign of life gets before isCancelled() renews it. */
    private const SIGN_OF_LIFE_SECONDS = 30;

    /** How old it gets before recoverStale() takes the download for interrupted. */
    private const STALE_MINUTES = 30;

    /**
     * The same for a download that was handed to a worker, but not begun. Its
     * job may be waiting for a free worker, or be one the queue only hands
     * out again after its retry_after (config/queue.php), so longer than that.
     */
    private const STALE_STARTING_HOURS = 3;

    /** What a link keeps when it goes back to waiting; the rest of its meta is the progress of the run that ended. */
    private const LASTING_META = ['extra_args', 'combine_args', 'tags', 'restore_media_id', 'throttled', 'interrupted'];

    /**
     * Put a link in line. Call start() after it, once for any number of links.
     *
     * @param  list<string>  $tags  for what it saves
     */
    public function add(string $id, string $url, DownloadOptions $options, int $priority = self::PRIORITY_USER, ?int $restoreMediaId = null, array $tags = []): void
    {
        $this->addRow($id, $url, $options, $priority, $restoreMediaId, $tags);
    }

    /**
     * Put $urls in line as one group. Call start() after it. A link that is
     * in line already isn't added again, but gets $tags too.
     *
     * @param  list<string>  $urls
     * @param  list<string>  $tags  for what they save
     * @param  array{0: string, 1: string}|null  $run  id and run token of the download that adds them
     * @return int how many were added
     *
     * @throws DownloadCancelledException when that download was cancelled: nothing is added then
     * @throws LockTimeoutException when the line stays busy: nothing is added then
     * @throws \PDOException when SQLite itself stays locked: nothing is added then
     */
    public function addGroup(string $name, array $urls, DownloadOptions $options, array $tags = [], ?array $run = null): int
    {
        return $this->locked(function () use ($name, $urls, $options, $tags, $run): int {
            if ($run !== null && $this->isCancelled(...$run)) {
                throw new DownloadCancelledException;
            }

            $inLine = $this->keysInLine();
            $new = [];
            foreach ($urls as $url) {
                $key = LinkKey::of($url);
                if (isset($inLine[$key])) {
                    $this->addTags($inLine[$key], $tags);
                } else {
                    $new[$key] ??= $url;
                }
            }

            if ($new !== []) {
                $group = DownloadGroup::query()->create(['name' => $name]);
                foreach ($new as $url) {
                    $this->addRow((string) Str::uuid(), $url, $options, self::PRIORITY_GROUP, null, $tags, $group->id);
                }
            }

            return count($new);
        }, self::LONG_LOCK_WAIT_SECONDS);
    }

    /**
     * @param  list<string>  $tags
     */
    private function addRow(string $id, string $url, DownloadOptions $options, int $priority, ?int $restoreMediaId, array $tags, ?int $groupId = null): void
    {
        $meta = $options->toArray();
        if ($tags !== []) {
            $meta['tags'] = $tags;
        }
        if ($restoreMediaId !== null) {
            $meta['restore_media_id'] = $restoreMediaId;
        }

        QueueItem::query()->create([
            'queue_id' => $id,
            'type' => 'download',
            'url' => $url,
            'method' => 'auto',
            'status' => 'queued',
            'priority' => $priority,
            'meta' => $meta,
            'download_group_id' => $groupId,
        ]);
    }

    /**
     * @param  list<string>  $tags
     */
    private function addTags(int $rowId, array $tags): void
    {
        $item = $tags === [] ? null : $this->downloads()->find($rowId);
        $item?->update(['meta' => ['tags' => array_values(array_unique([...$item->meta['tags'] ?? [], ...$tags]))] + $item->meta]);
    }

    /**
     * The tags for what a run saves. Ask before finish(), which can remove
     * the row.
     *
     * @return list<string>
     */
    public function tags(string $id): array
    {
        return $this->downloads()->where('queue_id', $id)->first()->meta['tags'] ?? [];
    }

    /**
     * The links that wait or run, by what tells them apart (LinkKey), each
     * with its row's id. Restores don't count: they are for a file that is
     * missing.
     *
     * @return array<string, int>
     */
    public function keysInLine(): array
    {
        return $this->downloads()->toBase()
            ->whereIn('status', ['queued', 'starting', 'downloading'])
            ->whereNull('meta->restore_media_id')
            ->pluck('id', 'url')
            ->mapWithKeys(fn (int $id, string $url): array => [LinkKey::of($url) => $id])
            ->all();
    }

    /**
     * Try a group's failed download again, in its group.
     *
     * @return bool whether there was one
     *
     * @throws LockTimeoutException when the line stays busy: nothing is changed then
     * @throws \PDOException when SQLite itself stays locked: nothing is changed then
     */
    public function retryInGroup(string $url, int $priority = self::PRIORITY_USER): bool
    {
        $found = $this->locked(function () use ($url, $priority): bool {
            $item = $this->downloads()->whereNotNull('download_group_id')->where('status', 'failed')->where('url', $url)->first();
            if ($item === null) {
                return false;
            }

            if ($this->has($url)) {
                // It was added again since: that one is the retry.
                $item->delete();

                return true;
            }

            $this->putBack($item);
            // A fresh start: what went wrong before doesn't count any more.
            $item->update(['priority' => $priority, 'meta' => Arr::except($item->meta, ['throttled', 'interrupted'])]);

            return true;
        });

        $this->start();

        return $found;
    }

    /**
     * Cancel what waits and runs of a group. Its failed ones stay.
     *
     * @return array{stopping: int, cancelled: int}
     *
     * @throws LockTimeoutException when the line stays busy: nothing is cancelled then
     * @throws \PDOException when SQLite itself stays locked: nothing is cancelled then
     */
    public function cancelGroup(int $groupId): array
    {
        $found = $this->locked(function () use ($groupId): array {
            // Whoever cancels it needs no summary.
            DownloadGroup::query()->whereKey($groupId)->whereNull('reported_at')->update(['reported_at' => now()]);
            $this->stopRetries($this->downloads()->where('download_group_id', $groupId)->where('status', 'failed')->select('url'), ['pending']);

            return $this->cancelRows(fn (): Builder => $this->downloads()->where('download_group_id', $groupId));
        });

        $this->start();

        return $found;
    }

    /**
     * Remove the messages of a group's failed downloads. Their automatic
     * retries go on.
     */
    public function dismissGroup(int $groupId): void
    {
        $this->downloads()->where('download_group_id', $groupId)->whereIn('status', self::ENDED)->delete();
    }

    /**
     * The groups that have downloads in line or failed ones, oldest first,
     * each with its first $failures failed downloads.
     *
     * @return list<array{id: int, name: string, added_at: ?string, done: int, skipped: int, running: int, waiting: int, failed: int, failures: list<DownloadRow>}>
     */
    public function groups(int $failures): array
    {
        $groups = DownloadGroup::query()->orderBy('id')->get();
        if ($groups->isEmpty()) {
            return [];
        }

        $counts = $this->downloads()->toBase()
            ->whereNotNull('download_group_id')
            ->select('download_group_id', 'status')
            ->selectRaw('count(*) as downloads')
            ->groupBy('download_group_id', 'status')
            ->get()
            ->groupBy('download_group_id')
            ->map(fn (Collection $rows): array => $rows->pluck('downloads', 'status')->all());

        return array_values($groups
            ->filter(fn (DownloadGroup $group): bool => isset($counts[$group->id]))
            ->map(fn (DownloadGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'added_at' => $group->created_at?->toISOString(),
                'done' => $group->done,
                'skipped' => $group->skipped,
                'running' => array_sum(Arr::only($counts[$group->id], self::RUNNING)),
                'waiting' => $counts[$group->id]['queued'] ?? 0,
                'failed' => $counts[$group->id]['failed'] ?? 0,
                'failures' => ($counts[$group->id]['failed'] ?? 0) === 0 ? [] : $this->rows($this->downloads()
                    ->where('download_group_id', $group->id)
                    ->where('status', 'failed')
                    ->limit($failures)),
            ])
            ->all());
    }

    /**
     * The groups that have ended since the last call, to be reported once,
     * whichever page asks first. Forgets those with nothing left to show.
     *
     * @return list<array{name: string, done: int, skipped: int, failed: int}>
     */
    public function endedGroups(): array
    {
        $ended = [];

        foreach (DownloadGroup::query()->orderBy('id')->get() as $group) {
            $rows = fn (): Builder => $this->downloads()->where('download_group_id', $group->id);
            if ($rows()->whereNotIn('status', self::ENDED)->exists()) {
                continue;
            }

            $failed = $rows()->where('status', 'failed')->count();

            if (DownloadGroup::query()->whereKey($group->id)->whereNull('reported_at')->update(['reported_at' => now()]) === 1) {
                $group->refresh();
                $ended[] = ['name' => $group->name, 'done' => $group->done, 'skipped' => $group->skipped, 'failed' => $failed];
            }

            // Asked again: a retry may have put a download back since.
            if ($failed === 0) {
                DownloadGroup::query()->whereKey($group->id)
                    ->whereNotIn('id', $this->downloads()->whereNotNull('download_group_id')->select('download_group_id'))
                    ->delete();
            }
        }

        return $ended;
    }

    /**
     * Hand every link that is due to a worker. Never throws because the line
     * is busy or the queue is down: whatever could not start stays in line for
     * the next call.
     */
    public function start(): void
    {
        try {
            $started = $this->locked($this->takeDue(...));
        } catch (LockTimeoutException|\PDOException $e) {
            $context = ['error' => $e->getMessage() ?: $e::class];

            if ($e instanceof LockTimeoutException || $this->causedByConcurrencyError($e)) {
                Log::warning('Could not look for downloads to start', $context);
            } else {
                Log::error('Could not look for downloads to start', $context);
            }

            return;
        }

        // Outside the lock: the sync queue runs the job right here, and the
        // job needs the lock too.
        foreach ($started as $item) {
            $this->handOver($item);
        }
    }

    /**
     * Start running a download that was handed to a worker: true when the row
     * is still this token's. One conditional update, so it needs no lock.
     */
    public function claim(string $id, string $token): bool
    {
        return $token !== '' && $this->downloads()
            ->where('queue_id', $id)
            ->where('run_token', $token)
            ->where('status', 'starting')
            ->update(['status' => 'downloading']) === 1;
    }

    /**
     * Merge $meta into a running download's row; never changes its status.
     * One conditional update that merges in the database, so it needs no lock
     * (yt-dlp reports progress all the time).
     *
     * @param  array<string, scalar>  $meta  plain values only: a null removes
     *                                       its key, and a value that can't be
     *                                       encoded replaces the whole meta
     */
    public function progress(string $id, string $token, array $meta): void
    {
        if ($token === '') {
            return;
        }

        $this->downloads()
            ->where('queue_id', $id)
            ->where('run_token', $token)
            ->where('status', 'downloading')
            ->update(Arr::prependKeysWith($meta, 'meta->'));
    }

    /**
     * Record how a run ended, start its site's wait, and start what is due.
     *
     * Returns the outcome applied, which isn't always the one reported: a
     * download being cancelled ends as Cancelled, and one refused for the
     * last time (MAX_PAUSES) as Failed. Null when the row isn't this run's any
     * more; the caller then records nothing.
     *
     * @throws LockTimeoutException when the line stays busy: nothing is recorded then
     * @throws \PDOException when SQLite itself stays locked: nothing is recorded then
     */
    public function finish(string $id, string $token, Outcome $outcome, ?string $message = null): ?Outcome
    {
        if ($token === '') {
            return null;
        }

        // Messages can quote a program's raw output, and the row's meta is JSON.
        $message = $message === null ? null : mb_scrub($message);

        $finished = $this->locked(function () use ($id, $token, $outcome, $message): ?array {
            $item = $this->downloads()
                ->where('queue_id', $id)
                ->where('run_token', $token)
                // Also one still starting: the queue can fail a job before
                // it runs.
                ->whereIn('status', self::RUNNING)
                ->first();
            if ($item === null) {
                return null;
            }

            $applied = $this->applyOutcome($item, $outcome, $message);
            $pauses = $outcome === Outcome::Throttled && $applied !== Outcome::Cancelled;

            return [$applied, $this->holdLane((string) $item->url, $pauses)];
        }, self::LONG_LOCK_WAIT_SECONDS);
        if ($finished === null) {
            return null;
        }

        [$applied, $laneFreeAt] = $finished;

        $this->start();
        $this->startAgainAt($laneFreeAt);

        return $applied;
    }

    /**
     * Take a waiting download out of the line, or have a running one stopped:
     * it keeps its slot until its job has seen it (see isCancelled()) and
     * calls finish(). A link cancelled before a worker began with it leaves no
     * wait behind, as the site was never asked for it.
     *
     * One that failed in the meantime is only a message by now, and is
     * removed; what is left to cancel is its automatic retry. When the
     * message is gone too, only $url tells which retry that is.
     *
     * @return array{stopping: int, cancelled: int} both 0 when nothing was left to cancel
     *
     * @throws LockTimeoutException when the line stays busy: nothing is cancelled then
     * @throws \PDOException when SQLite itself stays locked: nothing is cancelled then
     */
    public function cancel(string $id, ?string $url = null): array
    {
        $found = $this->locked(function () use ($id, $url): array {
            $row = fn (): Builder => $this->downloads()->where('queue_id', $id);
            $url = $row()->value('url') ?? $url;

            $found = $this->cancelRows($row);
            $ended = (int) $row()->whereIn('status', self::ENDED)->delete();
            // One that is retrying is in line under an id of its own.
            $retries = $this->stopRetries([$url], ['pending']);
            $found['cancelled'] += $ended ?: $retries;

            return $found;
        });

        $this->start();

        return $found;
    }

    /**
     * Remove the message of a download that ended. Its automatic retry goes on.
     */
    public function dismiss(string $id): void
    {
        $this->downloads()->where('queue_id', $id)->whereIn('status', self::ENDED)->delete();
    }

    /**
     * Cancel every waiting and running download.
     *
     * @return array{stopping: int, cancelled: int}
     *
     * @throws LockTimeoutException when the line stays busy: nothing is cancelled then
     * @throws \PDOException when SQLite itself stays locked: nothing is cancelled then
     */
    public function cancelAll(): array
    {
        $found = $this->locked(fn (): array => $this->cancelRows($this->downloads(...)));

        $this->start();

        return $found;
    }

    /**
     * Put every interrupted download back in line, in its old place, and drop
     * those that were being cancelled. One that was interrupted too often
     * (MAX_INTERRUPTIONS) fails instead. Only right while no worker runs. It
     * starts nothing; once start() does, each gets a new run token, so the
     * job the queue still holds for it does nothing.
     *
     * @return int how many are back in line
     *
     * @throws LockTimeoutException when the line stays busy: nothing is changed then
     * @throws \PDOException when SQLite itself stays locked: nothing is changed then
     */
    public function recover(): int
    {
        return $this->recoverRows($this->downloads(...), self::LONG_LOCK_WAIT_SECONDS);
    }

    /**
     * The same for the downloads that show no sign of life any more, as when
     * their worker was killed.
     *
     * @return int how many are back in line
     *
     * @throws LockTimeoutException when the line stays busy: nothing is changed then
     * @throws \PDOException when SQLite itself stays locked: nothing is changed then
     */
    public function recoverStale(): int
    {
        $stale = fn (): Builder => $this->downloads()->where(fn (Builder $query) => $query
            ->where(fn (Builder $begun) => $begun
                ->whereIn('status', ['downloading', 'cancelling'])
                ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES)))
            ->orWhere(fn (Builder $starting) => $starting
                ->where('status', 'starting')
                ->where('updated_at', '<', now()->subHours(self::STALE_STARTING_HOURS))));

        return $this->recoverRows($stale, self::LOCK_WAIT_SECONDS);
    }

    /**
     * Whether a job has to stop working on its download: it was cancelled, or
     * it isn't this run's any more. Asking also shows that the job is still
     * at work, in the row's updated_at.
     *
     * @throws \PDOException when the database can't answer
     */
    public function isCancelled(string $id, string $token): bool
    {
        $run = fn (): Builder => $this->downloads()
            ->where('queue_id', $id)
            ->where('run_token', $token)
            ->where('status', 'downloading');

        $row = $token === '' ? null : $run()->first();
        if ($row === null) {
            return true;
        }

        if ($row->updated_at < now()->subSeconds(self::SIGN_OF_LIFE_SECONDS)) {
            // The answer stands when this fails; the next call tries again.
            rescue(fn () => $run()->touch(), report: false);
        }

        return false;
    }

    /**
     * Whether a link waits in line or runs. One being cancelled doesn't count:
     * it won't be downloaded any more.
     */
    public function has(string $url): bool
    {
        return $this->downloads()
            ->where('url', $url)
            ->whereIn('status', ['queued', 'starting', 'downloading'])
            ->exists();
    }

    /**
     * How many downloads there are of each status that occurs.
     *
     * @return array<string, int>
     */
    public function countsByStatus(): array
    {
        return $this->downloads()->toBase()
            ->select('status')
            ->selectRaw('count(*) as downloads')
            ->groupBy('status')
            ->pluck('downloads', 'status')
            ->all();
    }

    /**
     * @return list<string>
     */
    public function runningIds(): array
    {
        return $this->downloads()->whereIn('status', self::RUNNING)->pluck('queue_id')->all();
    }

    /**
     * The downloads that failed or were skipped, whose message is still to be
     * shown. Not a group's: see endedGroups().
     *
     * @return list<DownloadRow>
     */
    public function ended(): array
    {
        return $this->rows($this->downloads()->whereIn('status', self::ENDED)->whereNull('download_group_id'));
    }

    /**
     * What a page lists of the line: every running download, then those that
     * ended, then the first $waiting of the waiting ones, in the order they
     * start in. One query, as a download that changes between two of them
     * could be missing, or be there twice. A group's failed ones are listed
     * with it (see groups()).
     *
     * @return list<DownloadRow>
     */
    public function listing(int $waiting): array
    {
        $next = $this->downloads()
            ->where('status', 'queued')
            ->orderBy('priority')
            ->orderBy('id')
            ->limit($waiting)
            ->select('id');

        $running = implode(', ', array_fill(0, count(self::RUNNING), '?'));

        return $this->rows($this->downloads()
            ->where(fn (Builder $query) => $query->where('status', '!=', 'queued')->orWhereIn('id', $next))
            ->where(fn (Builder $query) => $query->whereNotIn('status', self::ENDED)->orWhereNull('download_group_id'))
            ->orderByRaw("case when status in ({$running}) then 0 when status = 'queued' then 2 else 1 end", self::RUNNING));
    }

    /**
     * End a lane's pause now, and its waits with it. Does nothing when the
     * pause is over: the waits of a lane that isn't paused still count.
     *
     * @throws LockTimeoutException when the line stays busy: nothing is changed then
     * @throws \PDOException when SQLite itself stays locked: nothing is changed then
     */
    public function resume(string $laneKey): void
    {
        $this->locked(function () use ($laneKey): void {
            $state = LaneState::query()->firstWhere('key', $laneKey);
            if ($state?->isPaused()) {
                $state->update(['cooldowns' => [], 'paused_until' => null]);
            }
        });

        $this->start();
    }

    /**
     * Every lane with a running or waiting download. next_in is the seconds
     * until a waiting link can start, when only waits hold it up.
     *
     * @return list<array{key: string, name: string, running: int, waiting: int, paused_until: ?string, next_in: ?int}>
     */
    public function overview(): array
    {
        // Plain rows: there can be thousands, and a page asks every 2 seconds.
        $rows = $this->inLine()->toBase()->get(['url', 'status']);

        return array_map(fn (array $entry): array => [
            'key' => $entry['lane']->key,
            'name' => $entry['lane']->name,
            'running' => $entry['running'],
            'waiting' => count($entry['waiting']),
            'paused_until' => $entry['state']->isPaused() ? $entry['state']->paused_until?->toISOString() : null,
            'next_in' => $this->nextIn($entry['lane'], $entry['state'], $entry['running'], count($entry['waiting'])),
        ], $this->lanes($rows));
    }

    private function nextIn(Lane $lane, LaneState $state, int $running, int $waiting): ?int
    {
        $slots = $lane->limits->simultaneous - $running;
        if ($waiting === 0 || $slots <= 0 || $state->isPaused()) {
            return null;
        }

        // One slot is free once fewer waits are left than there are slots.
        $cooldowns = $state->activeCooldowns();
        $blocking = count($cooldowns) - $slots;

        return $blocking < 0 ? 0 : $cooldowns[$blocking] - now()->timestamp;
    }

    /**
     * Mark the links that are due as starting, each with a new run token.
     * Call it holding the lock, and hand them over after releasing it.
     *
     * @return list<QueueItem>
     */
    private function takeDue(): array
    {
        $due = [];
        $runningInAll = 0;

        foreach ($this->lanes($this->inLine()->get()) as ['lane' => $lane, 'state' => $state, 'running' => $running, 'waiting' => $waiting]) {
            $runningInAll += $running;
            $free = $state->isPaused() ? 0 : $lane->limits->simultaneous - $running - count($state->activeCooldowns());
            $due = [...$due, ...array_slice($waiting, 0, max(0, $free))];
        }

        // The sites share what may run in all, in the order of the line. Who
        // gets nothing is looked at again when a download ends.
        usort($due, fn (QueueItem $a, QueueItem $b): int => [$a->priority, $a->id] <=> [$b->priority, $b->id]);
        $due = array_slice($due, 0, max(0, app(MaintenanceSettings::class)->download_max_running - $runningInAll));

        foreach ($due as $item) {
            $item->update(['status' => 'starting', 'run_token' => Str::random(32)]);
        }

        return $due;
    }

    /**
     * Cancel those of $rows that wait or run. Call it holding the lock.
     *
     * claim() needs no lock, so each change names the status it expects, and
     * the rows no job has claimed go first: one claimed just before that is
     * found downloading.
     *
     * @param  callable(): Builder<QueueItem>  $rows
     * @return array{stopping: int, cancelled: int} how many still have to stop, and how many are gone
     */
    private function cancelRows(callable $rows): array
    {
        $this->stopRetries($rows()->whereIn('status', ['queued', 'starting', 'downloading'])->select('url'));

        $cancelled = (int) $rows()->whereIn('status', ['queued', 'starting'])->delete();
        $rows()->where('status', 'downloading')->update(['status' => 'cancelling']);

        return ['stopping' => $rows()->where('status', 'cancelling')->count(), 'cancelled' => $cancelled];
    }

    /**
     * Have the links at $urls not retried by themselves: the hourly task would
     * download a cancelled one after all.
     *
     * @param  Builder<QueueItem>|list<?string>  $urls
     * @param  list<string>  $statuses  of the failure records
     * @return int how many retries that were
     */
    private function stopRetries(Builder|array $urls, array $statuses = ['pending', 'retrying']): int
    {
        return FailedDownload::query()
            ->whereIn('status', $statuses)
            ->whereIn('url', $urls)
            ->update(['status' => 'failed', 'next_retry_at' => null]);
    }

    /**
     * Put those of $rows that run back in line, or end them as failed, and
     * drop those being cancelled.
     *
     * @param  callable(): Builder<QueueItem>  $rows
     * @return int how many are back in line
     *
     * @throws LockTimeoutException when the line stays busy: nothing is changed then
     * @throws \PDOException when SQLite itself stays locked: nothing is changed then
     */
    private function recoverRows(callable $rows, int $waitSeconds): int
    {
        $error = sprintf('The download was interrupted %d times, by a restart of mgd or because its worker was killed.', self::MAX_INTERRUPTIONS);

        [$failed, $waiting] = $this->locked(function () use ($rows, $error): array {
            $rows()->where('status', 'cancelling')->delete();

            [$failed, $waiting] = $rows()->whereIn('status', ['starting', 'downloading'])->get()
                ->partition(fn (QueueItem $item): bool => $this->interruptions($item) >= self::MAX_INTERRUPTIONS);

            $waiting->each(fn (QueueItem $item) => $this->putBack($item, array_filter(['interrupted' => $this->interruptions($item)])));
            $failed->each(fn (QueueItem $item) => $this->failInterrupted($item, $error));

            return [$failed, $waiting];
        }, $waitSeconds);

        foreach ($failed as $item) {
            $this->logInterrupted($item, $error);
        }

        return $waiting->count();
    }

    /**
     * How often a download was interrupted while it ran, this time included.
     * One that is only starting was not: no worker had begun with it.
     */
    private function interruptions(QueueItem $item): int
    {
        return ($item->meta['interrupted'] ?? 0) + ($item->status === 'downloading' ? 1 : 0);
    }

    /**
     * End an interrupted download the way its job would have. Call it holding
     * the lock.
     */
    private function failInterrupted(QueueItem $item, string $error): void
    {
        if (! isset($item->meta['restore_media_id'])) {
            FailedDownload::record((string) $item->url, $item->meta['method'] ?? 'yt-dlp', $error, DownloadOptions::fromArray($item->meta), tags: $item->meta['tags'] ?? []);
        }

        $this->applyOutcome($item, Outcome::Failed, $error);
        $this->holdLane((string) $item->url, pause: false);
    }

    /** As its job would have, too: for a restore, the log is all there is. */
    private function logInterrupted(QueueItem $item, string $error): void
    {
        $mediaId = $item->meta['restore_media_id'] ?? null;

        if ($mediaId === null) {
            Log::error('Download failed', ['downloadId' => $item->queue_id, 'url' => $item->url, 'error' => $error]);
        } else {
            Log::error('ProcessRestoreDownloadJob: Download failed', ['mediaId' => $mediaId, 'source' => $item->url, 'error' => $error]);
        }
    }

    /**
     * Have a link whose run ended wait again, in its old place.
     *
     * @param  array<string, mixed>  $meta  added to what it keeps
     */
    private function putBack(QueueItem $item, array $meta = []): void
    {
        $item->update([
            'status' => 'queued',
            'run_token' => null,
            'meta' => $meta + Arr::only($item->meta ?? [], self::LASTING_META),
        ]);
    }

    private function handOver(QueueItem $item): void
    {
        try {
            $options = DownloadOptions::fromArray($item->meta);
            $restoreMediaId = $item->meta['restore_media_id'] ?? null;

            $job = $restoreMediaId === null
                ? new ProcessDownloadJob($item->url, $item->queue_id, $options->extraArgs, $options->combineArgs, $item->run_token)
                : new ProcessRestoreDownloadJob($restoreMediaId, $item->queue_id, $item->run_token);

            dispatch($job)->onQueue('downloads');
        } catch (\Throwable $e) {
            Log::error('Could not hand a download to a worker', [
                'downloadId' => $item->queue_id,
                'url' => $item->url,
                'error' => $e->getMessage(),
            ]);

            // Only when no worker has it: the job may have reached the queue
            // all the same, or have run (and thrown) on the sync queue.
            // Should this fail too, the other links still get their turn.
            rescue(fn () => $this->downloads()
                ->where('queue_id', $item->queue_id)
                ->where('run_token', $item->run_token)
                ->where('status', 'starting')
                ->update(['status' => 'queued', 'run_token' => null]));
        }
    }

    private function startAgainAt(CarbonInterface $time): void
    {
        try {
            StartDownloadsJob::dispatch()->onQueue('default')->delay($time);
        } catch (\Throwable $e) {
            Log::error('Could not schedule the next download', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Change the row of a run that ended. Call it holding the lock.
     */
    private function applyOutcome(QueueItem $item, Outcome $outcome, ?string $message): Outcome
    {
        $meta = $item->meta ?? [];
        $throttled = ($meta['throttled'] ?? 0) + 1;

        if ($item->status === 'cancelling') {
            $outcome = Outcome::Cancelled;
        } elseif ($outcome === Outcome::Throttled && $throttled >= self::MAX_PAUSES) {
            $outcome = Outcome::Failed;
        }

        if (in_array($outcome, [Outcome::Done, Outcome::Skipped], true)) {
            $this->settleFailures($item->url);
        }

        // A group only counts what it skipped.
        $keepsMessage = $outcome === Outcome::Failed || ($outcome === Outcome::Skipped && $item->download_group_id === null);

        if ($outcome === Outcome::Throttled) {
            $this->putBack($item, ['throttled' => $throttled]);
        } elseif ($keepsMessage && ! isset($meta['restore_media_id'])) {
            $item->update([
                'status' => $outcome === Outcome::Failed ? 'failed' : 'skipped',
                'meta' => ['error' => $message] + $meta,
            ]);
        } else {
            // Done or cancelled, or a restore, which only reports to the log.
            $item->delete();

            if ($item->download_group_id !== null && $outcome !== Outcome::Cancelled) {
                DownloadGroup::query()->whereKey($item->download_group_id)->increment($outcome === Outcome::Skipped ? 'skipped' : 'done');
            }
        }

        return $outcome;
    }

    /**
     * The library now holds $url: a group in which it failed has it, too.
     */
    private function settleFailures(string $url): void
    {
        $this->downloads()->whereNotNull('download_group_id')->where('status', 'failed')->where('url', $url)->get()
            ->each(function (QueueItem $failed): void {
                DownloadGroup::query()->whereKey($failed->download_group_id)->increment('skipped');
                $failed->delete();
            });
    }

    /**
     * Add the wait after a download to its lane, and with $pause a pause.
     * Call it holding the lock. Returns when the lane is free again.
     */
    private function holdLane(string $url, bool $pause): CarbonInterface
    {
        $lane = $this->laneResolver()->forUrl($url);
        $state = LaneState::query()->firstOrNew(['key' => $lane->key]);
        $freeAt = now()->addSeconds($lane->limits->randomWait());

        $state->cooldowns = [...$state->cooldowns, $freeAt->timestamp];
        $state->cooldowns = $state->activeCooldowns(); // drops those that are over

        if ($pause) {
            $until = now()->addSeconds(self::PAUSE_SECONDS + random_int(0, self::PAUSE_EXTRA_SECONDS));
            $state->paused_until = $until->max($state->paused_until ?? $until);
        }

        $state->save();

        return $state->isPaused() ? $freeAt->max($state->paused_until) : $freeAt;
    }

    /**
     * Every running or waiting download, in the order of the line.
     *
     * @return Builder<QueueItem>
     */
    private function inLine(): Builder
    {
        return $this->downloads()
            ->whereIn('status', ['queued', ...self::RUNNING])
            ->orderBy('priority')
            ->orderBy('id');
    }

    /**
     * The lanes of $items, in the order of each one's first item.
     *
     * @template T of QueueItem|\stdClass
     *
     * @param  Collection<int, T>  $items  see inLine(); needs url and status only
     * @return list<array{lane: Lane, state: LaneState, running: int, waiting: list<T>}>
     */
    private function lanes(Collection $items): array
    {
        $resolver = $this->laneResolver();
        $lanes = $running = $waiting = [];

        foreach ($items as $item) {
            $lane = $resolver->forUrl((string) $item->url);
            $lanes[$lane->key] ??= $lane;

            if ($item->status === 'queued') {
                $waiting[$lane->key][] = $item;
            } else {
                $running[$lane->key] = ($running[$lane->key] ?? 0) + 1;
            }
        }

        $states = LaneState::query()->whereIn('key', array_keys($lanes))->get()->keyBy('key');

        return array_values(array_map(fn (Lane $lane): array => [
            'lane' => $lane,
            'state' => $states[$lane->key] ?? new LaneState(['key' => $lane->key]),
            'running' => $running[$lane->key] ?? 0,
            'waiting' => $waiting[$lane->key] ?? [],
        ], $lanes));
    }

    /**
     * @param  Builder<QueueItem>  $query  put in line order here
     * @return list<DownloadRow>
     */
    private function rows(Builder $query): array
    {
        return array_values($query->orderBy('priority')->orderBy('id')->get()
            ->map(fn (QueueItem $item): array => [
                'id' => $item->queue_id,
                'url' => (string) $item->url,
                // The run knows better than the row how it downloads.
                'method' => $item->meta['method'] ?? $item->method ?? 'auto',
                'status' => $item->status,
                'added_at' => $item->created_at?->toISOString(),
                'progress' => isset($item->meta['progress']) ? (float) $item->meta['progress'] : null,
                'album_progress' => $item->meta['album_progress'] ?? null,
                'error' => $item->meta['error'] ?? null,
                'group_id' => $item->download_group_id,
            ])
            ->all());
    }

    /**
     * A resolver that goes by the sites and settings as they are now. A worker
     * otherwise keeps the settings it loaded when its download began, which
     * can be hours ago.
     */
    private function laneResolver(): LaneResolver
    {
        app(MaintenanceSettings::class)->refresh();

        return new LaneResolver;
    }

    /**
     * Uploads and imports share the table.
     *
     * @return Builder<QueueItem>
     */
    private function downloads(): Builder
    {
        return QueueItem::query()->where('type', 'download');
    }

    /**
     * Run $callback in a transaction while no other process changes the line.
     * The lock is in the database, not in the default cache store: a finished
     * download has to be recorded while that one is down.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException when another process holds the line for too long
     * @throws \PDOException when SQLite itself stays locked for too long
     */
    private function locked(callable $callback, int $waitSeconds = self::LOCK_WAIT_SECONDS): mixed
    {
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();
        /** @var DatabaseLock $lock */
        $lock = $store->lock('mgd:download-line', self::LOCK_SECONDS);

        return $lock->block($waitSeconds, fn () => DB::transaction(function () use ($lock, $callback) {
            // The transaction has to begin with a write. SQLite waits for its
            // turn then, but refuses a write at once ("database is locked")
            // in a transaction that has read before another process wrote.
            $lock->refresh();

            return $callback();
        }));
    }
}
