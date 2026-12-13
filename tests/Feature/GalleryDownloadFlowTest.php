<?php

use App\Jobs\ProcessDownloadJob;
use App\Models\Album;
use App\Models\FailedDownload;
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
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryRefusedException;
use App\Support\Deadline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const GALLERY_URL = 'https://www.reddit.com/r/OldSchoolCool/comments/1yijy9d/shakira_in_the_1990s/';

// Against a throwaway storage directory: in the dev container storage/ is
// the live app storage, and storage/app/temp holds the downloads that run.
beforeEach(function () {
    $this->storageDir = storage_path('framework/testing/galleryflow_'.str_replace('.', '', uniqid('', true)));
    app()->useStoragePath($this->storageDir);
    mkdir(storage_path('app/temp'), 0755, true);
    Queue::fake();
    app(DownloadService::class)->addToQueue('dl-1', GALLERY_URL, 'yt-dlp');
});

afterEach(function () {
    File::deleteDirectory($this->storageDir);
});

/**
 * Bind a planner that returns $plan, or throws it when it is a Throwable.
 */
function planGalleryAs(GalleryPlan|Throwable $plan): void
{
    app()->instance(GalleryPlanner::class, new class($plan) extends GalleryPlanner
    {
        public function __construct(private GalleryPlan|Throwable $plan) {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            if ($this->plan instanceof Throwable) {
                throw $this->plan;
            }

            return $this->plan;
        }
    });
}

/**
 * Bind a downloader that reports progress and returns what $result builds.
 */
function downloadGalleryAs(Closure $result): void
{
    app()->instance(GalleryDownloader::class, new class($result) extends GalleryDownloader
    {
        public function __construct(private Closure $result) {}

        public function download(string $url, GalleryPlan $plan, DownloadOptions $options, ?callable $onItem = null): GalleryResult
        {
            if ($onItem !== null) {
                $onItem(3, 12);
            }

            return ($this->result)();
        }
    });
}

function ytDlpCalls(): ArrayObject
{
    $calls = new ArrayObject;

    app()->instance(YtDlpDownloadHandler::class, new class($calls) extends YtDlpDownloadHandler
    {
        public function __construct(private ArrayObject $calls)
        {
            parent::__construct();
        }

        public function download(string $url, string $downloadId, ?callable $progressCallback = null): Media
        {
            $this->calls[] = $url;

            return Media::factory()->create(['source' => $url]);
        }
    });

    return $calls;
}

function albumPlanFor(string $fixture = 'reddit-gallery'): GalleryPlan
{
    return new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson(galleryDlFixture($fixture), GALLERY_URL));
}

function runGalleryJob(): void
{
    (new ProcessDownloadJob(GALLERY_URL, 'dl-1'))->handle();
}

describe('gallery downloads in the download job', function () {
    it('refuses a collection once, for good', function () {
        planGalleryAs(new GalleryRefusedException('This is a Reddit subreddit page; mgd downloads single posts.'));

        runGalleryJob();

        $row = FailedDownload::sole();
        expect($row->status)->toBe('failed')
            ->and($row->retry_count)->toBe(1)
            ->and($row->next_retry_at)->toBeNull()
            ->and($row->error_message)->toBe('This is a Reddit subreddit page; mgd downloads single posts.')
            ->and(QueueItem::where('queue_id', 'dl-1')->sole()->status)->toBe('failed');
    });

    it('does not fall back to yt-dlp when gallery-dl fails', function () {
        planGalleryAs(new GalleryDlException("You've been blocked by network security."));
        $ytDlp = ytDlpCalls();

        runGalleryJob();

        $row = FailedDownload::sole();
        expect($ytDlp)->toHaveCount(0)
            ->and($row->status)->toBe('pending')
            ->and($row->method)->toBe('gallery-dl')
            ->and($row->error_message)->toContain('blocked by network security');
    });

    it('records a partial album as a retryable failure and keeps it', function () {
        planGalleryAs(albumPlanFor('mixed'));
        $album = Album::factory()->create(['expected_count' => 4]);
        downloadGalleryAs(fn () => new GalleryResult($album, null, saved: 3, expected: 4, errors: ['Item 4: ERROR: Unable to download video']));

        runGalleryJob();

        $row = FailedDownload::sole();
        expect(Album::find($album->id))->not->toBeNull()
            ->and($row->status)->toBe('pending')
            ->and($row->error_message)->toBe('Saved 3 of 4 items. Item 4: ERROR: Unable to download video')
            ->and(QueueItem::where('queue_id', 'dl-1')->sole()->status)->toBe('failed');
    });

    it('gives the download a deadline short of the job\'s timeout, and only while it runs', function () {
        planGalleryAs(albumPlanFor());
        $album = Album::factory()->create(['expected_count' => 5]);
        $left = null;
        downloadGalleryAs(function () use ($album, &$left) {
            $left = app(Deadline::class)->cap(0);

            return new GalleryResult($album, null, saved: 5, expected: 5);
        });

        runGalleryJob();

        expect($left)->toBeGreaterThan(6000.0)->toBeLessThan((float) (new ProcessDownloadJob('x', 'y'))->timeout)
            ->and(app(Deadline::class)->passed())->toBeFalse()
            ->and(app(Deadline::class)->cap(99999))->toBe(99999.0);
    });

    it('records an album missing a linked post as a retryable failure', function () {
        planGalleryAs(albumPlanFor());
        $album = Album::factory()->create(['expected_count' => 5]);
        downloadGalleryAs(fn () => new GalleryResult($album, null, saved: 5, expected: 5, failedLinks: ['Linked post https://imgur.com/a/gone could not be read: gone']));

        runGalleryJob();

        expect(FailedDownload::sole()->error_message)->toBe('Saved 5 of 5 items. Linked post https://imgur.com/a/gone could not be read: gone')
            ->and(FailedDownload::sole()->status)->toBe('pending');
    });

    it('resolves the failure once a retry completes the album', function () {
        FailedDownload::create(['url' => GALLERY_URL, 'method' => 'gallery-dl', 'error_message' => 'Saved 3 of 4 items.', 'status' => 'retrying', 'retry_count' => 1]);
        planGalleryAs(albumPlanFor());
        $album = Album::factory()->create(['expected_count' => 4]);
        downloadGalleryAs(fn () => new GalleryResult($album, null, saved: 4, expected: 4));

        runGalleryJob();

        expect(FailedDownload::sole()->status)->toBe('resolved')
            ->and(QueueItem::where('queue_id', 'dl-1')->exists())->toBeFalse();
    });

    it('marks an already complete album as skipped', function () {
        planGalleryAs(albumPlanFor());
        $album = Album::factory()->create(['title' => 'Shakira in the 1990s', 'expected_count' => 5]);
        downloadGalleryAs(fn () => new GalleryResult($album, null, saved: 5, expected: 5, alreadyComplete: true));

        runGalleryJob();

        $item = QueueItem::where('queue_id', 'dl-1')->sole();
        expect($item->status)->toBe('skipped')
            ->and($item->meta['error'])->toBe('Already downloaded as album "Shakira in the 1990s"')
            ->and(FailedDownload::count())->toBe(0);
    });

    it('shows album progress on the queue item', function () {
        planGalleryAs(albumPlanFor());
        $progress = new ArrayObject;
        $album = Album::factory()->create(['expected_count' => 12]);
        downloadGalleryAs(function () use ($progress, $album) {
            $progress[] = QueueItem::where('queue_id', 'dl-1')->sole()->meta;

            return new GalleryResult($album, null, saved: 12, expected: 12);
        });

        runGalleryJob();

        expect($progress[0]['album_progress'])->toBe('3 of 12')
            ->and($progress[0]['method'])->toBe('gallery-dl');
    });

    it('still sends a single video through yt-dlp', function () {
        planGalleryAs(new GalleryPlan(GalleryPlanKind::YtDlp, GalleryDlPost::fromJson(galleryDlFixture('imgur-single-video'), GALLERY_URL)));
        $ytDlp = ytDlpCalls();

        runGalleryJob();

        expect($ytDlp->getArrayCopy())->toBe([GALLERY_URL])
            ->and(QueueItem::where('queue_id', 'dl-1')->exists())->toBeFalse();
    });

    it('takes the yt-dlp path when gallery-dl does not support the URL', function () {
        $ytDlp = ytDlpCalls();

        runGalleryJob();

        expect($ytDlp->getArrayCopy())->toBe([GALLERY_URL]);
    });
});
