<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Jobs\StartDownloadsJob;
use App\Models\Album;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryDownloader;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\Download\GalleryResult;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\DownloadService;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\GalleryDl\GalleryRefusedException;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->storageDir = storage_path('framework/testing/lineflow_'.str_replace('.', '', uniqid('', true)));
    app()->useStoragePath($this->storageDir);
    mkdir(storage_path('app/temp'), 0755, true);
    Storage::fake('public');
    Queue::fake();
    $this->freezeTime();
    makeSite('Example', ['example.com'], ['simultaneous_downloads' => 1, 'wait_min' => 30, 'wait_max' => 30]);
});

afterEach(function () {
    File::deleteDirectory($this->storageDir);
});

/**
 * Every URL is a single video, and $onDownload is what yt-dlp does with it.
 * Returns the URLs it was asked to download.
 */
function videoDownloads(?Closure $onDownload = null): ArrayObject
{
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return new GalleryPlan(GalleryPlanKind::YtDlp);
        }
    });
    $calls = new ArrayObject;
    app()->instance(YtDlpDownloadHandler::class, new class($calls, $onDownload) extends YtDlpDownloadHandler
    {
        public function __construct(private ArrayObject $calls, private ?Closure $onDownload)
        {
            parent::__construct();
        }

        public function download(string $url, string $downloadId, ?callable $progressCallback = null): Media
        {
            $this->calls[] = $url;
            ($this->onDownload ?? fn () => null)($progressCallback);

            return Media::factory()->create(['source' => $url]);
        }
    });

    return $calls;
}

/** The download job handed to a worker last. */
function lastDownloadJob(): ProcessDownloadJob
{
    return Queue::pushed(ProcessDownloadJob::class)->last();
}

/** The site's wait ends, and the delayed job looks at the line. */
function waitForTheSite(): void
{
    test()->travel(30)->seconds();
    (new StartDownloadsJob)->handle(app(DownloadLine::class));
}

function restorableMedia(string $source = 'https://example.com/watch?v=1'): Media
{
    return Media::factory()->create(['name' => 'Clip', 'mime_type' => 'video/mp4', 'source' => $source, 'path' => 'media/missing.mp4']);
}

it('runs a second link from the same site only after the first ends and the wait is over', function () {
    videoDownloads();
    app(DownloadService::class)->downloadFromUrl('https://example.com/1', 'first');
    app(DownloadService::class)->downloadFromUrl('https://example.com/2', 'second');
    Queue::assertPushed(ProcessDownloadJob::class, 1);

    lastDownloadJob()->handle();

    Queue::assertPushed(ProcessDownloadJob::class, 1);
    waitForTheSite();
    Queue::assertPushed(ProcessDownloadJob::class, 2);
    expect(lastDownloadJob()->downloadId)->toBe('second')
        ->and(QueueItem::pluck('queue_id')->all())->toBe(['second']);
});

it('queues an automatic retry behind a link the user starts, and a manual retry ahead of it', function () {
    videoDownloads();
    $failure = fn (string $url) => FailedDownload::create(['url' => $url, 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending', 'retry_count' => 1]);
    app(DownloadService::class)->downloadFromUrl('https://example.com/running', 'running');

    $failure('https://example.com/automatic');
    app(MaintenanceService::class)->retryFailedDownloads();
    app(DownloadService::class)->downloadFromUrl('https://example.com/new', 'new');
    app(DownloadService::class)->retryFailed($failure('https://example.com/manual'));

    foreach (range(1, 3) as $ignored) {
        lastDownloadJob()->handle();
        waitForTheSite();
    }

    expect(Queue::pushed(ProcessDownloadJob::class)->pluck('url')->all())->toBe([
        'https://example.com/running',
        'https://example.com/new',
        'https://example.com/manual',
        'https://example.com/automatic',
    ]);
});

it('puts restored files in the line with their source\'s site', function () {
    $dump = 'CREATE TABLE media (id integer, name text, mime_type text, size integer, file_name text, path text, url text, source text);'."\n";
    foreach (range(1, 3) as $id) {
        $dump .= "INSERT INTO media VALUES({$id},'Clip {$id}','video/mp4',{$id},'{$id}.mp4','media/{$id}.mp4','/storage/media/{$id}.mp4','https://example.com/{$id}');\n";
    }

    $result = app(MaintenanceService::class)->restoreFromBackup($dump);

    expect($result['queued'])->toBe(3);
    Queue::assertPushed(ProcessRestoreDownloadJob::class, 1);
    $rows = QueueItem::orderBy('id')->get();
    expect($rows->pluck('status')->all())->toBe(['starting', 'queued', 'queued'])
        ->and($rows->pluck('priority')->unique()->all())->toBe([DownloadLine::PRIORITY_BACKGROUND])
        ->and($rows->pluck('url')->all())->toBe(['https://example.com/1', 'https://example.com/2', 'https://example.com/3'])
        ->and($rows->pluck('meta.restore_media_id')->all())->toBe(Media::orderBy('id')->pluck('id')->all())
        ->and($rows->pluck('queue_id')->every(fn (string $id) => str_starts_with($id, 'restore_')))->toBeTrue();
});

it('ends a restore in the line, without a failed-download record', function (bool $fails) {
    app()->instance(YtDlpDownloadHandler::class, new class($fails) extends YtDlpDownloadHandler
    {
        public function __construct(private bool $fails)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            if ($this->fails) {
                throw new RuntimeException('Video unavailable');
            }

            file_put_contents($tempDir.'/Clip.mp4', 'video');

            return ['file' => $tempDir.'/Clip.mp4', 'title' => 'Clip', 'captions' => []];
        }
    });
    $media = restorableMedia();
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    app(DownloadLine::class)->start();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->handle();

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0)
        ->and(LaneState::sole()->cooldowns)->toHaveCount(1);
})->with(['that works' => false, 'that fails' => true]);

it('frees the slot of a restore that has nothing to fetch', function () {
    app(DownloadLine::class)->add('r', 'https://example.com/1', DownloadOptions::none(), restoreMediaId: 999);
    app(DownloadLine::class)->start();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->handle();

    expect(QueueItem::count())->toBe(0);
});

it('frees the slot of a restore the queue gave up on', function () {
    $media = restorableMedia();
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    app(DownloadLine::class)->start();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->failed(new RuntimeException('Timed out'));

    expect(QueueItem::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0);
});

it('logs a restore the queue gave up on also when its media record can\'t be read', function (string $error, string $level) {
    $media = restorableMedia();
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    app(DownloadLine::class)->start();
    Media::retrieved(fn () => throw new RuntimeException('disk I/O error'));
    Log::spy();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->failed(new RuntimeException($error));

    Log::shouldHaveReceived($level)->withArgs(fn (string $message, array $context) => $context['mediaId'] === $media->id && $context['error'] === $error)->once();
})->with([
    'throttled' => ['HTTP Error 429: Too Many Requests', 'warning'],
    'failed' => ['Timed out', 'error'],
]);

it('puts a restore queued before the update in the line', function () {
    $media = restorableMedia();

    (new ProcessRestoreDownloadJob($media->id))->handle();

    $row = QueueItem::sole();
    expect($row->priority)->toBe(DownloadLine::PRIORITY_BACKGROUND)
        ->and($row->meta['restore_media_id'])->toBe($media->id)
        ->and($row->status)->toBe('starting');
    Queue::assertPushed(fn (ProcessRestoreDownloadJob $job) => $job->downloadId === $row->queue_id && $job->runToken === $row->run_token);
});

it('does nothing for a job from before the update', function () {
    $calls = videoDownloads();
    app(DownloadLine::class)->add('dl-1', 'https://example.com/1', DownloadOptions::none());

    (new ProcessDownloadJob('https://example.com/1', 'dl-1'))->handle();

    expect($calls)->toHaveCount(0)
        ->and(QueueItem::sole()->status)->toBe('queued');
});

it('records nothing when a job fails after its run was replaced', function () {
    $old = startedDownload('https://example.com/1');
    QueueItem::sole()->update(['run_token' => 'newer']);

    $old->failed(new RuntimeException('Timed out'));

    expect(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('starting');
});

it('records the failure of a job the queue gave up on', function () {
    startedDownload('https://example.com/1')->failed(new RuntimeException('Timed out'));

    expect(FailedDownload::sole()->error_message)->toBe('Timed out')
        ->and(QueueItem::sole()->status)->toBe('failed');
});

it('records nothing when a download throws after its run was replaced', function () {
    videoDownloads(function () {
        QueueItem::sole()->update(['run_token' => 'newer']);

        throw new RuntimeException('Video unavailable');
    });
    config(['mgd.downloads.block_private_hosts' => false]);
    Http::fake(['*' => Http::response('', 404)]);

    startedDownload('https://example.com/1')->handle();

    expect(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('downloading')
        ->and(QueueItem::sole()->run_token)->toBe('newer');
});

it('keeps the download\'s own error when its failure can\'t be recorded', function () {
    Sleep::fake(syncWithCarbon: true);
    Log::spy();
    videoDownloads(function () {
        Cache::store('database')->lock('mgd:download-line', 60)->get();

        throw new RuntimeException('HTTP Error 429: Too Many Requests');
    });

    expect(fn () => startedDownload('https://example.com/1')->handle())
        ->toThrow(RuntimeException::class, 'HTTP Error 429: Too Many Requests');

    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'Could not record how a download ended')->once();
});

it('leaves a download that ended alone when only the record for its retry is missing', function () {
    videoDownloads(fn () => throw new RuntimeException('Video unavailable'));
    FailedDownload::creating(fn () => throw new RuntimeException('disk I/O error'));
    Log::spy();
    $job = startedDownload('https://youtube.com/1');

    $thrown = null;
    try {
        $job->handle();
    } catch (RuntimeException $thrown) {
    }
    $job->failed($thrown);

    expect($thrown?->getMessage())->toBe('Video unavailable')
        ->and(QueueItem::sole()->status)->toBe('failed')
        ->and(QueueItem::sole()->meta['error'])->toBe('Video unavailable');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Could not save a failed download for a retry' && $context['error'] === 'disk I/O error')->once();
    Log::shouldNotHaveReceived('error', fn (string $message) => $message === 'Could not record how a download ended');
});

it('logs why the queue gave up on a download and cleans up, also when the failure can\'t be recorded', function () {
    $staleDirectory = storage_path('app/temp/ytdlp_stale');
    mkdir($staleDirectory);
    touch($staleDirectory, time() - config('mgd.timeouts.stale_temp') - 60);
    FailedDownload::creating(fn () => throw new RuntimeException('disk I/O error'));
    Log::spy();

    expect(fn () => startedDownload('https://example.com/1')->failed(new RuntimeException('Timed out')))->toThrow(RuntimeException::class, 'disk I/O error')
        ->and($staleDirectory)->not->toBeDirectory();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'Download job failed permanently' && $context['error'] === 'Timed out')->once();
});

it('pauses the site and keeps the link when yt-dlp is throttled', function () {
    videoDownloads(fn () => throw new RuntimeException('yt-dlp error: ERROR: HTTP Error 429: Too Many Requests'));
    config(['mgd.downloads.block_private_hosts' => false]);
    Http::fake();
    Log::spy();

    startedDownload('https://example.com/1')->handle();

    Http::assertNothingSent();
    $row = QueueItem::sole();
    expect(FailedDownload::count())->toBe(0)
        ->and($row->status)->toBe('queued')
        ->and($row->meta['throttled'])->toBe(1)
        ->and(LaneState::sole()->isPaused())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'The site asked to slow down' && $context['url'] === 'https://example.com/1')->once();
    Log::shouldNotHaveReceived('error');
});

it('pauses the site when only the direct download is throttled', function (string $ytDlpError) {
    videoDownloads(fn () => throw new RuntimeException($ytDlpError));
    config(['mgd.downloads.block_private_hosts' => false]);
    Http::fake(['*' => Http::response('', 429)]);

    startedDownload('https://example.com/1')->handle();

    expect(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued');
})->with([
    'Unsupported URL',
    // Throttled captions don't count; the direct download's error does.
    "yt-dlp error: ERROR: Unable to download video subtitles for 'en'",
]);

it('pauses the site when the queue gives up on a throttled download', function () {
    Log::spy();

    startedDownload('https://example.com/1')->failed(new RuntimeException('HTTP Error 429: Too Many Requests'));

    expect(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued')
        ->and(LaneState::sole()->isPaused())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'The site asked to slow down' && $context['url'] === 'https://example.com/1')->once();
    Log::shouldNotHaveReceived('error');
});

it('never takes a refused collection for throttling', function () {
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            throw new GalleryRefusedException('This is the "Too Many Requests" subreddit page; mgd downloads single posts.');
        }
    });

    startedDownload('https://example.com/1')->handle();

    expect(FailedDownload::sole()->status)->toBe('failed')
        ->and(QueueItem::sole()->status)->toBe('failed');
});

it('does not retry a refused collection by itself, even when only failed() could record it', function () {
    startedDownload('https://example.com/r/pics')->failed(new GalleryRefusedException('This is a subreddit page; mgd downloads single posts.'));

    expect(FailedDownload::sole()->status)->toBe('failed')
        ->and(FailedDownload::sole()->next_retry_at)->toBeNull();
});

it('fails a link for good on its third pause', function () {
    videoDownloads(fn () => throw new RuntimeException('HTTP Error 429: Too Many Requests'));

    startedDownload('https://example.com/1', attributes: ['meta' => ['throttled' => 2]])->handle();

    $failure = FailedDownload::sole();
    expect($failure->status)->toBe('failed')
        ->and($failure->next_retry_at)->toBeNull()
        ->and(QueueItem::sole()->status)->toBe('failed')
        ->and(LaneState::sole()->isPaused())->toBeTrue();
});

it('stops an album at the first throttled item and keeps the saved ones', function () {
    $url = 'https://example.com/post/1';
    $post = GalleryDlPost::fromJson((string) json_encode([
        [2, ['category' => 'example', 'subcategory' => 'post', 'id' => '1', 'title' => 'Post']],
        [3, 'ytdl:https://example.com/video/1', ['category' => 'example', 'extension' => 'mp4']],
        [3, 'https://example.com/img/2.jpg', ['category' => 'example', 'extension' => 'jpg']],
        [3, 'ytdl:https://example.com/video/3', ['category' => 'example', 'extension' => 'mp4']],
    ]), $url);
    app()->instance(GalleryPlanner::class, new class($post) extends GalleryPlanner
    {
        public function __construct(private GalleryDlPost $post) {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return new GalleryPlan(GalleryPlanKind::Album, $this->post);
        }
    });
    app()->instance(GalleryDl::class, new class extends GalleryDl
    {
        public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
        {
            foreach ($items as $item) {
                $image = imagecreatetruecolor(4, 4);
                imagejpeg($image, sprintf('%s/item_%04d.jpg', $directory, $item->index));
            }

            return '';
        }
    });
    $fetched = new ArrayObject;
    app()->instance(YtDlpDownloadHandler::class, new class($fetched) extends YtDlpDownloadHandler
    {
        public function __construct(private ArrayObject $fetched)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            $this->fetched[] = $url;

            throw new RuntimeException('HTTP Error 429: Too Many Requests');
        }
    });

    startedDownload($url)->handle();

    expect($fetched->getArrayCopy())->toBe(['https://example.com/video/1'])
        ->and(Album::sole()->items->pluck('position')->all())->toBe([2])
        ->and(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued')
        ->and(LaneState::sole()->isPaused())->toBeTrue();
});

/** PHP code that prints gallery-dl's listing of a post with $files images. */
function listsImages(int $files): string
{
    $entries = [[2, ['category' => 'example', 'subcategory' => 'post', 'id' => '1', 'title' => 'Post']]];
    foreach (range(1, $files) as $n) {
        $entries[] = [3, "https://example.com/img/{$n}.jpg", ['category' => 'example', 'extension' => 'jpg']];
    }

    return 'echo '.var_export((string) json_encode($entries), true).';';
}

it('never uses a listing that was cut short by a 429', function () {
    fakeGalleryDlRuns('fwrite(STDERR, "[example][info] Waiting for 1 minutes until 12:00:00 (429 Too Many Requests)\\n");'.listsImages(3));

    startedDownload('https://example.com/post/1')->handle();

    expect(Album::count())->toBe(0)
        ->and(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued')
        ->and(LaneState::sole()->isPaused())->toBeTrue();
});

it('keeps the files an album got before a 429, and gets the rest after the pause', function () {
    $savesImages = fn (int ...$indexes) => implode('', array_map(fn (int $index) => sprintf('imagejpeg(imagecreatetruecolor(4, 4), "item_%1$04d.jpg"); echo getcwd()."/item_%1$04d.jpg\n";', $index), $indexes));
    fakeGalleryDlRuns(listsImages(3), $savesImages(1, 2).'fwrite(STDERR, "[downloader.http][warning] \'429 Too Many Requests\' for \'https://example.com/img/3.jpg\' (5/6)\n"); sleep(60);');

    startedDownload('https://example.com/post/1')->handle();

    expect(Album::sole()->expected_count)->toBe(3)
        ->and(Album::sole()->items->pluck('position')->all())->toBe([1, 2])
        ->and(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued')
        ->and(LaneState::sole()->isPaused())->toBeTrue();

    fakeGalleryDlRuns(listsImages(3), $savesImages(3));
    app(DownloadLine::class)->resume(LaneState::sole()->key);
    lastDownloadJob()->handle();

    expect(Album::sole()->items->pluck('position')->all())->toBe([1, 2, 3])
        ->and(QueueItem::count())->toBe(0);
});

it('pauses the site when a linked post was throttled, behind another error', function () {
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return new GalleryPlan(GalleryPlanKind::Album);
        }
    });
    app()->instance(GalleryDownloader::class, new class extends GalleryDownloader
    {
        public function __construct() {}

        public function download(string $url, GalleryPlan $plan, DownloadOptions $options, ?callable $onItem = null): GalleryResult
        {
            return new GalleryResult(null, null, saved: 1, expected: 2, errors: ['Item 2: HTTP Error 404'], failedLinks: ['Linked post https://example.com/a could not be read: 429 Too Many Requests']);
        }
    });

    startedDownload('https://example.com/1')->handle();

    expect(FailedDownload::count())->toBe(0)
        ->and(QueueItem::sole()->status)->toBe('queued');
});

it('pauses the site and keeps a throttled restore, and drops it on its third pause', function (int $pauses, ?string $status) {
    app()->instance(YtDlpDownloadHandler::class, new class extends YtDlpDownloadHandler
    {
        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            throw new RuntimeException('HTTP Error 429: Too Many Requests');
        }
    });
    Log::spy();
    $media = restorableMedia();
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    QueueItem::sole()->update(['meta' => ['throttled' => $pauses, 'restore_media_id' => $media->id]]);
    app(DownloadLine::class)->start();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->handle();

    expect(QueueItem::first()?->status)->toBe($status)
        ->and(FailedDownload::count())->toBe(0)
        ->and(LaneState::sole()->isPaused())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'ProcessRestoreDownloadJob: The site asked to slow down' && $context['url'] === $media->source)->once();
    if ($status === null) {
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'ProcessRestoreDownloadJob: Download failed' && $context['source'] === $media->source)->once();
    } else {
        Log::shouldNotHaveReceived('error');
    }
})->with(['the first time' => [0, 'queued'], 'the third time' => [2, null]]);

it('ends a restore also when its media record can\'t be read any more', function (string $error, ?string $status, string $level, string $sourceKey) {
    app()->instance(YtDlpDownloadHandler::class, new class($error) extends YtDlpDownloadHandler
    {
        public function __construct(private string $error)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            Media::retrieved(fn () => throw new RuntimeException('disk I/O error'));

            throw new RuntimeException($this->error);
        }
    });
    Log::spy();
    app(DownloadLine::class)->add('r', 'https://example.com/1', DownloadOptions::none(), restoreMediaId: restorableMedia('https://example.com/1')->id);
    app(DownloadLine::class)->start();

    Queue::pushed(ProcessRestoreDownloadJob::class)->sole()->handle();

    expect(QueueItem::first()?->status)->toBe($status);
    Log::shouldHaveReceived($level)->withArgs(fn (string $message, array $context) => $context['error'] === $error && $context[$sourceKey] === 'https://example.com/1')->once();
})->with([
    'throttled' => ['HTTP Error 429: Too Many Requests', 'queued', 'warning', 'url'],
    'failed' => ['Video unavailable', null, 'error', 'source'],
]);

/** Every URL is an album of two items, and reports when the first is saved. */
function albumDownloads(): void
{
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return new GalleryPlan(GalleryPlanKind::Album);
        }
    });
    app()->instance(GalleryDownloader::class, new class extends GalleryDownloader
    {
        public function __construct() {}

        public function download(string $url, GalleryPlan $plan, DownloadOptions $options, ?callable $onItem = null): GalleryResult
        {
            $onItem(1, 2);

            return new GalleryResult(null, null, saved: 2, expected: 2);
        }
    });
}

it('goes on with a download whose progress can\'t be saved, but hides no other fault', function (string $progress, Throwable $error, bool $fails) {
    $progress === 'album_progress' ? albumDownloads() : videoDownloads(fn (callable $onProgress) => $onProgress(50.0));
    app()->instance(DownloadLine::class, new class($progress, $error) extends DownloadLine
    {
        public function __construct(private string $failing, private Throwable $error) {}

        public function progress(string $id, string $token, array $meta): void
        {
            if (isset($meta[$this->failing])) {
                throw $this->error;
            }
        }
    });

    startedDownload('https://youtube.com/1')->handle();

    expect(QueueItem::pluck('status')->all())->toBe($fails ? ['failed'] : [])
        ->and(FailedDownload::pluck('error_message')->all())->toBe($fails ? [$error->getMessage()] : []);
})->with(['method', 'progress', 'album_progress'])->with([
    'the database is locked' => [new PDOException('database is locked'), false],
    'anything else' => [new LogicException('No such key'), true],
]);

it('does not record a finished download as failed when the line stays busy', function () {
    FailedDownload::create(['url' => 'https://example.com/1', 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'retrying', 'retry_count' => 1]);
    Sleep::fake(syncWithCarbon: true);
    videoDownloads(fn () => Cache::store('database')->lock('mgd:download-line', 60)->get());

    startedDownload('https://example.com/1')->handle();

    expect(FailedDownload::sole()->status)->toBe('resolved')
        ->and(QueueItem::sole()->status)->toBe('downloading');
});

it('resolves the failures of a link that is downloaded after all, and of no other', function (string $status) {
    videoDownloads();
    $same = FailedDownload::factory()->create(['url' => 'https://example.com/1', 'status' => $status]);
    $other = FailedDownload::factory()->create(['url' => 'https://example.com/2', 'status' => $status]);

    startedDownload('https://example.com/1')->handle();

    expect($same->fresh()->status)->toBe('resolved')
        ->and($other->fresh()->status)->toBe($status);
})->with(['pending', 'retrying', 'failed']);

it('leaves no failure behind when the cancel comes after the download ended', function () {
    videoDownloads();
    app()->instance(DownloadLine::class, new class extends DownloadLine
    {
        public function finish(string $id, string $token, Outcome $outcome, ?string $message = null): ?Outcome
        {
            $applied = parent::finish($id, $token, $outcome, $message);
            $this->cancel($id, 'https://example.com/1');

            return $applied;
        }
    });
    $failure = FailedDownload::factory()->create(['url' => 'https://example.com/1', 'status' => 'pending']);

    startedDownload('https://example.com/1')->handle();

    expect(Media::count())->toBe(1)
        ->and($failure->fresh()->status)->toBe('resolved');
});

/** Run a restore whose end can't be recorded, as the line stays busy. $fetch is what yt-dlp does. */
function restoreWhileTheLineIsBusy(Closure $fetch): ProcessRestoreDownloadJob
{
    Sleep::fake(syncWithCarbon: true);
    app()->instance(YtDlpDownloadHandler::class, new class($fetch) extends YtDlpDownloadHandler
    {
        public function __construct(private Closure $fetch)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            Cache::store('database')->lock('mgd:download-line', 60)->get();

            return ($this->fetch)($tempDir);
        }
    });
    $media = restorableMedia();
    app(DownloadLine::class)->add('r', $media->source, DownloadOptions::none(), restoreMediaId: $media->id);
    app(DownloadLine::class)->start();

    return Queue::pushed(ProcessRestoreDownloadJob::class)->sole();
}

it('does not fail a restore that worked when the line stays busy', function () {
    $job = restoreWhileTheLineIsBusy(function (string $directory) {
        file_put_contents($directory.'/Clip.mp4', 'video');

        return ['file' => $directory.'/Clip.mp4', 'title' => 'Clip', 'captions' => []];
    });
    Log::spy();

    $job->handle();

    expect(Storage::disk('public')->exists(Media::sole()->path))->toBeTrue()
        ->and(QueueItem::sole()->status)->toBe('downloading');
    Log::shouldHaveReceived('error')->once();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'ProcessRestoreDownloadJob: Could not record how a download ended')->once();
});

it('keeps a throttled restore in the line when only failed() can record it', function () {
    $job = restoreWhileTheLineIsBusy(fn () => throw new RuntimeException('HTTP Error 429: Too Many Requests'));

    $thrown = null;
    try {
        $job->handle();
    } catch (RuntimeException $thrown) {
    }
    expect($thrown?->getMessage())->toBe('HTTP Error 429: Too Many Requests');

    $this->travel(61)->seconds();
    Log::spy();
    $job->failed($thrown);

    expect(QueueItem::sole()->status)->toBe('queued')
        ->and(LaneState::sole()->isPaused())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'ProcessRestoreDownloadJob: The site asked to slow down')->once();
    Log::shouldNotHaveReceived('error');
});
