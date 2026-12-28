<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\CaptionSource;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Support\Deadline;
use App\Support\MediaFilename;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * A restore job whose yt-dlp runs are the PHP code $code, run in the
 * download's temp directory by the yt-dlp download handler (see
 * ytDlpHandlerRunning()), as if the video were titled "Clip".
 */
function restoreJobRunning(string $code, int $mediaId = 1): ProcessRestoreDownloadJob
{
    app()->instance(YtDlpDownloadHandler::class, ytDlpHandlerRunning($code, title: 'Clip'));

    return startedRestore($mediaId);
}

/** The job of a restore the line has handed to a worker. */
function startedRestore(int $mediaId): ProcessRestoreDownloadJob
{
    startedDownload('https://example.com/restore', attributes: ['meta' => ['restore_media_id' => $mediaId]]);

    return new ProcessRestoreDownloadJob($mediaId, 'dl-1', QueueItem::sole()->run_token);
}

describe('ProcessRestoreDownloadJob videos', function () {
    beforeEach(function () {
        Storage::fake('public');
        $this->cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Example', ['example.com'])->storeCookies(".example.com\tTRUE\t/\tTRUE\t9999999999\tsession\tx\n");
        $this->media = Media::factory()->create([
            'name' => 'Clip',
            'mime_type' => 'video/mp4',
            'source' => 'https://example.com/watch?v=1',
            'path' => 'media/missing.mp4',
        ]);
        $this->restoreFolders = fn () => glob(storage_path('app/temp/restore_*'), GLOB_ONLYDIR) ?: [];
    });

    afterEach(function () {
        File::deleteDirectory($this->cookiesDir);
    });

    it('downloads the video again the way a regular download does, with its source\'s site settings', function () {
        $calls = new ArrayObject;
        app()->instance(YtDlpDownloadHandler::class, new class($calls) extends YtDlpDownloadHandler
        {
            public function __construct(private ArrayObject $calls)
            {
                parent::__construct();
            }

            public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
            {
                $this->calls[] = ['url' => $url, 'siteUrl' => $siteUrl, 'tempDir' => basename($tempDir)];
                file_put_contents($tempDir.'/Clip.mp4', 'video');

                return ['file' => $tempDir.'/Clip.mp4', 'title' => 'Clip', 'captions' => []];
            }
        });

        startedRestore($this->media->id)->handle();

        expect($calls)->toHaveCount(1)
            ->and($calls[0]['url'])->toBe('https://example.com/watch?v=1')
            ->and($calls[0]['siteUrl'])->toBeNull()
            ->and($calls[0]['tempDir'])->toStartWith('restore_')
            ->and(Storage::disk('public')->get($this->media->fresh()->path))->toBe('video');
    });

    it('restores a video and leaves no temp folder behind, caption files included', function () {
        fakeYtDlpArgumentHelper(['changed' => []]);
        $before = ($this->restoreFolders)();

        // yt-dlp keeps the caption files it embedded when asked for --write-subs.
        restoreJobRunning('file_put_contents("Clip.mp4", "video"); file_put_contents("Clip.en.vtt", "WEBVTT\n");', $this->media->id)->handle();

        expect($this->media->fresh()->path)->not->toBe('media/missing.mp4')
            ->and(Storage::disk('public')->exists($this->media->fresh()->path))->toBeTrue()
            ->and(($this->restoreFolders)())->toBe($before);
    });

    it('brings the video\'s captions back with it', function () {
        fakeYtDlpArgumentHelper(['changed' => []]);

        restoreJobRunning(ytDlpRunWritingCaptions(), $this->media->id)->handle();

        $media = $this->media->fresh();
        $caption = $media->captions()->sole();
        expect($caption->language)->toBe('en')
            ->and($caption->label)->toBe('English')
            ->and($caption->source)->toBe(CaptionSource::Uploader)
            ->and($caption->path)->toBe(dirname($media->path).'/'.MediaFilename::captionName($media->file_name, 'en'))
            ->and(Storage::disk('public')->get($caption->path))->toBe("WEBVTT\n");
    });

    it('leaves no temp folder behind when the video download fails', function () {
        fakeYtDlpArgumentHelper(['changed' => []]);
        $before = ($this->restoreFolders)();

        restoreJobRunning('file_put_contents("Clip.en.vtt", "WEBVTT\n"); fwrite(STDERR, "ERROR: [youtube] abc: Video unavailable\n"); exit(1);', $this->media->id)->handle();

        expect($this->media->fresh()->path)->toBe('media/missing.mp4')
            ->and(($this->restoreFolders)())->toBe($before);
    });

    it('logs why the download failed in the words a regular download uses', function () {
        fakeYtDlpArgumentHelper(['changed' => []]);
        Log::spy();

        restoreJobRunning(ytDlpRunFailingAfterExpiredCookies(), $this->media->id)->handle();

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context) => $message === 'ProcessRestoreDownloadJob: Download failed'
                && str_starts_with($context['error'], 'The Example site\'s cookies have expired.')
                && ! str_contains($context['error'], 'WARNING')
        );
    });
});

describe('ProcessRestoreDownloadJob images', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('re-fetches an image item with gallery-dl', function () {
        $calls = new ArrayObject;
        app()->instance(GalleryDl::class, new class($calls) extends GalleryDl
        {
            public function __construct(private ArrayObject $calls)
            {
                parent::__construct();
            }

            public function listPost(string $url, GalleryDlRunOptions $options, string $workingDirectory): GalleryDlPost
            {
                $this->calls[] = ['list', $url];

                return GalleryDlPost::fromJson(galleryDlFixture('imgur-single-image'), $url);
            }

            public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
            {
                $this->calls[] = ['download', $url, count($items)];
                $image = imagecreatetruecolor(4, 4);
                imagejpeg($image, sprintf('%s/item_%04d.%s', $directory, $items[0]->index, $items[0]->extension));
                imagedestroy($image);

                return '';
            }
        });
        $media = Media::factory()->create([
            'name' => 'Sunset',
            'mime_type' => 'image/jpeg',
            'source' => 'https://i.imgur.com/Ab3dE7g.jpg',
            'path' => 'media/missing.jpg',
            'file_name' => 'missing.jpg',
            'thumbnail_path' => null,
        ]);

        startedRestore($media->id)->handle();

        $media->refresh();
        expect($calls->getArrayCopy())->toBe([
            ['list', 'https://i.imgur.com/Ab3dE7g.jpg'],
            ['download', 'https://i.imgur.com/Ab3dE7g.jpg', 1],
        ])
            ->and($media->path)->not->toBe('media/missing.jpg')
            ->and($media->path)->toEndWith('.jpg')
            ->and(Storage::disk('public')->exists($media->path))->toBeTrue()
            ->and($media->url)->toBe('/storage/'.$media->path)
            ->and(glob(storage_path('app/temp/gallerydl_restore_*')))->toBe([]);
    });

    it('never restores an image as a file the web server would run', function () {
        app()->instance(GalleryDl::class, new class extends GalleryDl
        {
            public function listPost(string $url, GalleryDlRunOptions $options, string $workingDirectory): GalleryDlPost
            {
                return GalleryDlPost::fromJson(galleryDlFixture('imgur-single-image'), $url);
            }

            public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
            {
                // Listed as a JPEG, but named otherwise once it is fetched.
                file_put_contents(sprintf('%s/item_%04d.php', $directory, $items[0]->index), '<?php echo "ran";');

                return '';
            }
        });
        $media = Media::factory()->create([
            'mime_type' => 'image/jpeg',
            'source' => 'https://i.imgur.com/Ab3dE7g.jpg',
            'path' => 'media/missing.jpg',
        ]);

        startedRestore($media->id)->handle();

        expect(Storage::disk('public')->allFiles('media'))->toHaveCount(1)
            ->and(Storage::disk('public')->allFiles('media')[0])->toEndWith('.jpg');
    });

    it('re-fetches an image from the page its source points at', function () {
        // An image saved from https://imgur.com/gallery/… : that page only
        // points at the image's own page, which gallery-dl lists instead.
        $calls = new ArrayObject;
        app()->instance(GalleryDl::class, new class($calls) extends GalleryDl
        {
            public function __construct(private ArrayObject $calls)
            {
                parent::__construct();
            }

            public function listPost(string $url, GalleryDlRunOptions $options, string $workingDirectory): GalleryDlPost
            {
                return GalleryDlPost::fromJson(galleryDlFixture('imgur-single-image'), 'https://imgur.com/Ab3dE7g');
            }

            public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
            {
                $this->calls[] = $url;
                $left = app(Deadline::class)->cap(0);
                $this->calls[] = $left > 0 && $left <= 7200 - ProcessDownloadJob::WRAP_UP_SECONDS ? 'within the deadline' : 'no deadline';
                $image = imagecreatetruecolor(4, 4);
                imagejpeg($image, sprintf('%s/item_%04d.%s', $directory, $items[0]->index, $items[0]->extension));
                imagedestroy($image);

                return '';
            }
        });
        $media = Media::factory()->create([
            'mime_type' => 'image/jpeg',
            'source' => 'https://imgur.com/gallery/sunset-Ab3dE7g',
            'path' => 'media/missing.jpg',
        ]);

        startedRestore($media->id)->handle();

        expect($calls->getArrayCopy())->toBe(['https://imgur.com/Ab3dE7g', 'within the deadline'])
            ->and(app(Deadline::class)->passed())->toBeFalse()
            ->and(Storage::disk('public')->exists($media->refresh()->path))->toBeTrue();
    });
});
