<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\CaptionSource;
use App\Models\Media;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\Download\YtDlpCaptions;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\Sites\SiteCookieCopy;
use App\Settings\MaintenanceSettings;
use App\Support\Deadline;
use App\Support\MediaFilename;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

function restoreJobCommand(string $url = 'https://example.com/watch?v=1', ?SiteCookieCopy $cookies = null): array
{
    $job = new ProcessRestoreDownloadJob(1);

    return (new ReflectionMethod($job, 'buildCommand'))->invoke($job, $url, '/tmp/restore/%(title)s.%(ext)s', $cookies);
}

/**
 * A restore job whose yt-dlp run is the PHP code $code, run in the run's
 * temp directory.
 */
function restoreJobRunning(string $code, int $mediaId = 1): ProcessRestoreDownloadJob
{
    return new class($mediaId, $code) extends ProcessRestoreDownloadJob
    {
        public function __construct(int $mediaId, private string $code)
        {
            parent::__construct($mediaId);
        }

        protected function process(array $command, string $workingDirectory): Process
        {
            return new Process([PHP_BINARY, '-r', $this->code], $workingDirectory);
        }
    };
}

function restoreDownloadWithYtdlp(ProcessRestoreDownloadJob $job, string $tempDir, string $url = 'https://example.com/watch?v=1'): string
{
    return (new ReflectionMethod(ProcessRestoreDownloadJob::class, 'downloadWithYtdlp'))->invoke($job, $url, $tempDir);
}

describe('ProcessRestoreDownloadJob yt-dlp command', function () {
    beforeEach(function () {
        $this->cookiesDir = useTemporaryCookiesDirectory();
        $this->runDir = storage_path('framework/testing/run_'.str_replace('.', '', uniqid('', true)));
        File::ensureDirectoryExists($this->runDir);
        $this->site = makeSite('Example', ['example.com']);
        $this->site->storeCookies(".example.com\tTRUE\t/\tTRUE\t9999999999\tsession\tx\n");

        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = '--add-headers "Referer: https://example.com"';
        $settings->save();
    });

    afterEach(function () {
        File::deleteDirectory($this->cookiesDir);
        File::deleteDirectory($this->runDir);
    });

    it('gives yt-dlp the run\'s copy of the site cookies', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);
        $copy = SiteCookieCopy::create($this->site, $this->runDir);

        expect(restoreJobCommand('https://example.com/watch?v=1', $copy))->toContain('--cookies', $copy->path)
            ->and(restoreJobCommand('https://other.example.net/v'))->not->toContain('--cookies');
    });

    it('adds the validated extra arguments right before the URL', function () {
        $helper = fakeYtDlpArgumentHelper(['changed' => ['headers']]);

        expect(array_slice(restoreJobCommand(), -4))->toBe([
            '--add-headers', 'Referer: https://example.com', '--', 'https://example.com/watch?v=1',
        ])->and($helper)->toHaveCount(1);
    });

    it('asks for captions the way a regular download does', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);

        $command = restoreJobCommand();
        $at = array_search('--ignore-errors', $command, true);

        expect($at)->toBeInt()
            ->and(array_slice($command, (int) $at, count(YtDlpCaptions::arguments('/tmp/restore'))))->toBe(YtDlpCaptions::arguments('/tmp/restore'));
    });

    it('keeps the video when yt-dlp could not download a caption, and logs the caption', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);
        Log::spy();

        $file = restoreDownloadWithYtdlp(restoreJobRunning(
            'file_put_contents("Clip.mp4", "video"); fwrite(STDERR, "WARNING: Unable to download video subtitles for \'en\': HTTP Error 429: Too Many Requests\n");'
        ), $this->runDir.'/restore');

        expect($file)->toBe($this->runDir.'/restore/Clip.mp4');
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context === [
                'url' => 'https://example.com/watch?v=1',
                'error' => "Unable to download video subtitles for 'en': HTTP Error 429: Too Many Requests",
            ]
        );
    });

    it('restores a video and leaves no temp folder behind, caption files included', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);
        Storage::fake('public');
        $media = Media::factory()->create([
            'name' => 'Clip',
            'mime_type' => 'video/mp4',
            'source' => 'https://example.com/watch?v=1',
            'path' => 'media/missing.mp4',
        ]);
        $restoreFolders = fn () => glob(storage_path('app/temp/restore_*'), GLOB_ONLYDIR) ?: [];
        $before = $restoreFolders();

        // yt-dlp keeps the caption files it embedded when asked for --write-subs.
        restoreJobRunning('file_put_contents("Clip.mp4", "video"); file_put_contents("Clip.en.vtt", "WEBVTT\n");', $media->id)->handle();

        expect($media->fresh()->path)->not->toBe('media/missing.mp4')
            ->and(Storage::disk('public')->exists($media->fresh()->path))->toBeTrue()
            ->and($restoreFolders())->toBe($before);
    });

    it('brings the video\'s captions back with it', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);
        Storage::fake('public');
        $media = Media::factory()->create([
            'name' => 'Clip',
            'mime_type' => 'video/mp4',
            'source' => 'https://example.com/watch?v=1',
            'path' => 'media/missing.mp4',
        ]);

        restoreJobRunning(ytDlpRunWritingCaptions(), $media->id)->handle();

        $media->refresh();
        $caption = $media->captions()->sole();
        expect($caption->language)->toBe('en')
            ->and($caption->label)->toBe('English')
            ->and($caption->source)->toBe(CaptionSource::Uploader)
            ->and($caption->path)->toBe(dirname($media->path).'/'.MediaFilename::captionName($media->file_name, 'en'))
            ->and(Storage::disk('public')->get($caption->path))->toBe("WEBVTT\n");
    });

    it('leaves no temp folder behind when the video download fails', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);
        Storage::fake('public');
        $media = Media::factory()->create([
            'name' => 'Clip',
            'mime_type' => 'video/mp4',
            'source' => 'https://example.com/watch?v=1',
            'path' => 'media/missing.mp4',
        ]);
        $restoreFolders = fn () => glob(storage_path('app/temp/restore_*'), GLOB_ONLYDIR) ?: [];
        $before = $restoreFolders();

        restoreJobRunning('file_put_contents("Clip.en.vtt", "WEBVTT\n"); fwrite(STDERR, "ERROR: [youtube] abc: Video unavailable\n"); exit(1);', $media->id)->handle();

        expect($media->fresh()->path)->toBe('media/missing.mp4')
            ->and($restoreFolders())->toBe($before);
    });

    it('keeps yt-dlp\'s warnings out of the message of a failed restore download', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);

        $job = restoreJobRunning('fwrite(STDERR, "WARNING: [youtube] Falling back to generic n function search\nERROR: [youtube] abc: Video unavailable\n"); exit(1);');

        expect(fn () => restoreDownloadWithYtdlp($job, $this->runDir.'/restore'))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())
                ->toContain('yt-dlp error: ERROR: [youtube] abc: Video unavailable')
                ->not->toContain('WARNING'));
    });

    it('says the site\'s cookies have expired when yt-dlp warned so and the restore download failed', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers']]);

        $job = restoreJobRunning(ytDlpRunFailingAfterExpiredCookies());

        expect(fn () => restoreDownloadWithYtdlp($job, $this->runDir.'/restore'))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())
                ->toStartWith('The Example site\'s cookies have expired. Paste fresh cookies from a logged-in browser into the Example site in Settings → Sites.')
                ->toContain('yt-dlp error: ERROR: [youtube] abc: Sign in to confirm you\'re not a bot')
                ->not->toContain('WARNING'));
    });

    it('fails the restore download when the extra arguments are rejected', function () {
        fakeYtDlpArgumentHelper([
            'changed' => ['outtmpl'],
            'used' => [['token' => '-o', 'option' => '-o', 'dest' => 'outtmpl']],
        ]);

        expect(fn () => restoreJobCommand())->toThrow(InvalidYtDlpArgumentsException::class, '-o is not allowed');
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

        (new ProcessRestoreDownloadJob($media->id))->handle();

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

        (new ProcessRestoreDownloadJob($media->id))->handle();

        expect($calls->getArrayCopy())->toBe(['https://imgur.com/Ab3dE7g', 'within the deadline'])
            ->and(app(Deadline::class)->passed())->toBeFalse()
            ->and(Storage::disk('public')->exists($media->refresh()->path))->toBeTrue();
    });
});
