<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\Album;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\FaststartService;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\Line\DownloadLine;
use App\Services\MaintenanceService;
use App\Support\Cancellation;
use App\Support\DownloadCancelledException;
use App\Support\StoppableProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->storageDir = storage_path('framework/testing/cancel_'.str_replace('.', '', uniqid('', true)));
    app()->useStoragePath($this->storageDir);
    mkdir(storage_path('app/temp'), 0755, true);
    Storage::fake('public');
    Queue::fake();
    config(['mgd.downloads.block_private_hosts' => false]);
    fakeYtDlpArgumentHelper();
    $this->path = getenv('PATH');
});

afterEach(function () {
    putenv("PATH={$this->path}");
    File::deleteDirectory($this->storageDir);
});

/**
 * The user cancels the download right before its job asks for the $time-th
 * time whether they did. A job asks when it starts a program, and then every
 * 2 seconds.
 */
function cancelBeforeAsked(int $time): void
{
    app()->instance(DownloadLine::class, new class($time) extends DownloadLine
    {
        public function __construct(private int $askedUntilCancel) {}

        public function isCancelled(string $id, string $token): bool
        {
            if (--$this->askedUntilCancel === 0) {
                $this->cancel($id);
            }

            return parent::isCancelled($id, $token);
        }
    });
}

function planAs(GalleryPlan $plan): void
{
    app()->instance(GalleryPlanner::class, new class($plan) extends GalleryPlanner
    {
        public function __construct(private GalleryPlan $plan) {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return $this->plan;
        }
    });
}

/**
 * What yt-dlp does with each URL it is asked to fetch: $fetch gets the URL
 * and the directory, and returns the file it saved.
 *
 * @param  Closure(string, string): string  $fetch
 */
function ytDlpFetches(Closure $fetch): void
{
    app()->instance(YtDlpDownloadHandler::class, new class($fetch) extends YtDlpDownloadHandler
    {
        public function __construct(private Closure $fetch)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            return ['file' => ($this->fetch)($url, $tempDir), 'title' => 'Clip', 'captions' => []];
        }
    });
}

function savedVideo(string $directory): string
{
    file_put_contents($directory.'/Clip.mp4', 'video');

    return $directory.'/Clip.mp4';
}

/** An album of two videos yt-dlp has to fetch. */
function planVideoAlbum(string $url): void
{
    planAs(new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson((string) json_encode([
        [2, ['category' => 'example', 'subcategory' => 'post', 'id' => '1', 'title' => 'Post']],
        [3, 'ytdl:https://example.com/video/1', ['category' => 'example', 'extension' => 'mp4']],
        [3, 'ytdl:https://example.com/video/2', ['category' => 'example', 'extension' => 'mp4']],
    ]), $url)));
}

it('ends as a cancel when the site asks to slow down at the same moment', function () {
    fakeGalleryDlRuns('fwrite(STDERR, "[example][info] Waiting for 1 minutes until 12:00:00 (429 Too Many Requests)\\n"); sleep(60);', onStart: function () {
        // Its job has just asked, so it doesn't know of the cancel yet.
        app(Cancellation::class)->check();
        app(DownloadLine::class)->cancel('dl-1');
    });

    startedDownload('https://example.com/1')->handle();

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0)
        ->and(LaneState::sole()->isPaused())->toBeFalse();
});

/** A restore the line has handed to a worker. */
function startedRestoreOf(Media $media): ProcessRestoreDownloadJob
{
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    app(DownloadLine::class)->start();

    return Queue::pushed(ProcessRestoreDownloadJob::class)->sole();
}

/** The download left the line, and nothing but its site's wait behind. */
function expectCancelled(): void
{
    expect(QueueItem::count())->toBe(0)
        ->and(LaneState::sole()->cooldowns)->toHaveCount(1)
        ->and(LaneState::sole()->isPaused())->toBeFalse()
        ->and(FailedDownload::count())->toBe(0)
        ->and(glob(storage_path('app/temp/*')))->toBe([])
        ->and(app(Cancellation::class)->requested())->toBeFalse();
}

it('cancels a running download without recording a failure', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    $pidFile = $this->storageDir.'/pid';
    app()->instance(YtDlpDownloadHandler::class, ytDlpHandlerRunning(
        'file_put_contents('.var_export($pidFile, true).', getmypid()); file_put_contents("Clip.mp4.part", "partial"); sleep(60);',
        title: 'Clip',
    ));
    cancelBeforeAsked(2);
    Http::fake();
    Log::spy();

    startedDownload('https://example.com/1')->handle();

    expectCancelled();
    expect(Media::count())->toBe(0)
        ->and(programRuns((int) file_get_contents($pidFile)))->toBeFalse();
    Http::assertNothingSent();
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'Download cancelled')->once();
});

it('does not try a direct download after a cancel', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(fn () => StoppableProcess::run(new Process(['sleep', '60'])));
    cancelBeforeAsked(1);
    Http::fake();

    startedDownload('https://example.com/1')->handle();

    expectCancelled();
    Http::assertNothingSent();
});

it('does not try a direct download when the cancel comes while yt-dlp fails', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(fn () => throw new RuntimeException('Unsupported URL'));
    cancelBeforeAsked(1);
    Http::fake();
    Log::spy();

    startedDownload('https://example.com/1')->handle();

    expectCancelled();
    Http::assertNothingSent();
    Log::shouldNotHaveReceived('warning');
});

it('stops a direct download', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(fn () => throw new RuntimeException('Unsupported URL'));
    $router = $this->storageDir.'/router.php';
    file_put_contents($router, <<<'PHP'
        <?php
        header('Content-Type: video/mp4');
        for ($i = 0; $i < 60; $i++) {
            echo 'x';
            flush();
            sleep(1);
        }
        PHP);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', $router]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));
    preg_match('#http://127\.0\.0\.1:\d+#', $server->getErrorOutput().$server->getOutput(), $address);
    cancelBeforeAsked(2);
    $start = hrtime(true);

    try {
        startedDownload($address[0].'/video.mp4')->handle();
    } finally {
        $server->stop(0);
    }

    // It was under way: the job asks a second time after 2 seconds.
    expect((hrtime(true) - $start) / 1e9)->toBeGreaterThan(1.9)->toBeLessThan(8);
    expectCancelled();
    expect(Media::count())->toBe(0);
});

it('stores nothing when the cancel comes right after the download', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(fn (string $url, string $directory) => savedVideo($directory));
    cancelBeforeAsked(1);

    startedDownload('https://example.com/1')->handle();

    expectCancelled();
    expect(Media::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

/** The job of a video that is downloaded, or restored. yt-dlp has it at once. */
function startedVideo(bool $restore): ProcessDownloadJob|ProcessRestoreDownloadJob
{
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(fn (string $url, string $directory) => savedVideo($directory));

    return $restore
        ? startedRestoreOf(Media::factory()->create(['mime_type' => 'video/mp4', 'source' => 'https://example.com/1', 'path' => 'media/missing.mp4']))
        : startedDownload('https://example.com/1');
}

it('stores nothing when the cancel comes during the remux', function (bool $restore) {
    useSlowFfmpeg($this->storageDir, 60);
    $job = startedVideo($restore);
    cancelBeforeAsked(2);
    Log::spy();

    $job->handle();

    expectCancelled();
    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(programRuns((int) file_get_contents($this->storageDir.'/pid')))->toBeFalse();
    Log::shouldNotHaveReceived('warning');
})->with(['of a download' => false, 'of a restore' => true]);

it('stores nothing when the cancel comes right before the file is copied', function (bool $restore) {
    app()->instance(FaststartService::class, new class extends FaststartService
    {
        public function optimize(string $absolutePath): bool
        {
            app(DownloadLine::class)->cancel(QueueItem::sole()->queue_id);

            return true;
        }
    });

    startedVideo($restore)->handle();

    expectCancelled();
    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with(['of a download' => false, 'of a restore' => true]);

/** Have a remux work for the download dl-1, as in its job. */
function remuxForDownload(): string
{
    $token = startedDownload('https://example.com/1', attributes: ['status' => 'downloading'])->runToken;
    app()->instance(Cancellation::class, Cancellation::for('dl-1', $token));

    return savedVideo(test()->storageDir);
}

it('removes the unfinished file of a remux it stops', function () {
    useSlowFfmpeg($this->storageDir, 60);
    $video = remuxForDownload();
    cancelBeforeAsked(2);

    expect(fn () => app(FaststartService::class)->optimize($video))->toThrow(DownloadCancelledException::class)
        ->and(glob($this->storageDir.'/Clip*'))->toBe([$video])
        ->and(file_get_contents($video))->toBe('video');
});

it('shows that a download still runs while its video is remuxed', function () {
    useSlowFfmpeg($this->storageDir, 3);
    $video = remuxForDownload();
    $line = new class extends DownloadLine
    {
        private bool $asked = false;

        public function isCancelled(string $id, string $token): bool
        {
            $cancelled = parent::isCancelled($id, $token);

            // The first time is before ffmpeg starts: only a later one counts.
            if (! $this->asked) {
                $this->asked = true;
                $this->goQuiet();
            }

            return $cancelled;
        }

        public function goQuiet(): void
        {
            QueueItem::query()->toBase()->update(['updated_at' => now()->subMinutes(20)]);
        }
    };
    app()->instance(DownloadLine::class, $line);
    $line->goQuiet();

    expect(app(FaststartService::class)->optimize($video))->toBeTrue()
        ->and(QueueItem::sole()->updated_at->diffInMinutes(now()))->toBeLessThan(1);
});

it('keeps an album\'s saved items and drops an empty new album', function (int $savedBefore, bool $albumExists, ?int $items) {
    $url = 'https://example.com/post/1';
    planVideoAlbum($url);
    if ($albumExists) {
        Album::create(['title' => 'Post', 'source' => $url, 'site_key' => 'example:1', 'expected_count' => 2]);
    }
    $fetched = new ArrayObject;
    ytDlpFetches(function (string $url, string $directory) use ($fetched, $savedBefore) {
        $fetched[] = $url;
        if (count($fetched) > $savedBefore) {
            StoppableProcess::run(new Process(['sleep', '60']));
        }

        return savedVideo($directory);
    });
    cancelBeforeAsked(2);

    startedDownload($url)->handle();

    expectCancelled();
    expect(Album::first()?->items()->count())->toBe($items)
        ->and($fetched)->toHaveCount($savedBefore + 1);
})->with([
    'during the second item' => [1, false, 1],
    'during the first item of a new album' => [0, false, null],
    'during the first item of an album from before' => [0, true, 0],
]);

it('does not retry a cancelled retry', function (bool $running) {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    ytDlpFetches(function () {
        app(DownloadLine::class)->cancel(QueueItem::sole()->queue_id);

        throw new RuntimeException('Video unavailable');
    });
    Http::fake(['*' => Http::response('', 404)]);
    $failure = FailedDownload::create(['url' => 'https://example.com/1', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending', 'retry_count' => 1]);
    app(MaintenanceService::class)->retryFailedDownloads();
    expect($failure->fresh()->status)->toBe('retrying');

    if ($running) {
        Queue::pushed(ProcessDownloadJob::class)->sole()->handle();
    } else {
        app(DownloadLine::class)->cancel(QueueItem::sole()->queue_id);
    }

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::sole()->status)->toBe('failed')
        ->and(FailedDownload::sole()->error_message)->toBe('boom');

    $this->travel(1)->days();
    expect(app(MaintenanceService::class)->retryFailedDownloads())->toBe(0);
})->with(['while it waits' => false, 'while it runs' => true]);

it('cancels a restore and leaves its media record as it is', function () {
    ytDlpFetches(fn (string $url, string $directory) => savedVideo($directory));
    $media = Media::factory()->create(['name' => 'Clip', 'mime_type' => 'video/mp4', 'source' => 'https://example.com/1', 'path' => 'media/missing.mp4']);
    $before = $media->fresh()->toArray();
    $job = startedRestoreOf($media);
    cancelBeforeAsked(1);
    Log::spy();

    $job->handle();

    expectCancelled();
    expect($media->fresh()->toArray())->toBe($before)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'ProcessRestoreDownloadJob: Download cancelled')->once();
});

/**
 * The user cancels the download while yt-dlp runs. Then another process holds
 * the line, for longer than finish() waits.
 */
function cancelBeforeTheLineGetsBusy(): void
{
    test()->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    ytDlpFetches(function () {
        app(DownloadLine::class)->cancel(QueueItem::sole()->queue_id);
        Cache::store('database')->lock('mgd:download-line', 60)->get();

        StoppableProcess::run(new Process(['sleep', '60']));
    });
}

/** Its job has ended without a failure; the row goes once it has been quiet for long. */
function expectCancelledLater(): void
{
    expect(QueueItem::sole()->status)->toBe('cancelling')
        ->and(FailedDownload::count())->toBe(0);

    test()->travel(31)->minutes();
    app(DownloadLine::class)->recoverStale();
    expect(QueueItem::count())->toBe(0);
}

it('does not fail a cancelled download when the line stays busy', function () {
    planAs(new GalleryPlan(GalleryPlanKind::YtDlp));
    cancelBeforeTheLineGetsBusy();
    Log::spy();

    startedDownload('https://example.com/1')->handle();

    Log::shouldHaveReceived('error')->once();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'Could not record that a download finished')->once();
    expectCancelledLater();
});

it('does not fail a cancelled restore when the line stays busy', function () {
    $job = startedRestoreOf(Media::factory()->create(['mime_type' => 'video/mp4', 'source' => 'https://example.com/1', 'path' => 'media/missing.mp4']));
    cancelBeforeTheLineGetsBusy();
    Log::spy();

    $job->handle();

    Log::shouldHaveReceived('error')->once();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'ProcessRestoreDownloadJob: Could not record how a download ended')->once();
    expectCancelledLater();
});

it('logs no failure when the queue gives up on a download that is being cancelled', function () {
    $job = startedDownload('https://example.com/1');
    QueueItem::sole()->update(['status' => 'cancelling']);
    Log::spy();

    $job->failed(new RuntimeException('Timed out'));

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
    Log::shouldNotHaveReceived('error');
});
