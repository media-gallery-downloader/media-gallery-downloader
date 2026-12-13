<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\Media;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\Sites\SiteCookieCopy;
use App\Settings\MaintenanceSettings;
use App\Support\Deadline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function restoreJobCommand(string $url = 'https://example.com/watch?v=1', ?SiteCookieCopy $cookies = null): array
{
    $job = new ProcessRestoreDownloadJob(1);

    return (new ReflectionMethod($job, 'buildCommand'))->invoke($job, $url, '/tmp/restore/%(title)s.%(ext)s', $cookies);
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
