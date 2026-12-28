<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Jobs\StartDownloadsJob;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Services\Line\SiteLimits;
use App\Settings\MaintenanceSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Testing\Fakes\QueueFake;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->freezeTime();
});

function lineAdd(string $id, string $url, int $priority = 0): void
{
    app(DownloadLine::class)->add($id, $url, DownloadOptions::none(), $priority);
    app(DownloadLine::class)->start();
}

/**
 * @return array<string, string> each download's status by its id
 */
function statuses(): array
{
    return QueueItem::query()->orderBy('id')->pluck('status', 'queue_id')->all();
}

function lineItem(string $id): ?QueueItem
{
    return QueueItem::query()->firstWhere('queue_id', $id);
}

/** What a worker does with the job of a started download. */
function runToEnd(string $id, Outcome $outcome, ?string $message = null): ?Outcome
{
    $token = lineItem($id)->run_token;
    expect(app(DownloadLine::class)->claim($id, $token))->toBeTrue();

    return app(DownloadLine::class)->finish($id, $token, $outcome, $message);
}

/** Seconds until the lane's pause ends. */
function pausedFor(string $laneKey): ?int
{
    $until = LaneState::query()->firstWhere('key', $laneKey)?->paused_until;

    return $until === null ? null : $until->timestamp - now()->timestamp;
}

/** Make every dispatch throw, after running $before with the job. */
function breakQueue(?Closure $before = null): void
{
    Queue::swap(new class(app(), $before) extends QueueFake
    {
        public function __construct($app, private ?Closure $before)
        {
            parent::__construct($app);
        }

        public function push($job, $data = '', $queue = null)
        {
            if ($this->before !== null) {
                ($this->before)($job);
            }

            throw new RuntimeException('Connection refused');
        }
    });
}

it('starts one download per site and leaves the rest waiting', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    lineAdd('c', 'https://vimeo.com/1');

    Queue::assertPushedOn('downloads', ProcessDownloadJob::class);
    Queue::assertPushed(ProcessDownloadJob::class, 2);
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'queued', 'c' => 'starting']);
});

it('hands a download to its job with its options and the row\'s run token', function () {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', new DownloadOptions('--no-part', false));
    app(DownloadLine::class)->start();

    $token = lineItem('a')->run_token;
    expect($token)->toHaveLength(32);
    Queue::assertPushed(fn (ProcessDownloadJob $job) => [$job->url, $job->downloadId, $job->extraArgs, $job->combineArgs, $job->runToken]
        === ['https://reddit.com/1', 'a', '--no-part', false, $token]);
});

it('waits after a download ends before starting the site\'s next one', function () {
    makeSite('Reddit', ['reddit.com'], ['wait_min' => 30, 'wait_max' => 30]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');

    runToEnd('a', Outcome::Done);
    expect(statuses())->toBe(['b' => 'queued'])
        ->and(app(DownloadLine::class)->overview()[0]['next_in'])->toBe(30);

    $this->travel(31)->seconds();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['b' => 'starting']);
});

it('starts the next link right away when the site has no wait', function () {
    makeSite('Reddit', ['reddit.com'], ['wait_min' => 0, 'wait_max' => 0]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');

    runToEnd('a', Outcome::Done);

    expect(statuses())->toBe(['b' => 'starting']);
});

it('has the line looked at again when the wait ends', function () {
    makeSite('Reddit', ['reddit.com'], ['wait_min' => 30, 'wait_max' => 30]);
    lineAdd('a', 'https://reddit.com/1');

    runToEnd('a', Outcome::Done);

    Queue::assertPushedOn('default', StartDownloadsJob::class);
    Queue::assertPushed(StartDownloadsJob::class, 1);
    Queue::assertPushed(fn (StartDownloadsJob $job) => $job->delay->timestamp === now()->timestamp + 30);

    $this->travel(30)->seconds();
    lineAdd('b', 'https://reddit.com/2');
    expect(statuses())->toBe(['b' => 'starting']);
});

it('starts what is due when the delayed job runs', function () {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', DownloadOptions::none());

    app()->call([new StartDownloadsJob, 'handle']);

    expect(statuses())->toBe(['a' => 'starting']);
    Queue::assertNotPushed(StartDownloadsJob::class);
});

it('starts two at once when the site allows two, and keeps a slot busy for its wait', function () {
    makeSite('Reddit', ['reddit.com'], ['simultaneous_downloads' => 2, 'wait_min' => 30, 'wait_max' => 30]);
    foreach (['a', 'b', 'c', 'd'] as $id) {
        lineAdd($id, "https://reddit.com/{$id}");
    }
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'starting', 'c' => 'queued', 'd' => 'queued']);

    runToEnd('a', Outcome::Done);
    expect(statuses())->toBe(['b' => 'starting', 'c' => 'queued', 'd' => 'queued']);

    $this->travel(31)->seconds();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['b' => 'starting', 'c' => 'starting', 'd' => 'queued']);
});

it('starts a user\'s link before background ones added earlier', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('background', 'https://reddit.com/2', DownloadLine::PRIORITY_BACKGROUND);
    lineAdd('user', 'https://reddit.com/3', DownloadLine::PRIORITY_USER);

    runToEnd('a', Outcome::Done);
    $this->travel(101)->seconds();
    app(DownloadLine::class)->start();

    expect(statuses())->toBe(['background' => 'queued', 'user' => 'starting']);
});

it('pauses the site when a download is throttled, and keeps the link\'s place', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    $place = lineItem('a')->id;

    expect(runToEnd('a', Outcome::Throttled, 'HTTP Error 429'))->toBe(Outcome::Throttled);

    expect(pausedFor('host:reddit.com'))->toBeBetween(3600, 4500)
        ->and(statuses())->toBe(['a' => 'queued', 'b' => 'queued'])
        ->and(lineItem('a')->id)->toBe($place)
        ->and(lineItem('a')->run_token)->toBeNull()
        ->and(lineItem('a')->meta['throttled'])->toBe(1);
    Queue::assertPushed(fn (StartDownloadsJob $job) => $job->delay->timestamp - now()->timestamp === pausedFor('host:reddit.com'));

    // The wait after a download is long over; the pause isn't.
    $this->travel(3599)->seconds();
    lineAdd('c', 'https://vimeo.com/1');
    expect(statuses())->toBe(['a' => 'queued', 'b' => 'queued', 'c' => 'starting']);

    $this->travel(902)->seconds();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'queued', 'c' => 'starting']);
});

it('never shortens a pause', function () {
    makeSite('Reddit', ['reddit.com'], ['simultaneous_downloads' => 2]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    $lane = LaneState::query()->create(['key' => app(DownloadLine::class)->overview()[0]['key'], 'paused_until' => now()->addDay()]);

    runToEnd('a', Outcome::Throttled);
    expect(pausedFor($lane->key))->toBe(86400);

    // What starts the line again waits for the pause too, not only the wait.
    runToEnd('b', Outcome::Done);
    Queue::assertPushed(StartDownloadsJob::class, 2);
    Queue::assertPushed(StartDownloadsJob::class, fn (StartDownloadsJob $job) => $job->delay->timestamp === now()->timestamp + 86400);
});

it('fails a link on its third pause, and still pauses the site', function () {
    lineAdd('a', 'https://reddit.com/1');

    foreach ([1, 2] as $times) {
        expect(runToEnd('a', Outcome::Throttled, 'HTTP Error 429'))->toBe(Outcome::Throttled)
            ->and(lineItem('a')->meta['throttled'])->toBe($times);
        app(DownloadLine::class)->resume('host:reddit.com');
    }

    expect(runToEnd('a', Outcome::Throttled, 'HTTP Error 429'))->toBe(Outcome::Failed)
        ->and(statuses())->toBe(['a' => 'failed'])
        ->and(lineItem('a')->meta['error'])->toBe('HTTP Error 429')
        ->and(pausedFor('host:reddit.com'))->toBeBetween(3600, 4500);
});

it('resumes a paused site at once', function () {
    lineAdd('a', 'https://reddit.com/1');
    runToEnd('a', Outcome::Throttled);

    app(DownloadLine::class)->resume('host:reddit.com');

    expect(statuses())->toBe(['a' => 'starting'])
        ->and(pausedFor('host:reddit.com'))->toBeNull()
        ->and(LaneState::query()->sole()->cooldowns)->toBe([]);
});

it('keeps a link\'s options but not its progress when it goes back to waiting', function () {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', new DownloadOptions('--no-part', false), restoreMediaId: 7);
    app(DownloadLine::class)->start();
    $token = lineItem('a')->run_token;
    app(DownloadLine::class)->claim('a', $token);
    app(DownloadLine::class)->progress('a', $token, ['method' => 'gallery-dl', 'progress' => 50, 'album_progress' => '1 of 2']);

    app(DownloadLine::class)->finish('a', $token, Outcome::Throttled);

    expect(lineItem('a')->meta)->toEqual(['extra_args' => '--no-part', 'combine_args' => false, 'restore_media_id' => 7, 'throttled' => 1]);
});

it('keeps a download that failed or was skipped, with the reason', function (Outcome $outcome, string $status) {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', new DownloadOptions('--no-part', false));
    app(DownloadLine::class)->start();

    expect(runToEnd('a', $outcome, 'The reason'))->toBe($outcome)
        ->and(statuses())->toBe(['a' => $status])
        ->and(lineItem('a')->meta)->toMatchArray(['error' => 'The reason', 'extra_args' => '--no-part', 'combine_args' => false]);
})->with([[Outcome::Failed, 'failed'], [Outcome::Skipped, 'skipped']]);

it('removes a restore that failed or was skipped, and still says so', function (Outcome $outcome) {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', DownloadOptions::none(), restoreMediaId: 7);
    app(DownloadLine::class)->start();

    expect(runToEnd('a', $outcome, 'The reason'))->toBe($outcome)
        ->and(statuses())->toBe([]);
})->with([Outcome::Failed, Outcome::Skipped]);

it('records the failure of a job that never began', function () {
    lineAdd('a', 'https://reddit.com/1');

    expect(app(DownloadLine::class)->finish('a', lineItem('a')->run_token, Outcome::Failed, 'Attempted too many times'))->toBe(Outcome::Failed)
        ->and(statuses())->toBe(['a' => 'failed']);
});

it('gives a download to one job only', function () {
    lineAdd('a', 'https://reddit.com/1');
    $token = lineItem('a')->run_token;

    expect(app(DownloadLine::class)->claim('a', $token))->toBeTrue()
        ->and(app(DownloadLine::class)->claim('a', $token))->toBeFalse()
        ->and(statuses())->toBe(['a' => 'downloading']);
});

it('ignores a job whose run token is not the row\'s', function (string $token) {
    lineAdd('a', 'https://reddit.com/1');
    $line = app(DownloadLine::class);
    expect($line->claim('a', $token))->toBeFalse()
        ->and(statuses())->toBe(['a' => 'starting']);

    $line->claim('a', lineItem('a')->run_token);
    $before = lineItem('a')->toArray();
    $line->progress('a', $token, ['progress' => 50]);

    expect($line->finish('a', $token, Outcome::Done))->toBeNull()
        ->and(lineItem('a')->toArray())->toBe($before)
        ->and(LaneState::query()->count())->toBe(0);
    Queue::assertNotPushed(StartDownloadsJob::class);
})->with(['another run\'s' => 'old-token', 'none, as in jobs from before the update' => '']);

it('matches no row by an empty token, not even one without a token', function (?string $rowToken) {
    $line = app(DownloadLine::class);
    $line->add('a', 'https://reddit.com/1', DownloadOptions::none());
    $row = lineItem('a');

    $row->update(['status' => 'starting', 'run_token' => $rowToken]);
    expect($line->claim('a', ''))->toBeFalse();

    $row->update(['status' => 'downloading']);
    $line->progress('a', '', ['progress' => 50]);
    expect($line->finish('a', '', Outcome::Done))->toBeNull()
        ->and(statuses())->toBe(['a' => 'downloading'])
        ->and(lineItem('a')->meta)->not->toHaveKey('progress');
})->with([null, '']);

it('adds progress to a running download', function () {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', new DownloadOptions('--no-part', false));
    app(DownloadLine::class)->start();
    $token = lineItem('a')->run_token;
    app(DownloadLine::class)->claim('a', $token);

    app(DownloadLine::class)->progress('a', $token, ['method' => 'yt-dlp']);
    app(DownloadLine::class)->progress('a', $token, ['progress' => 12.5]);
    app(DownloadLine::class)->progress('a', $token, []);

    expect(statuses())->toBe(['a' => 'downloading'])
        ->and(lineItem('a')->meta)->toBe(['extra_args' => '--no-part', 'combine_args' => false, 'method' => 'yt-dlp', 'progress' => 12.5]);
});

it('never turns a cancelling row back into a downloading one', function (Outcome $reported) {
    lineAdd('a', 'https://reddit.com/1');
    $token = lineItem('a')->run_token;
    app(DownloadLine::class)->claim('a', $token);
    lineItem('a')->update(['status' => 'cancelling']);

    app(DownloadLine::class)->progress('a', $token, ['progress' => 50]);
    expect(statuses())->toBe(['a' => 'cancelling'])
        ->and(lineItem('a')->meta)->not->toHaveKey('progress');

    expect(app(DownloadLine::class)->finish('a', $token, $reported))->toBe(Outcome::Cancelled)
        ->and(statuses())->toBe([])
        ->and(LaneState::query()->sole()->cooldowns)->toHaveCount(1)
        ->and(pausedFor('host:reddit.com'))->toBeNull();
})->with([Outcome::Done, Outcome::Failed, Outcome::Throttled]);

it('keeps the site\'s slot for a download that is being cancelled', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineItem('a')->update(['status' => 'cancelling']);

    lineAdd('b', 'https://reddit.com/2');

    expect(statuses())->toBe(['a' => 'cancelling', 'b' => 'queued']);
});

it('follows a site\'s new settings while its links wait', function () {
    foreach (['a', 'b', 'c'] as $id) {
        lineAdd($id, "https://example.com/{$id}");
    }
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'queued', 'c' => 'queued']);

    $site = makeSite('Example', ['example.com'], ['simultaneous_downloads' => 2]);
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'starting', 'c' => 'queued']);

    $site->delete();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'starting', 'c' => 'queued']);

    runToEnd('a', Outcome::Done);
    runToEnd('b', Outcome::Done);
    $this->travel(101)->seconds();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['c' => 'starting']);
});

it('follows a default that changed while a download ran', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    lineAdd('c', 'https://reddit.com/3');

    // Saved by another process: this one still holds the settings it loaded.
    $settings = new MaintenanceSettings;
    $settings->download_simultaneous = 2;
    $settings->download_wait_min = 0;
    $settings->download_wait_max = 0;
    $settings->save();

    runToEnd('a', Outcome::Done);

    expect(statuses())->toBe(['b' => 'starting', 'c' => 'starting']);
});

it('runs different sites side by side, up to the maximum for all', function () {
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $id) {
        lineAdd($id, "https://{$id}.test/1", $id === 'f' ? 0 : 5);
    }

    expect(statuses())->toBe(['a' => 'starting', 'b' => 'starting', 'c' => 'starting', 'd' => 'starting', 'e' => 'queued', 'f' => 'queued']);

    // The first in line goes next, whichever site it is from.
    runToEnd('b', Outcome::Done);
    expect(statuses())->toBe(['a' => 'starting', 'c' => 'starting', 'd' => 'starting', 'e' => 'queued', 'f' => 'starting']);

    // A lower maximum stops nothing that runs, and starts nothing more.
    $settings = new MaintenanceSettings;
    $settings->download_max_running = 2;
    $settings->save();
    runToEnd('a', Outcome::Done);
    runToEnd('c', Outcome::Done);
    expect(statuses())->toBe(['d' => 'starting', 'e' => 'queued', 'f' => 'starting']);

    runToEnd('d', Outcome::Done);
    expect(statuses())->toBe(['e' => 'starting', 'f' => 'starting']);
});

it('has a worker for every download that may run', function () {
    foreach (['production', 'local'] as $environment) {
        $workers = [...config('horizon.defaults.supervisor-downloads'), ...config("horizon.environments.{$environment}.supervisor-downloads", [])];

        expect($workers['queue'])->toBe(['downloads'])
            ->and($workers['maxProcesses'])->toBeGreaterThanOrEqual(SiteLimits::MAX_SIMULTANEOUS);
    }
});

it('puts a link back when it can\'t be handed to a worker', function () {
    Log::spy();
    breakQueue();

    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://vimeo.com/1');

    expect(statuses())->toBe(['a' => 'queued', 'b' => 'queued'])
        ->and(lineItem('a')->run_token)->toBeNull();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $context['downloadId'] === 'b' && $context['error'] === 'Connection refused')->once();

    Queue::fake();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['a' => 'starting', 'b' => 'starting']);
});

it('leaves a link alone that a worker took before its hand-over failed', function () {
    Log::spy();
    breakQueue(fn ($job) => app(DownloadLine::class)->claim($job->downloadId, $job->runToken));

    lineAdd('a', 'https://reddit.com/1');

    expect(statuses())->toBe(['a' => 'downloading'])
        ->and(lineItem('a')->run_token)->not->toBeNull();
});

it('records a finished download while the queue is down', function () {
    Log::spy();
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    breakQueue();

    expect(runToEnd('a', Outcome::Done))->toBe(Outcome::Done)
        ->and(statuses())->toBe(['b' => 'queued'])
        ->and(LaneState::query()->sole()->cooldowns)->toHaveCount(1);
});

it('changes the row and the lane together or not at all', function () {
    lineAdd('a', 'https://reddit.com/1');
    LaneState::saving(fn () => throw new RuntimeException('Disk full'));

    expect(fn () => runToEnd('a', Outcome::Done))->toThrow(RuntimeException::class, 'Disk full')
        ->and(statuses())->toBe(['a' => 'downloading']);
});

it('drops the waits that are over when it writes a lane\'s state', function () {
    makeSite('Reddit', ['reddit.com'], ['simultaneous_downloads' => 3, 'wait_min' => 30, 'wait_max' => 30]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    lineAdd('c', 'https://reddit.com/3');

    runToEnd('a', Outcome::Done);
    $this->travel(20)->seconds();
    runToEnd('b', Outcome::Done);
    expect(LaneState::query()->sole()->cooldowns)->toBe([now()->timestamp + 10, now()->timestamp + 30]);

    $this->travel(10)->seconds();
    runToEnd('c', Outcome::Done);
    expect(LaneState::query()->sole()->cooldowns)->toBe([now()->timestamp + 20, now()->timestamp + 30]);
});

it('starts nothing while another process holds the line, but does not lose an outcome', function () {
    lineAdd('a', 'https://reddit.com/1');
    app(DownloadLine::class)->add('b', 'https://vimeo.com/1', DownloadOptions::none());
    app(DownloadLine::class)->claim('a', lineItem('a')->run_token);

    Sleep::fake(syncWithCarbon: true);
    Log::spy();
    $lock = Cache::store('database')->lock('mgd:download-line', 60);
    expect($lock->get())->toBeTrue();

    app(DownloadLine::class)->start();
    Log::shouldHaveReceived('warning')->once();
    expect(statuses())->toBe(['a' => 'downloading', 'b' => 'queued'])
        ->and(fn () => app(DownloadLine::class)->finish('a', lineItem('a')->run_token, Outcome::Done))->toThrow(LockTimeoutException::class)
        ->and(statuses())->toBe(['a' => 'downloading', 'b' => 'queued']);

    $lock->release();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['a' => 'downloading', 'b' => 'starting']);
});

it('records a finished download after another process died holding the line', function () {
    lineAdd('a', 'https://reddit.com/1');
    app(DownloadLine::class)->claim('a', lineItem('a')->run_token);

    // Taken the way the line takes it, and never released. Waiting for it
    // moves the test's clock instead of sleeping.
    Sleep::fake(syncWithCarbon: true);
    $lockSeconds = (new ReflectionClassConstant(DownloadLine::class, 'LOCK_SECONDS'))->getValue();
    expect(Cache::store('database')->lock('mgd:download-line', $lockSeconds)->get())->toBeTrue();

    expect(app(DownloadLine::class)->finish('a', lineItem('a')->run_token, Outcome::Done))->toBe(Outcome::Done)
        ->and(statuses())->toBe([]);
});

it('leaves uploads alone', function () {
    QueueItem::query()->create(['queue_id' => 'upload', 'type' => 'upload', 'status' => 'queued', 'filename' => 'clip.mp4']);

    app(DownloadLine::class)->start();

    expect(statuses())->toBe(['upload' => 'queued'])
        ->and(app(DownloadLine::class)->overview())->toBe([]);
    Queue::assertNothingPushed();

    lineItem('upload')->update(['status' => 'starting', 'run_token' => 'token']);
    expect(app(DownloadLine::class)->claim('upload', 'token'))->toBeFalse()
        ->and(app(DownloadLine::class)->finish('upload', 'token', Outcome::Done))->toBeNull()
        ->and(statuses())->toBe(['upload' => 'starting']);
});

it('hands a restore to the restore job', function () {
    app(DownloadLine::class)->add('a', 'https://reddit.com/1', DownloadOptions::none(), DownloadLine::PRIORITY_BACKGROUND, restoreMediaId: 7);
    app(DownloadLine::class)->start();

    $token = lineItem('a')->run_token;
    Queue::assertPushedOn('downloads', ProcessRestoreDownloadJob::class);
    Queue::assertPushed(fn (ProcessRestoreDownloadJob $job) => [$job->mediaId, $job->downloadId, $job->runToken] === [7, 'a', $token]);
    Queue::assertNotPushed(ProcessDownloadJob::class);
});

it('shows what runs and waits on each site', function () {
    $site = makeSite('Reddit', ['reddit.com'], ['wait_min' => 30, 'wait_max' => 30]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://redd.it/2');
    lineAdd('c', 'https://vimeo.com/1');
    lineAdd('d', 'https://example.com/1');
    lineAdd('e', 'https://example.com/2');
    lineAdd('f', 'https://example.org/1');
    runToEnd('d', Outcome::Throttled);
    runToEnd('f', Outcome::Failed);
    $pause = LaneState::query()->firstWhere('key', 'host:example.com')->paused_until->toISOString();

    expect(app(DownloadLine::class)->overview())->toBe([
        ['key' => "site:{$site->id}", 'name' => 'Reddit', 'running' => 1, 'waiting' => 1, 'paused_until' => null, 'next_in' => null],
        ['key' => 'host:vimeo.com', 'name' => 'vimeo.com', 'running' => 1, 'waiting' => 0, 'paused_until' => null, 'next_in' => null],
        ['key' => 'host:example.com', 'name' => 'example.com', 'running' => 0, 'waiting' => 2, 'paused_until' => $pause, 'next_in' => null],
    ]);

    $this->travel(4501)->seconds();
    expect(app(DownloadLine::class)->overview()[2])->toMatchArray(['paused_until' => null, 'next_in' => 0]);
});

it('counts down to the wait that frees a slot', function (int $simultaneous, ?int $nextIn) {
    $site = makeSite('Reddit', ['reddit.com'], ['simultaneous_downloads' => $simultaneous]);
    QueueItem::query()->create(['queue_id' => 'a', 'type' => 'download', 'status' => 'downloading', 'url' => 'https://reddit.com/1']);
    QueueItem::query()->create(['queue_id' => 'b', 'type' => 'download', 'status' => 'queued', 'url' => 'https://reddit.com/2']);
    LaneState::query()->create(['key' => "site:{$site->id}", 'cooldowns' => [now()->timestamp + 40, now()->timestamp, now()->timestamp + 20]]);

    expect(app(DownloadLine::class)->overview()[0]['next_in'])->toBe($nextIn);
})->with([
    'the running download fills the only slot' => [1, null],
    'both waits hold the second slot' => [2, 40],
    'the first wait to end frees one' => [3, 20],
    'a slot is free' => [4, 0],
]);

// These strings are what the version before run tokens put in the queue.
it('still reads the jobs the previous version queued', function () {
    $download = unserialize('O:27:"App\Jobs\ProcessDownloadJob":5:{s:9:"extraArgs";s:9:"--no-part";s:11:"combineArgs";b:0;s:3:"url";s:21:"https://example.com/v";s:10:"downloadId";s:4:"dl-1";s:5:"queue";s:9:"downloads";}');
    $restore = unserialize('O:34:"App\Jobs\ProcessRestoreDownloadJob":2:{s:7:"mediaId";i:7;s:5:"queue";s:7:"imports";}');

    expect([$download->url, $download->downloadId, $download->extraArgs, $download->combineArgs, $download->runToken])
        ->toBe(['https://example.com/v', 'dl-1', '--no-part', false, ''])
        ->and([$restore->mediaId, $restore->downloadId, $restore->runToken])->toBe([7, '', '']);
});

it('records a failure whose message is not valid UTF-8', function () {
    lineAdd('a', 'https://reddit.com/1');

    expect(runToEnd('a', Outcome::Failed, "Broken \xC3 output"))->toBe(Outcome::Failed)
        ->and(lineItem('a')->meta['error'])->toBe('Broken ? output');
});

it('removes a waiting link at once', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');

    expect(app(DownloadLine::class)->cancel('b'))->toBe(['stopping' => 0, 'cancelled' => 1])
        ->and(statuses())->toBe(['a' => 'starting']);
});

it('gives the slot of a download no worker had begun to the next link, without a wait', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    $token = lineItem('a')->run_token;

    app(DownloadLine::class)->cancel('a');

    expect(statuses())->toBe(['b' => 'starting'])
        ->and(LaneState::query()->count())->toBe(0)
        // Its job finds nothing to do.
        ->and(app(DownloadLine::class)->claim('a', $token))->toBeFalse();
});

it('keeps the site\'s slot until a cancelled download has stopped', function () {
    makeSite('Reddit', ['reddit.com'], ['wait_min' => 30, 'wait_max' => 30]);
    lineAdd('a', 'https://reddit.com/1');
    lineAdd('b', 'https://reddit.com/2');
    $token = lineItem('a')->run_token;
    app(DownloadLine::class)->claim('a', $token);

    expect(app(DownloadLine::class)->cancel('a'))->toBe(['stopping' => 1, 'cancelled' => 0])
        ->and(app(DownloadLine::class)->cancel('a'))->toBe(['stopping' => 1, 'cancelled' => 0])
        ->and(statuses())->toBe(['a' => 'cancelling', 'b' => 'queued']);

    expect(app(DownloadLine::class)->finish('a', $token, Outcome::Cancelled))->toBe(Outcome::Cancelled)
        ->and(statuses())->toBe(['b' => 'queued']);

    $this->travel(31)->seconds();
    app(DownloadLine::class)->start();
    expect(statuses())->toBe(['b' => 'starting']);
});

it('cancels everything, running and waiting', function () {
    foreach (['running' => 'reddit.com', 'waiting' => 'reddit.com', 'started' => 'vimeo.com', 'failed' => 'example.com', 'skipped' => 'example.org'] as $id => $host) {
        lineAdd($id, "https://{$host}/{$id}");
    }
    app(DownloadLine::class)->claim('running', lineItem('running')->run_token);
    runToEnd('failed', Outcome::Failed, 'Video unavailable');
    runToEnd('skipped', Outcome::Skipped, 'Already downloaded');
    QueueItem::query()->create(['queue_id' => 'upload', 'type' => 'upload', 'status' => 'queued', 'filename' => 'clip.mp4']);
    $open = fn (string $id): FailedDownload => FailedDownload::query()->create(['url' => lineItem($id)->url, 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'retrying']);
    $failures = array_map($open, ['running', 'waiting', 'started', 'failed']);

    // Of the three, one is running, one starting and one waiting.
    expect(app(DownloadLine::class)->cancelAll())->toBe(['stopping' => 1, 'cancelled' => 2])
        ->and(statuses())->toBe(['running' => 'cancelling', 'failed' => 'failed', 'skipped' => 'skipped', 'upload' => 'queued'])
        ->and(array_map(fn (FailedDownload $failure) => $failure->fresh()->status, $failures))->toBe(['failed', 'failed', 'failed', 'retrying']);
});

it('has a cancelled link not retried by itself', function (string $rowStatus, string $failureStatus) {
    $failure = fn (string $url, string $status): FailedDownload => FailedDownload::query()->create(['url' => $url, 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => $status, 'next_retry_at' => now()->addHour()]);
    $open = $failure('https://reddit.com/1', $failureStatus);
    $resolved = $failure('https://reddit.com/1', 'resolved');
    $other = $failure('https://reddit.com/2', 'pending');
    lineAdd('a', 'https://reddit.com/1');
    lineItem('a')->update(['status' => $rowStatus]);

    app(DownloadLine::class)->cancel('a');

    expect($open->fresh()->status)->toBe('failed')
        ->and($open->fresh()->next_retry_at)->toBeNull()
        ->and($open->fresh()->error_message)->toBe('boom')
        ->and($resolved->fresh()->status)->toBe('resolved')
        ->and($other->fresh()->status)->toBe('pending');
})->with(['queued', 'starting', 'downloading'])->with(['pending', 'retrying']);

it('stops the retry of a download that ended before it was cancelled', function (string $status) {
    lineAdd('a', 'https://reddit.com/1');
    lineItem('a')->update(['status' => $status]);
    $failure = FailedDownload::query()->create(['url' => 'https://reddit.com/1', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending', 'next_retry_at' => now()->addHour()]);

    expect(app(DownloadLine::class)->cancel('a'))->toBe(['stopping' => 0, 'cancelled' => 1])
        ->and(statuses())->toBe([])
        ->and($failure->fresh()->status)->toBe('failed')
        ->and($failure->fresh()->next_retry_at)->toBeNull();
})->with(['failed', 'skipped']);

it('stops the retry of a cancelled download whose row is gone', function (string $failureStatus, int $cancelled) {
    $failure = FailedDownload::query()->create(['url' => 'https://reddit.com/1', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => $failureStatus, 'next_retry_at' => now()->addHour()]);
    $other = FailedDownload::query()->create(['url' => 'https://reddit.com/2', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending']);

    expect(app(DownloadLine::class)->cancel('gone', 'https://reddit.com/1'))->toBe(['stopping' => 0, 'cancelled' => $cancelled])
        ->and($failure->fresh()->status)->toBe($cancelled === 1 ? 'failed' : $failureStatus)
        ->and($failure->fresh()->next_retry_at === null)->toBe($cancelled === 1)
        ->and($other->fresh()->status)->toBe('pending');
})->with([
    'it failed, and its message was shown' => ['pending', 1],
    // In line under an id of its own, and cancelled by that.
    'its retry is in line already' => ['retrying', 0],
    'it worked in the end' => ['resolved', 0],
]);

it('goes by the row\'s own address, not the one it is told', function () {
    lineAdd('a', 'https://reddit.com/1');
    lineItem('a')->update(['status' => 'failed']);
    $failure = FailedDownload::query()->create(['url' => 'https://reddit.com/2', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending']);

    app(DownloadLine::class)->cancel('a', 'https://reddit.com/2');

    expect($failure->fresh()->status)->toBe('pending');
});

it('dismisses only the message of a download that ended', function () {
    foreach (['queued', 'starting', 'downloading', 'cancelling', 'failed', 'skipped'] as $status) {
        QueueItem::query()->create(['queue_id' => $status, 'type' => 'download', 'status' => $status, 'url' => "https://reddit.com/{$status}"]);
    }
    $failure = FailedDownload::query()->create(['url' => 'https://reddit.com/failed', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending', 'next_retry_at' => now()->addHour()]);

    foreach ([...array_keys(statuses()), 'gone'] as $id) {
        app(DownloadLine::class)->dismiss($id);
    }

    expect(array_keys(statuses()))->toBe(['queued', 'starting', 'downloading', 'cancelling'])
        ->and($failure->fresh()->status)->toBe('pending')
        ->and($failure->fresh()->next_retry_at)->not->toBeNull();
});

it('tells a job whether its download was cancelled', function () {
    $line = app(DownloadLine::class);
    lineAdd('a', 'https://reddit.com/1');
    $token = lineItem('a')->run_token;
    $line->claim('a', $token);

    expect($line->isCancelled('a', $token))->toBeFalse()
        ->and($line->isCancelled('a', 'another-run'))->toBeTrue()
        ->and($line->isCancelled('a', ''))->toBeTrue()
        ->and($line->isCancelled('gone', $token))->toBeTrue();

    $line->cancel('a');
    expect($line->isCancelled('a', $token))->toBeTrue();
});

it('shows that a download still runs whenever its job asks, twice a minute at most', function () {
    lineAdd('a', 'https://reddit.com/1');
    $token = lineItem('a')->run_token;
    app(DownloadLine::class)->claim('a', $token);
    $claimedAt = now()->timestamp;

    $this->travel(29)->seconds();
    app(DownloadLine::class)->isCancelled('a', $token);
    expect(lineItem('a')->updated_at->timestamp)->toBe($claimedAt);

    $this->travel(2)->seconds();
    app(DownloadLine::class)->isCancelled('a', $token);
    expect(lineItem('a')->updated_at->timestamp)->toBe($claimedAt + 31);

    // The row can't be written just now; the answer is known all the same.
    $this->travel(31)->seconds();
    DB::beforeExecuting(fn (string $sql) => str_starts_with($sql, 'update') ? throw new PDOException('database is locked') : null);
    expect(app(DownloadLine::class)->isCancelled('a', $token))->toBeFalse();
});

it('logs why it can\'t start downloads, as an error unless the database is only busy', function (string $error, string $level) {
    Log::spy();
    DB::beforeExecuting(fn () => throw new PDOException($error));

    app(DownloadLine::class)->start();

    Log::shouldHaveReceived($level)->withArgs(fn (string $message, array $context) => str_contains($context['error'], $error))->once();
    Log::shouldNotHaveReceived($level === 'error' ? 'warning' : 'error');
})->with([
    ['SQLSTATE[HY000]: General error: 5 database is locked', 'warning'],
    ['SQLSTATE[HY000]: General error: 10 disk I/O error', 'error'],
]);

// Read first, and SQLite refuses the write once another process has written.
// One test connection can't show that, so this looks at the order.
it('begins its transaction with a write', function () {
    $statements = null;
    Event::listen(function (TransactionBeginning $event) use (&$statements) {
        $statements ??= [];
    });
    Event::listen(function (QueryExecuted $event) use (&$statements) {
        if ($statements !== null) {
            $statements[] = $event->sql;
        }
    });

    lineAdd('a', 'https://reddit.com/1');

    expect($statements[0])->toStartWith('update');
});
