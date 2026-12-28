<?php

use App\Jobs\ProcessDownloadJob;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\QueueItem;
use App\Models\Site;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanner;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Settings\MaintenanceSettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->freezeTime();
    makeSite('Example', ['example.com'], ['simultaneous_downloads' => 2, 'wait_min' => 30, 'wait_max' => 30]);
});

function putInLine(string $id, ?int $restoreMediaId = null): void
{
    app(DownloadLine::class)->add($id, "https://example.com/{$id}", new DownloadOptions('--no-part', false), restoreMediaId: $restoreMediaId);
}

function claimStarted(string $id): void
{
    expect(app(DownloadLine::class)->claim($id, QueueItem::firstWhere('queue_id', $id)->run_token))->toBeTrue();
}

/** A download in $status whose row was last touched $minutes ago. */
function quietDownload(string $status, int $minutes): void
{
    startedDownload('https://example.com/1', attributes: ['status' => $status]);
    test()->travel($minutes)->minutes();
}

/**
 * @return array<string, string> each row's status by its id, in the order of the line
 */
function lineStatuses(): array
{
    return QueueItem::orderBy('priority')->orderBy('id')->pluck('status', 'queue_id')->all();
}

/** Start what is due, have a worker begin with $id, and interrupt it: by a restart, or by killing only that worker. */
function interruptRunning(string $id, string $how): int
{
    $line = app(DownloadLine::class);
    $line->start();
    claimStarted($id);
    $line->progress($id, QueueItem::firstWhere('queue_id', $id)->run_token, ['method' => 'gallery-dl']);
    Queue::fake();

    if ($how === 'restart') {
        return $line->recover();
    }

    test()->travel(31)->minutes();

    return $line->recoverStale();
}

function everyMinute(): Event
{
    // The first one: a schedule run executes its tasks one after another, and
    // some of the others take long.
    return app(Schedule::class)->events()[0];
}

it('puts interrupted downloads back in line after a restart, in their old place', function () {
    putInLine('downloading');
    putInLine('starting', restoreMediaId: 7);
    putInLine('waiting');
    $row = QueueItem::firstWhere('queue_id', 'downloading');
    $row->update(['meta' => ['throttled' => 1] + $row->meta]);
    QueueItem::create(['queue_id' => 'upload', 'type' => 'upload', 'status' => 'downloading', 'filename' => 'clip.mp4']);
    app(DownloadLine::class)->start();
    claimStarted('downloading');
    app(DownloadLine::class)->progress('downloading', QueueItem::firstWhere('queue_id', 'downloading')->run_token, ['method' => 'yt-dlp', 'progress' => 42.5]);
    expect(lineStatuses())->toBe(['downloading' => 'downloading', 'starting' => 'starting', 'waiting' => 'queued', 'upload' => 'downloading']);
    Queue::fake();

    $this->artisan('downloads:recover')->expectsOutput('Downloads put back in line: 2')->assertExitCode(0);

    // Nothing starts yet, and no site is held up.
    Queue::assertNothingPushed();
    expect(lineStatuses())->toBe(['downloading' => 'queued', 'starting' => 'queued', 'waiting' => 'queued', 'upload' => 'downloading'])
        ->and(QueueItem::whereNotNull('run_token')->count())->toBe(0)
        ->and(QueueItem::firstWhere('queue_id', 'downloading')->meta)->toEqual(['extra_args' => '--no-part', 'combine_args' => false, 'throttled' => 1, 'interrupted' => 1])
        ->and(QueueItem::firstWhere('queue_id', 'starting')->meta)->toEqual(['extra_args' => '--no-part', 'combine_args' => false, 'restore_media_id' => 7])
        ->and(LaneState::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);

    app(DownloadLine::class)->start();
    expect(lineStatuses())->toBe(['downloading' => 'starting', 'starting' => 'starting', 'waiting' => 'queued', 'upload' => 'downloading']);
});

it('lets the interrupted run\'s old job do nothing when the queue hands it out again', function () {
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            throw new LogicException('The old job downloads.');
        }
    });
    putInLine('dl-1');
    app(DownloadLine::class)->start();
    claimStarted('dl-1');
    $old = Queue::pushed(ProcessDownloadJob::class)->sole();

    app(DownloadLine::class)->recover();
    app(DownloadLine::class)->start();
    $new = Queue::pushed(ProcessDownloadJob::class)->last();
    Log::spy();
    $old->handle();
    $old->failed(new MaxAttemptsExceededException('The job has been attempted too many times.'));

    $row = QueueItem::sole();
    expect($row->status)->toBe('starting')
        ->and($row->run_token)->toBe($new->runToken)->not->toBe($old->runToken)
        ->and(FailedDownload::count())->toBe(0)
        ->and(LaneState::count())->toBe(0);
    Log::shouldNotHaveReceived('error');
});

it('drops downloads that were being cancelled', function () {
    startedDownload('https://example.com/1', attributes: ['status' => 'cancelling']);

    $this->artisan('downloads:recover')->expectsOutput('Downloads put back in line: 0')->assertExitCode(0);

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
});

it('recovers after a restart that left the line locked', function () {
    startedDownload('https://example.com/1');
    // Taken the way the line takes it by a process that was killed. Waiting
    // for it moves the test's clock instead of sleeping.
    Sleep::fake(syncWithCarbon: true);
    $lockSeconds = (new ReflectionClassConstant(DownloadLine::class, 'LOCK_SECONDS'))->getValue();
    expect(Cache::store('database')->lock('mgd:download-line', $lockSeconds)->get())->toBeTrue();

    expect(app(DownloadLine::class)->recover())->toBe(1)
        ->and(QueueItem::sole()->status)->toBe('queued');
});

it('leaves a download alone that is still reporting in', function (string $status, int $minutes) {
    quietDownload($status, $minutes);
    $token = QueueItem::sole()->run_token;

    expect(app(DownloadLine::class)->recoverStale())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe($status)
        ->and(QueueItem::sole()->run_token)->toBe($token);
})->with([
    ['downloading', 29],
    ['cancelling', 29],
    // Its job can still wait for a free worker.
    ['starting', 179],
]);

it('takes back one that went quiet', function (string $status, int $minutes, int $recovered, ?string $statusAfter) {
    quietDownload($status, $minutes);

    expect(app(DownloadLine::class)->recoverStale())->toBe($recovered)
        ->and(QueueItem::first()?->status)->toBe($statusAfter)
        ->and(QueueItem::first()?->run_token)->toBeNull()
        ->and(LaneState::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
})->with([
    ['downloading', 31, 1, 'queued'],
    ['starting', 181, 1, 'queued'],
    ['cancelling', 31, 0, null],
]);

it('leaves waiting and ended downloads alone, however old', function (string $status) {
    quietDownload($status, 600);

    app(DownloadLine::class)->recover();
    app(DownloadLine::class)->recoverStale();

    expect(QueueItem::sole()->status)->toBe($status)
        ->and(QueueItem::sole()->run_token)->not->toBeNull();
})->with(['queued', 'failed', 'skipped']);

it('fails a download that was interrupted three times, and goes on with the next one', function (string $first, string $second, string $third) {
    Site::sole()->update(['simultaneous_downloads' => 1]);
    putInLine('kills-its-worker');
    putInLine('next');

    expect(interruptRunning('kills-its-worker', $first))->toBe(1)
        ->and(interruptRunning('kills-its-worker', $second))->toBe(1)
        ->and(lineStatuses())->toBe(['kills-its-worker' => 'queued', 'next' => 'queued'])
        ->and(FailedDownload::count())->toBe(0);
    Log::spy();
    expect(interruptRunning('kills-its-worker', $third))->toBe(0);

    // Recorded once, like any other failed download: it is retried by itself.
    app(DownloadLine::class)->recover();
    $failure = FailedDownload::sole();
    expect($failure->status)->toBe('pending')
        ->and($failure->retry_count)->toBe(1)
        ->and($failure->next_retry_at?->isFuture())->toBeTrue()
        ->and($failure->only(['url', 'method', 'extra_args', 'combine_args']))->toBe(['url' => 'https://example.com/kills-its-worker', 'method' => 'gallery-dl', 'extra_args' => '--no-part', 'combine_args' => false])
        ->and($failure->error_message)->toContain('interrupted 3 times')
        ->and(array_column(app(DownloadLine::class)->ended(), 'error', 'id'))->toBe(['kills-its-worker' => $failure->error_message]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Download failed' && $context['downloadId'] === 'kills-its-worker')->once();

    // The next one starts after the usual wait, and not by the recovery.
    Queue::assertNothingPushed();
    app(DownloadLine::class)->start();
    expect(lineStatuses())->toBe(['kills-its-worker' => 'failed', 'next' => 'queued']);
    $this->travel(30)->seconds();
    app(DownloadLine::class)->start();
    expect(lineStatuses())->toBe(['kills-its-worker' => 'failed', 'next' => 'starting']);
})->with([
    'by restarts' => ['restart', 'restart', 'restart'],
    'by losing its worker' => ['killed', 'killed', 'killed'],
    'by both' => ['restart', 'killed', 'restart'],
]);

it('advances the failure record of an interrupted retry', function () {
    putInLine('retry');
    FailedDownload::create(['url' => 'https://example.com/retry', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'retrying', 'retry_count' => 4]);

    foreach (range(1, 3) as $time) {
        interruptRunning('retry', 'restart');
    }

    expect(FailedDownload::sole()->only(['status', 'retry_count']))->toBe(['status' => 'failed', 'retry_count' => 5]);
});

it('does not count a run no worker had begun', function () {
    putInLine('starting');

    foreach (range(1, 4) as $time) {
        app(DownloadLine::class)->start();
        expect(app(DownloadLine::class)->recover())->toBe(1);
    }

    expect(lineStatuses())->toBe(['starting' => 'queued'])
        ->and(QueueItem::sole()->meta)->not->toHaveKey('interrupted');
});

it('still counts the interruptions from before a pause, or before a run that never began', function () {
    putInLine('dl-1');
    $line = app(DownloadLine::class);

    interruptRunning('dl-1', 'restart');
    $line->start();
    claimStarted('dl-1');
    $line->finish('dl-1', QueueItem::sole()->run_token, Outcome::Throttled);
    $line->resume(LaneState::sole()->key);
    expect(lineStatuses())->toBe(['dl-1' => 'starting']);
    $line->recover();

    interruptRunning('dl-1', 'restart');
    expect(lineStatuses())->toBe(['dl-1' => 'queued']);
    interruptRunning('dl-1', 'restart');
    expect(lineStatuses())->toBe(['dl-1' => 'failed']);
});

it('logs a restore that was interrupted three times as failed, and records nothing else', function () {
    putInLine('restore', restoreMediaId: 7);
    interruptRunning('restore', 'restart');
    interruptRunning('restore', 'restart');
    Log::spy();

    interruptRunning('restore', 'restart');

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'ProcessRestoreDownloadJob: Download failed'
        && $context['mediaId'] === 7
        && $context['source'] === 'https://example.com/restore'
        && str_contains($context['error'], 'interrupted 3 times'))->once();
});

it('forgets the interruptions of a download that works after all', function () {
    putInLine('dl-1');
    interruptRunning('dl-1', 'restart');
    interruptRunning('dl-1', 'killed');

    $line = app(DownloadLine::class);
    $line->start();
    claimStarted('dl-1');

    expect($line->finish('dl-1', QueueItem::sole()->run_token, Outcome::Done))->toBe(Outcome::Done)
        ->and(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
});

it('starts waiting downloads every minute', function () {
    quietDownload('downloading', 31);
    putInLine('waiting');

    expect(everyMinute()->description)->toBe('start-downloads')
        ->and(everyMinute()->expression)->toBe('* * * * *');

    everyMinute()->run(app());

    // The interrupted one first, then the other.
    expect(Queue::pushed(ProcessDownloadJob::class)->pluck('downloadId')->all())->toBe(['dl-1', 'waiting']);
});

it('is scheduled also when the settings can\'t be read', function () {
    app()->bind(MaintenanceSettings::class, fn () => throw new RuntimeException('no such table: settings'));
    app()->instance(Schedule::class, new Schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    expect(array_column(app(Schedule::class)->events(), 'description'))->toBe(['start-downloads']);
});

it('still starts waiting downloads when the line is too busy to look for interrupted ones', function () {
    putInLine('waiting');
    Sleep::fake(syncWithCarbon: true);
    Log::spy();
    // Longer than recoverStale() waits, but not longer than both do.
    Cache::store('database')->lock('mgd:download-line', 15)->get();

    everyMinute()->run(app());

    Queue::assertPushed(ProcessDownloadJob::class, 1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'Could not look for interrupted downloads')->once();
});
