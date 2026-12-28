<?php

namespace App\Jobs;

use App\Models\FailedDownload;
use App\Models\Media;
use App\Services\Download\DirectDownloadHandler;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryDownloader;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\Download\GalleryResult;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\Download\OwnedLinks;
use App\Services\Download\PlaylistFoundException;
use App\Services\Download\Throttling;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\Download\YtDlpPlaylist;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryRefusedException;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Support\Cancellation;
use App\Support\Deadline;
use App\Support\DownloadCancelledException;
use App\Support\LinkKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessDownloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 2 hours. Longer than a single download may take
     * (config mgd.timeouts.download), so a slow one ends with its own error
     * and cleans up instead of the worker being killed. The Horizon
     * supervisor timeout and the queue's retry_after have to stay above this:
     * tests/Unit/QueueTimeoutsTest.php checks.
     */
    public $timeout = 7200;

    /**
     * The download's own work ends this long before $timeout (see Deadline):
     * time to store what was fetched, record the outcome and clean up.
     */
    public const WRAP_UP_SECONDS = 300;

    public $tries = 1; // Single attempt, failures are logged for manual retry

    /** Tracks which handler was actually being used when a failure occurred. */
    protected string $attemptedMethod = 'yt-dlp';

    /**
     * One-off yt-dlp arguments (see DownloadOptions). Declared with defaults,
     * not promoted, so jobs queued before they existed still unserialize.
     */
    public string $extraArgs = '';

    public bool $combineArgs = true;

    /**
     * Which run of the download this is (see DownloadLine). Empty in jobs
     * queued before it existed.
     */
    public string $runToken = '';

    public function __construct(
        public string $url,
        public string $downloadId,
        string $extraArgs = '',
        bool $combineArgs = true,
        string $runToken = '',
    ) {
        $this->extraArgs = $extraArgs;
        $this->combineArgs = $combineArgs;
        $this->runToken = $runToken;
    }

    protected function downloadOptions(): DownloadOptions
    {
        return new DownloadOptions($this->extraArgs, $this->combineArgs);
    }

    public function handle(): void
    {
        app()->instance(Deadline::class, Deadline::in($this->timeout - self::WRAP_UP_SECONDS));
        app()->instance(Cancellation::class, Cancellation::for($this->downloadId, $this->runToken));

        try {
            $this->download();
        } finally {
            app()->forgetInstance(Cancellation::class);
            app()->forgetInstance(Deadline::class);
        }
    }

    private function download(): void
    {
        $line = app(DownloadLine::class);
        // Not this run's download (any more): the line starts it itself.
        if (! $line->claim($this->downloadId, $this->runToken)) {
            return;
        }

        try {
            Log::info('Starting download job', [
                'url' => $this->url,
                'downloadId' => $this->downloadId,
            ]);

            $result = $this->executeDownload();
            $this->tagSaved($result);
        } catch (PlaylistFoundException $e) {
            $this->expandPlaylist($e);

            return;
        } catch (\Exception $e) {
            // Whatever a cancelled download ends with is no failure.
            if (app(Cancellation::class)->requested()) {
                $this->finishCancelled();
            } else {
                $this->handleFailure($e);
            }

            return;
        }

        // Past the catches: from here on nothing may record a failure.
        if ($result instanceof GalleryResult && $result->alreadyComplete) {
            // Nothing to fetch: say so on the queue item instead of quietly
            // dropping it.
            $this->finishWithoutFailing(Outcome::Skipped, sprintf('Already downloaded as album "%s"', $result->album?->title));
        } else {
            Log::info('Download completed successfully', [
                'downloadId' => $this->downloadId,
                'mediaId' => $result instanceof Media ? $result->id : $result->media?->id,
                'albumId' => $result instanceof GalleryResult ? $result->album?->id : null,
            ]);

            $this->finishWithoutFailing(Outcome::Done);
        }

        // After finish(): should this throw, the row is no longer running, so
        // failed() records nothing.
        $this->resolveFailureRecords();
    }

    /**
     * Give what was saved the download's tags.
     */
    private function tagSaved(Media|GalleryResult $result): void
    {
        $entry = $result instanceof Media ? $result : $result->album ?? $result->media;
        $tags = $this->mediaTags();

        if ($tags !== [] && $entry !== null) {
            // What is saved stays saved, with or without them.
            rescue(fn () => $entry->attachTags($tags));
        }
    }

    /**
     * @return list<string>
     */
    private function mediaTags(): array
    {
        return rescue(fn (): array => app(DownloadLine::class)->tags($this->downloadId), []);
    }

    /**
     * Put a playlist's videos in line, each as a download of its own, tagged
     * with the playlist's name. Those the library holds only get the tag.
     */
    private function expandPlaylist(PlaylistFoundException $playlist): void
    {
        try {
            app(Cancellation::class)->check();

            $tags = array_values(array_unique([...$this->mediaTags(), $playlist->title]));
            $owned = OwnedLinks::find(array_map(LinkKey::of(...), $playlist->urls));
            foreach ($owned as $entry) {
                $entry->attachTags($tags);
            }

            $urls = array_values(array_filter($playlist->urls, fn (string $url): bool => ! isset($owned[LinkKey::of($url)])));
            app(DownloadLine::class)->addGroup("Playlist \"{$playlist->title}\"", $urls, $this->downloadOptions(), $tags, [$this->downloadId, $this->runToken]);
        } catch (DownloadCancelledException) {
            $this->finishCancelled();

            return;
        } catch (\Exception $e) {
            // Nothing is lost: a retry lists the playlist again, and adds
            // what isn't in line yet.
            $this->handleFailure($e);

            return;
        }

        Log::info('Playlist added to the queue', ['url' => $this->url, 'videos' => count($playlist->urls), 'owned' => count($owned)]);

        if ($urls === []) {
            $this->finishWithoutFailing(Outcome::Skipped, sprintf('All %d videos of the playlist "%s" are in your library already.', count($playlist->urls), $playlist->title));
        } else {
            $this->finishWithoutFailing(Outcome::Done);
        }

        $this->resolveFailureRecords();
    }

    private function finishCancelled(): void
    {
        if ($this->finishWithoutFailing(Outcome::Cancelled) === Outcome::Cancelled) {
            Log::info('Download cancelled', [
                'downloadId' => $this->downloadId,
                'url' => $this->url,
            ]);
        }
    }

    /**
     * A download that worked or was cancelled must not fail the job when its
     * end can't be recorded (say, the line stays busy): failed() would record
     * a failure for it. The row then stays as it is. Returns what finish()
     * does, null also when that failed.
     */
    private function finishWithoutFailing(Outcome $outcome, ?string $message = null): ?Outcome
    {
        try {
            return app(DownloadLine::class)->finish($this->downloadId, $this->runToken, $outcome, $message);
        } catch (\Throwable $e) {
            Log::error('Could not record that a download finished', [
                'downloadId' => $this->downloadId,
                'url' => $this->url,
                'error' => $e->getMessage() ?: $e::class,
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function reportProgress(array $meta): void
    {
        try {
            app(DownloadLine::class)->progress($this->downloadId, $this->runToken, $meta);
        } catch (\PDOException) {
            // Only what the Queue page shows is lost, and the next report
            // brings it up to date: no reason to fail the download.
        }
    }

    /**
     * A successful download resolves every failed-download row for this URL,
     * also those that are no longer retried — the job outcome, not the
     * dispatcher, decides resolution.
     */
    protected function resolveFailureRecords(): void
    {
        FailedDownload::where('url', $this->url)
            ->where('status', '!=', 'resolved')
            ->get()
            ->each(fn (FailedDownload $row) => $row->markResolved());
    }

    /**
     * gallery-dl decides first: a single image or a multi-item post is a
     * gallery download; anything else takes the yt-dlp path below.
     */
    protected function executeDownload(): Media|GalleryResult
    {
        try {
            $plan = $this->planDownload();
        } catch (GalleryDlException|GalleryRefusedException $e) {
            // gallery-dl read the URL and failed or refused it. (Refused
            // yt-dlp arguments stay a yt-dlp failure: gallery-dl never ran.)
            $this->attemptedMethod = 'gallery-dl';

            throw $e;
        }

        if ($plan->kind !== GalleryPlanKind::YtDlp) {
            $this->attemptedMethod = 'gallery-dl';

            return $this->downloadGallery($plan);
        }

        return $this->downloadVideo();
    }

    protected function planDownload(): GalleryPlan
    {
        $workingDirectory = storage_path('app/temp/gallerydl_'.Str::uuid()->toString());
        File::ensureDirectoryExists($workingDirectory);

        try {
            return app(GalleryPlanner::class)->plan($this->url, $this->downloadOptions(), $workingDirectory);
        } finally {
            File::deleteDirectory($workingDirectory);
        }
    }

    /**
     * @throws \RuntimeException when only part of an album was saved: the
     *                           album keeps what it got and a retry fetches the rest
     */
    protected function downloadGallery(GalleryPlan $plan): GalleryResult
    {
        $this->reportProgress(['method' => 'gallery-dl']);

        $result = app(GalleryDownloader::class)->download(
            $this->url,
            $plan,
            $this->downloadOptions(),
            function (int $done, int $total): void {
                $this->reportProgress([
                    'method' => 'gallery-dl',
                    'album_progress' => "{$done} of {$total}",
                ]);
            },
        );

        if ($result->partial) {
            $reasons = [...$result->errors, ...$result->failedLinks];

            // A throttled reason goes in the message, wherever it came from:
            // the message is what says to pause the site.
            throw new \RuntimeException(trim(sprintf(
                'Saved %d of %d items. %s',
                $result->saved,
                $result->expected,
                array_find($reasons, Throttling::detected(...)) ?? $reasons[0] ?? '',
            )));
        }

        return $result;
    }

    protected function downloadVideo(): Media
    {
        if (LinkKey::isYouTubeChannel($this->url)) {
            throw new GalleryRefusedException(YtDlpPlaylist::CHANNEL);
        }

        $progressCallback = function (float $percent) {
            $this->reportProgress(['progress' => $percent]);
        };

        // Try yt-dlp first
        $ytDlpError = '';
        $ytDlpHandler = app(YtDlpDownloadHandler::class)->withOptions($this->downloadOptions());
        try {
            // Update method to show we're using yt-dlp
            $this->reportProgress(['method' => 'yt-dlp']);

            return $ytDlpHandler->download($this->url, $this->downloadId, $progressCallback);
        } catch (InvalidYtDlpArgumentsException $e) {
            // The download's arguments can't be used: fail it rather than
            // fetch the file directly without them (e.g. without a --proxy).
            throw $e;
        } catch (DownloadCancelledException|PlaylistFoundException|GalleryRefusedException $e) {
            throw $e;
        } catch (\Exception $e) {
            // If it's a YouTube URL, we trust yt-dlp's failure and do not fallback.
            // Nor for a throttled run: that would be another request to the site.
            if ($this->isYouTubeUrl($this->url) || Throttling::detected($e->getMessage())) {
                throw $e;
            }

            // yt-dlp can fail by itself while the download is being cancelled.
            app(Cancellation::class)->check();

            $ytDlpError = $e->getMessage();
            // Log at warning so the real reason (e.g. "site requires login") is
            // captured in production, not hidden at info level.
            Log::warning('yt-dlp failed, trying direct download', [
                'downloadId' => $this->downloadId,
                'url' => $this->url,
                'error' => $ytDlpError,
            ]);
        }

        // Fallback to direct download (only meaningful for direct media-file URLs).
        $this->attemptedMethod = 'direct';
        $this->reportProgress(['method' => 'direct']);
        $directHandler = new DirectDownloadHandler;
        $directHandler->setTimeout((int) app(Deadline::class)->cap((float) config('mgd.timeouts.download')));

        try {
            return $directHandler->download($this->url, $this->downloadId, $progressCallback);
        } catch (DownloadCancelledException $e) {
            throw $e;
        } catch (\Exception $directError) {
            // For a page URL (e.g. Reddit), the direct fallback only fetches HTML
            // and fails with a misleading MIME error. yt-dlp's error is the
            // actionable one, so surface it as the primary cause. The other goes
            // on a line of its own: Throttling judges each line by itself.
            throw new \Exception(
                rtrim($ytDlpError)."\n(direct-download fallback also failed: ".$directError->getMessage().')'
            );
        }
    }

    /**
     * Check if the URL is a YouTube URL
     */
    protected function isYouTubeUrl(string $url): bool
    {
        return (bool) preg_match('/(youtube\.com|youtu\.be)/i', $url);
    }

    /**
     * Handle download failure
     */
    protected function handleFailure(\Exception $e): void
    {
        $this->logFailure($e, 'Download failed');

        $applied = null;
        $tags = $this->mediaTags();
        try {
            $applied = $this->finishFailed($e);
            if ($applied === Outcome::Failed) {
                $this->recordFailureOf($e, $tags);
            }
        } catch (\Throwable $recordError) {
            Log::error($applied === null ? 'Could not record how a download ended' : 'Could not save a failed download for a retry', [
                'downloadId' => $this->downloadId,
                'url' => $this->url,
                'error' => $recordError->getMessage() ?: $recordError::class,
            ]);

            // failed() gets the download's own error then. It records that
            // one if the run hasn't ended yet, and else changes nothing.
            throw $e;
        }
    }

    /**
     * End a run that failed with $e, and pause its site when that asked to
     * slow down. Returns what finish() does.
     */
    private function finishFailed(?\Throwable $e): ?Outcome
    {
        return app(DownloadLine::class)->finish(
            $this->downloadId,
            $this->runToken,
            $this->throttled($e) ? Outcome::Throttled : Outcome::Failed,
            $this->messageOf($e),
        );
    }

    /**
     * Record a download that failed with $e. Two are not retried by
     * themselves: a link the site refused too often, and a collection URL,
     * which will never download.
     *
     * @param  list<string>  $tags
     */
    private function recordFailureOf(?\Throwable $e, array $tags): void
    {
        $this->recordFailure($this->messageOf($e), $this->throttled($e) || $e instanceof GalleryRefusedException ? 1 : 5, $tags);
    }

    private function messageOf(?\Throwable $e): string
    {
        return $e?->getMessage() ?? 'Job failed unexpectedly';
    }

    private function logFailure(?\Throwable $e, string $message): void
    {
        $context = [
            'downloadId' => $this->downloadId,
            'url' => $this->url,
            'error' => $e?->getMessage(),
        ];

        if ($this->throttled($e)) {
            Log::warning('The site asked to slow down', $context);
        } else {
            Log::error($message, $context);
        }
    }

    /**
     * Whether the download ended because the site asked to slow down. A
     * refused collection names what the URL is, never that.
     */
    private function throttled(?\Throwable $e): bool
    {
        return $e !== null && ! $e instanceof GalleryRefusedException && Throttling::detected($e->getMessage());
    }

    /**
     * Record (or advance) the failed-download row for this URL.
     *
     * @param  list<string>  $tags
     */
    protected function recordFailure(string $message, int $maxRetries = 5, array $tags = []): void
    {
        FailedDownload::record($this->url, $this->attemptedMethod, $message, $this->downloadOptions(), $maxRetries, $tags);
    }

    /**
     * Handle a job failure (e.g., timeout, exception not caught)
     */
    public function failed(?\Throwable $exception): void
    {
        // Also where a download's own error ends up when handleFailure()
        // could not record it.
        $tags = $this->mediaTags();
        $applied = $this->finishFailed($exception);
        if ($applied === null) {
            return;
        }

        if ($applied !== Outcome::Cancelled) {
            $this->logFailure($exception, 'Download job failed permanently');
        }

        $this->cleanupStaleTempDirectories();

        // Last, as it can throw.
        if ($applied === Outcome::Failed) {
            $this->recordFailureOf($exception, $tags);
        }
    }

    /**
     * Clean up any stale temp directories
     */
    protected function cleanupStaleTempDirectories(): void
    {
        $tempPatterns = [
            storage_path('app/temp/ytdlp_*'),
            storage_path('app/temp/direct_*'),
            storage_path('app/temp/gallerydl_*'),
        ];

        // These are every download's directories, not only this job's: leave
        // the ones a job that is still running can be downloading into.
        $cutoff = time() - (int) config('mgd.timeouts.stale_temp');

        foreach ($tempPatterns as $pattern) {
            foreach (glob($pattern, GLOB_ONLYDIR) as $dir) {
                if (filemtime($dir) < $cutoff) {
                    // Gallery runs keep subdirectories and dotfiles in theirs.
                    File::deleteDirectory($dir);
                }
            }
        }
    }
}
