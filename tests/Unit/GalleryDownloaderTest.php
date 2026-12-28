<?php

use App\Models\Album;
use App\Models\CaptionSource;
use App\Models\Media;
use App\Services\Download\DownloadedCaption;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryDownloader;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Support\Deadline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const SHAKIRA_URL = 'https://www.reddit.com/r/OldSchoolCool/comments/1yijy9d/shakira_in_the_1990s/';

// Against a throwaway storage directory: in the dev container storage/ is
// the live app storage, and storage/app/temp holds the downloads that run.
beforeEach(function () {
    $this->storageDir = storage_path('framework/testing/gallery_'.str_replace('.', '', uniqid('', true)));
    app()->useStoragePath($this->storageDir);
    mkdir(storage_path('app/temp'), 0755, true);
    Storage::fake('public');
    Queue::fake();
});

afterEach(function () {
    File::deleteDirectory($this->storageDir);
});

/**
 * A GalleryDl whose download() writes a small real file for each item it is
 * asked for (except $skip indexes) and returns $errorOutput.
 */
function fakeGalleryDlDownloads(array $skip = [], string $errorOutput = ''): ArrayObject
{
    $calls = new ArrayObject;

    app()->instance(GalleryDl::class, new class($calls, $skip, $errorOutput) extends GalleryDl
    {
        public function __construct(private ArrayObject $calls, private array $skip, private string $errorOutput)
        {
            parent::__construct();
        }

        public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
        {
            $this->calls[] = ['url' => $url, 'items' => $items, 'options' => $options];

            foreach ($items as $item) {
                if (in_array($item->index, $this->skip, true)) {
                    continue;
                }

                $path = sprintf('%s/item_%04d.%s', $directory, $item->index, $item->extension);
                if ($item->isImage()) {
                    $image = imagecreatetruecolor(4, 4);
                    imagejpeg($image, $path);
                    imagedestroy($image);
                } else {
                    file_put_contents($path, 'fake video bytes');
                }

                if ($onFile !== null) {
                    $onFile($item->index);
                }
            }

            return $this->errorOutput;
        }
    });

    return $calls;
}

/**
 * A yt-dlp handler whose fetch() records its calls and writes a fake mp4
 * (with English captions when $withCaptions), or throws $error.
 */
function fakeYtDlpFetches(?string $error = null, bool $withCaptions = false): ArrayObject
{
    $calls = new ArrayObject;

    app()->instance(YtDlpDownloadHandler::class, new class($calls, $error, $withCaptions) extends YtDlpDownloadHandler
    {
        public function __construct(private ArrayObject $calls, private ?string $error, private bool $withCaptions)
        {
            parent::__construct();
        }

        public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
        {
            $this->calls[] = ['url' => $url, 'siteUrl' => $siteUrl];

            if ($this->error !== null) {
                throw new RuntimeException($this->error);
            }

            file_put_contents($tempDir.'/video.mp4', 'fake video bytes');
            $captions = [];
            if ($this->withCaptions) {
                file_put_contents($tempDir.'/video.en.vtt', "WEBVTT\n");
                $captions[] = new DownloadedCaption($tempDir.'/video.en.vtt', 'en', 'English', CaptionSource::Uploader);
            }

            return ['file' => $tempDir.'/video.mp4', 'title' => 'DASHPlaylist', 'captions' => $captions];
        }
    });

    return $calls;
}

function albumPlan(string $fixture, string $url = SHAKIRA_URL): GalleryPlan
{
    return new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson(galleryDlFixture($fixture), $url));
}

function downloadGallery(GalleryPlan $plan, string $url = SHAKIRA_URL, ?callable $onItem = null)
{
    return app(GalleryDownloader::class)->download($url, $plan, DownloadOptions::none(), $onItem);
}

describe('GalleryDownloader albums', function () {
    it('saves a reddit gallery as one album in post order', function () {
        fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('reddit-gallery'));
        $album = Album::sole();

        expect($result->album?->id)->toBe($album->id)
            ->and($result->saved)->toBe(5)
            ->and($result->expected)->toBe(5)
            ->and($result->partial)->toBeFalse()
            ->and($album->site_key)->toBe('reddit:1yijy9d')
            ->and($album->title)->toBe('Shakira in the 1990s')
            ->and($album->source)->toBe(SHAKIRA_URL)
            ->and($album->expected_count)->toBe(5)
            ->and($album->items->pluck('position')->all())->toBe([1, 2, 3, 4, 5])
            ->and($album->items[0]->source)->toBe('https://i.redd.it/shakira1.jpg')
            ->and($album->items[0]->name)->toBe('Shakira in the 1990s (1)')
            ->and($album->items[0]->mime_type)->toBe('image/jpeg');
    });

    it('keeps the item number when the post title is longer than a name may be', function () {
        // Reddit titles run to 300 characters; names and titles hold 255.
        fakeGalleryDlDownloads();
        $messages = json_decode(galleryDlFixture('reddit-gallery'), true);
        foreach ($messages as &$message) {
            if ($message[0] === 2) {
                $message[1]['title'] = str_repeat('Très long titre ', 20);
            }
        }
        unset($message);
        $plan = new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson(json_encode($messages), SHAKIRA_URL));

        downloadGallery($plan);
        $album = Album::sole();

        expect(mb_strlen($album->title))->toBeLessThanOrEqual(255)
            ->and($album->title)->toStartWith('Très long titre')
            ->and(mb_strlen($album->items[0]->name))->toBeLessThanOrEqual(255)
            ->and($album->items[0]->name)->toEndWith('… (1)')
            ->and($album->items[4]->name)->toEndWith('… (5)');
    });

    it('downloads ytdl items with yt-dlp using the post URL for site settings', function () {
        $galleryDl = fakeGalleryDlDownloads();
        $ytDlp = fakeYtDlpFetches();

        $result = downloadGallery(albumPlan('mixed'));

        expect($ytDlp)->toHaveCount(1)
            ->and($ytDlp[0])->toBe(['url' => 'https://v.redd.it/abc/DASHPlaylist.mpd', 'siteUrl' => SHAKIRA_URL])
            ->and(array_map(fn ($item) => $item->index, $galleryDl[0]['items']))->toBe([1, 2, 3])
            ->and($result->saved)->toBe(4)
            ->and(Album::sole()->items[3]->mime_type)->toBe('video/mp4')
            ->and(Album::sole()->items[3]->source)->toBe('https://v.redd.it/abc/DASHPlaylist.mpd');
    });

    it('keeps the captions of a video item fetched with yt-dlp', function () {
        fakeGalleryDlDownloads();
        fakeYtDlpFetches(withCaptions: true);

        downloadGallery(albumPlan('mixed'));

        $video = Album::sole()->items[3];
        $caption = $video->captions()->sole();
        expect($caption->language)->toBe('en')
            ->and($caption->label)->toBe('English')
            ->and(Storage::disk('public')->get($caption->path))->toBe("WEBVTT\n")
            ->and(Album::sole()->items[0]->captions()->count())->toBe(0);
    });

    it('downloads each linked post\'s items from that post\'s URL, with its own site settings', function () {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Imgur', ['imgur.com'])->storeCookies(".imgur.com\tTRUE\t/\tTRUE\t9999999999\tsid\tx\n");
        $galleryDl = fakeGalleryDlDownloads();
        $url = 'https://www.reddit.com/r/x/comments/lnk0002/y/';
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-with-links'), $url)
            ->withLinkedPosts([GalleryDlPost::fromJson(galleryDlFixture('imgur-album'), 'https://imgur.com/a/AbC1234')], []);

        $result = downloadGallery(new GalleryPlan(GalleryPlanKind::Album, $post), $url);

        expect($galleryDl)->toHaveCount(2)
            ->and($galleryDl[0]['url'])->toBe($url)
            ->and(array_map(fn ($item) => $item->index, $galleryDl[0]['items']))->toBe([1])
            ->and($galleryDl[0]['options']->cookiesPath)->toBeNull()
            ->and($galleryDl[1]['url'])->toBe('https://imgur.com/a/AbC1234')
            ->and(array_map(fn ($item) => $item->index, $galleryDl[1]['items']))->toBe([2, 3, 4])
            ->and($galleryDl[1]['options']->cookiesPath)->not->toBeNull()
            ->and($result->saved)->toBe(4)
            ->and($result->partial)->toBeFalse()
            ->and(Album::sole()->source)->toBe($url);

        File::deleteDirectory($cookiesDir);
    });

    it('fetches a linked post\'s yt-dlp videos with that post\'s site settings', function () {
        fakeGalleryDlDownloads();
        $ytDlp = fakeYtDlpFetches();
        $url = 'https://www.reddit.com/r/x/comments/lnk0002/y/';
        $linked = 'https://www.reddit.com/r/other/comments/mix0001/z/';
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-with-links'), $url)
            ->withLinkedPosts([GalleryDlPost::fromJson(galleryDlFixture('mixed'), $linked)], []);

        downloadGallery(new GalleryPlan(GalleryPlanKind::Album, $post), $url);

        expect($ytDlp)->toHaveCount(1)
            ->and($ytDlp[0]['siteUrl'])->toBe($linked);
    });

    it('reports a linked post that could not be read and keeps the rest', function () {
        fakeGalleryDlDownloads();
        $failed = 'Linked post https://imgur.com/a/gone could not be read: gallery-dl could not read the post: HttpError: 404';
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-gallery'), SHAKIRA_URL)->withLinkedPosts([], [$failed]);

        $result = downloadGallery(new GalleryPlan(GalleryPlanKind::Album, $post));
        $retry = downloadGallery(new GalleryPlan(GalleryPlanKind::Album, $post));

        expect($result->saved)->toBe(5)
            ->and($result->partial)->toBeTrue()
            ->and($result->failedLinks)->toBe([$failed])
            ->and($retry->partial)->toBeTrue()
            ->and($retry->alreadyComplete)->toBeFalse()
            ->and(Album::sole()->items)->toHaveCount(5);
    });

    it('stops an album that runs out of time and keeps what it saved', function () {
        // The gallery-dl run used up the download's time: the yt-dlp item
        // is left for a retry.
        $galleryDl = fakeGalleryDlDownloads();
        $ytDlp = fakeYtDlpFetches();
        app()->instance(Deadline::class, Deadline::in(3600));
        app()->instance(GalleryDl::class, new class($galleryDl) extends GalleryDl
        {
            public function __construct(private ArrayObject $calls)
            {
                parent::__construct();
            }

            public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
            {
                foreach ($items as $item) {
                    $image = imagecreatetruecolor(4, 4);
                    imagejpeg($image, sprintf('%s/item_%04d.%s', $directory, $item->index, $item->extension));
                    imagedestroy($image);
                }
                app()->instance(Deadline::class, Deadline::in(-1));

                return '';
            }
        });

        $result = downloadGallery(albumPlan('mixed'));

        expect($ytDlp)->toHaveCount(0)
            ->and($result->saved)->toBe(3)
            ->and($result->expected)->toBe(4)
            ->and($result->partial)->toBeTrue()
            ->and($result->errors[0])->toContain('ran out of time')
            ->and(Album::sole()->items)->toHaveCount(3);
    });

    it('keeps what it saved when an item fails', function () {
        fakeGalleryDlDownloads();
        fakeYtDlpFetches('ERROR: Unable to download video');

        $result = downloadGallery(albumPlan('mixed'));

        expect($result->saved)->toBe(3)
            ->and($result->expected)->toBe(4)
            ->and($result->partial)->toBeTrue()
            ->and($result->errors)->toHaveCount(1)
            ->and($result->errors[0])->toContain('Unable to download video')
            ->and(Album::sole()->items)->toHaveCount(3);
    });

    it('leaves no empty album behind when nothing could be saved', function () {
        // The listing worked but every file failed (the CDN answered 429):
        // an album with no items would be a tile with nothing to show.
        fakeGalleryDlDownloads(skip: [1, 2, 3, 4, 5], errorOutput: '[download][error] HTTP 429 Too Many Requests');

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect($result->saved)->toBe(0)
            ->and($result->expected)->toBe(5)
            ->and($result->partial)->toBeTrue()
            ->and($result->album)->toBeNull()
            ->and($result->errors[0])->toContain('HTTP 429')
            ->and(Album::count())->toBe(0);
    });

    it('keeps an album that was already there even when nothing new is saved', function () {
        $album = Album::factory()->create(['site_key' => 'reddit:1yijy9d', 'title' => 'Shakira in the 1990s', 'expected_count' => 5]);
        Media::factory()->create(['album_id' => $album->id, 'position' => 1, 'source' => 'https://i.redd.it/shakira1.jpg']);
        fakeGalleryDlDownloads(skip: [2, 3, 4, 5], errorOutput: '[download][error] HTTP 429 Too Many Requests');

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect($result->saved)->toBe(1)
            ->and($result->album?->id)->toBe($album->id)
            ->and(Album::count())->toBe(1);
    });

    it('still stores the files of a throttled gallery-dl run, and asks yt-dlp for nothing', function () {
        fakeGalleryDlDownloads(skip: [2], errorOutput: '[download][error] HTTP 429 Too Many Requests');
        $ytDlp = fakeYtDlpFetches();

        $result = downloadGallery(albumPlan('mixed'));

        expect($ytDlp)->toHaveCount(0)
            ->and(Album::sole()->items->pluck('position')->all())->toBe([1, 3])
            ->and($result->errors)->toHaveCount(1)
            ->and($result->errors[0])->toStartWith('Item 2: ')->toContain('429');
    });

    it('carries on when gallery-dl got every file despite a 429', function () {
        fakeGalleryDlDownloads(errorOutput: '[downloader.http][warning] 429 Too Many Requests');
        $ytDlp = fakeYtDlpFetches();

        $result = downloadGallery(albumPlan('mixed'));

        expect($ytDlp)->toHaveCount(1)
            ->and($result->partial)->toBeFalse();
    });

    it('starts no further gallery-dl run after a throttled one', function () {
        $galleryDl = fakeGalleryDlDownloads(skip: [1], errorOutput: '[download][error] HTTP 429 Too Many Requests');
        $url = 'https://www.reddit.com/r/x/comments/lnk0002/y/';
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-with-links'), $url)
            ->withLinkedPosts([GalleryDlPost::fromJson(galleryDlFixture('imgur-album'), 'https://imgur.com/a/AbC1234')], []);

        $result = downloadGallery(new GalleryPlan(GalleryPlanKind::Album, $post), $url);

        expect($galleryDl)->toHaveCount(1)
            ->and($result->errors[0])->toStartWith('Item 1: ')->toContain('429');
    });

    it('asks the site for nothing more once a run was ended for it, even when that run got its files', function (GalleryPlan $plan, int $saved) {
        $error = GalleryDl::ASKED_TO_SLOW_DOWN.' gallery-dl reported: Waiting for 8 minutes until 12:00:00 (rate limit)';
        $galleryDl = fakeGalleryDlDownloads(errorOutput: $error);
        $ytDlp = fakeYtDlpFetches();

        $result = downloadGallery($plan, $plan->post->url);

        expect($galleryDl)->toHaveCount(1)
            ->and($ytDlp)->toHaveCount(0)
            ->and(Album::sole()->items)->toHaveCount($saved)
            ->and($result->partial)->toBeTrue()
            ->and($result->errors[0])->toContain($error);
    })->with([
        'a video left for yt-dlp' => fn () => [albumPlan('mixed'), 3],
        'a linked post left' => fn () => [new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson(galleryDlFixture('reddit-with-links'), 'https://www.reddit.com/r/x/comments/lnk0002/y/')
            ->withLinkedPosts([GalleryDlPost::fromJson(galleryDlFixture('imgur-album'), 'https://imgur.com/a/AbC1234')], [])), 1],
    ]);

    it('has nothing left to retry when a run was ended after its last file', function () {
        fakeGalleryDlDownloads(errorOutput: GalleryDl::ASKED_TO_SLOW_DOWN);

        expect(downloadGallery(albumPlan('reddit-gallery'))->partial)->toBeFalse();
    });

    it('puts the throttled item\'s error before the others', function () {
        fakeGalleryDlDownloads(skip: [2]);
        fakeYtDlpFetches('HTTP Error 429: Too Many Requests');

        $result = downloadGallery(albumPlan('mixed'));

        expect($result->errors)->toHaveCount(2)
            ->and($result->errors[0])->toStartWith('Item 4: ')->toContain('429')
            ->and($result->errors[1])->toStartWith('Item 2: ');
    });

    it('reports an item gallery-dl did not save with its error output', function () {
        fakeGalleryDlDownloads(skip: [2], errorOutput: '[download][error] HTTP 404 for https://i.redd.it/shakira2.jpg');

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect($result->saved)->toBe(4)
            ->and($result->partial)->toBeTrue()
            ->and($result->errors[0])->toContain('HTTP 404');
    });

    it('fills only the missing items on a retry', function () {
        $album = Album::factory()->create(['site_key' => 'reddit:1yijy9d', 'title' => 'Shakira in the 1990s', 'expected_count' => 5]);
        foreach ([1, 2, 4, 5] as $n) {
            Media::factory()->create(['album_id' => $album->id, 'position' => $n, 'source' => "https://i.redd.it/shakira{$n}.jpg", 'mime_type' => 'image/jpeg']);
        }
        $galleryDl = fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect(array_map(fn ($item) => $item->index, $galleryDl[0]['items']))->toBe([3])
            ->and($result->saved)->toBe(5)
            ->and($result->partial)->toBeFalse()
            ->and($album->fresh()->items->pluck('position')->all())->toBe([1, 2, 3, 4, 5]);
    });

    it('knows saved items again when their URLs carry a new signature or host', function () {
        $album = Album::factory()->create(['site_key' => 'reddit:1yijy9d', 'title' => 'Shakira in the 1990s', 'expected_count' => 5]);
        $sources = [1 => 'https://i.redd.it/shakira1.jpg?token=old', 2 => 'https://i.redd.it/shakira2.jpg?token=old', 4 => 'https://cdn2.redd.it/shakira4.jpg', 5 => 'http://i.redd.it/shakira5.jpg#top'];
        foreach ($sources as $n => $source) {
            Media::factory()->create(['album_id' => $album->id, 'position' => $n, 'source' => $source, 'mime_type' => 'image/jpeg']);
        }
        $galleryDl = fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect(array_map(fn ($item) => $item->index, $galleryDl[0]['items']))->toBe([3])
            ->and($result->saved)->toBe(5)
            ->and(Media::count())->toBe(5);
    });

    it('fills the same album when the post comes by another URL', function () {
        fakeGalleryDlDownloads(skip: [5]);
        downloadGallery(albumPlan('reddit-gallery'));

        fakeGalleryDlDownloads();
        $old = 'https://old.reddit.com/r/OldSchoolCool/comments/1yijy9d/';
        downloadGallery(albumPlan('reddit-gallery', $old), $old);

        expect(Album::count())->toBe(1)
            ->and(Album::sole()->items)->toHaveCount(5);
    });

    it('finds an album without a site key again by its post URL', function () {
        // A post gallery-dl gives no ID has no site key; its URL finds it.
        $url = 'https://example.com/post/9';
        $json = json_encode([
            [2, ['category' => 'example', 'subcategory' => 'post', 'title' => 'No ID']],
            [3, 'https://example.com/img/1.jpg', ['category' => 'example', 'extension' => 'jpg']],
            [3, 'https://example.com/img/2.jpg', ['category' => 'example', 'extension' => 'jpg']],
        ]);
        $plan = new GalleryPlan(GalleryPlanKind::Album, GalleryDlPost::fromJson($json, $url));
        fakeGalleryDlDownloads(skip: [2]);
        downloadGallery($plan, $url);
        fakeGalleryDlDownloads();

        downloadGallery($plan, $url);

        expect(Album::count())->toBe(1)
            ->and(Album::sole()->items->pluck('position')->all())->toBe([1, 2]);
    });

    it('reports a complete album as already downloaded', function () {
        fakeGalleryDlDownloads();
        downloadGallery(albumPlan('reddit-gallery'));
        $galleryDl = fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect($result->alreadyComplete)->toBeTrue()
            ->and($result->album?->title)->toBe('Shakira in the 1990s')
            ->and($galleryDl)->toHaveCount(0)
            ->and(Media::count())->toBe(5);
    });

    it('saves an album whose post also links somewhere it leaves out', function () {
        // The planner leaves such links out (and logs them).
        fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('images-and-link'));

        expect($result->saved)->toBe(2)
            ->and($result->expected)->toBe(2)
            ->and($result->partial)->toBeFalse()
            ->and($result->errors)->toBe([]);
    });

    it('raises the expected count when the post now lists more', function () {
        Album::factory()->create(['site_key' => 'reddit:1yijy9d', 'expected_count' => 3]);
        fakeGalleryDlDownloads();

        $result = downloadGallery(albumPlan('reddit-gallery'));

        expect($result->expected)->toBe(5)
            ->and(Album::sole()->expected_count)->toBe(5);
    });

    it('reports progress as items arrive', function () {
        fakeGalleryDlDownloads();
        $progress = [];

        downloadGallery(albumPlan('reddit-gallery'), SHAKIRA_URL, function (int $done, int $total) use (&$progress) {
            $progress[] = "{$done} of {$total}";
        });

        expect($progress[0])->toBe('0 of 5')
            ->and(end($progress))->toBe('5 of 5');
    });

    it('cleans up its temp directory', function () {
        fakeGalleryDlDownloads();

        downloadGallery(albumPlan('reddit-gallery'));

        expect(glob(storage_path('app/temp/gallerydl_*')) ?: [])->toBe([]);
    });
});

describe('GalleryDownloader single images', function () {
    it('saves a single image with the post URL as its source', function () {
        fakeGalleryDlDownloads();
        $plan = new GalleryPlan(GalleryPlanKind::SingleImage, GalleryDlPost::fromJson(galleryDlFixture('imgur-single-image'), 'https://imgur.com/Ab3dE7g'));

        $result = app(GalleryDownloader::class)->download('https://imgur.com/Ab3dE7g', $plan, DownloadOptions::none());

        expect($result->media?->source)->toBe('https://imgur.com/Ab3dE7g')
            ->and($result->media?->name)->toBe('Sunset')
            ->and($result->media?->album_id)->toBeNull()
            ->and($result->album)->toBeNull()
            ->and(Album::count())->toBe(0);
    });

    it('fails with gallery-dl\'s error when the image was not saved', function () {
        fakeGalleryDlDownloads(skip: [1], errorOutput: 'HTTP 403 Forbidden');
        $plan = new GalleryPlan(GalleryPlanKind::SingleImage, GalleryDlPost::fromJson(galleryDlFixture('imgur-single-image'), 'https://imgur.com/Ab3dE7g'));

        expect(fn () => app(GalleryDownloader::class)->download('https://imgur.com/Ab3dE7g', $plan, DownloadOptions::none()))
            ->toThrow(GalleryDlException::class, 'HTTP 403 Forbidden');
    });
});
