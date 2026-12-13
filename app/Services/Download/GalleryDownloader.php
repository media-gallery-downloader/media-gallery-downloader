<?php

namespace App\Services\Download;

use App\Models\Album;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlItem;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Support\ColumnText;
use App\Support\Deadline;
use App\Support\DeadlinePassedException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Saves a planned gallery post: one image as an image item, or several items
 * as an album. Images and direct video files come from one gallery-dl run per
 * page they were listed from (the post, and each post it links to), with that
 * page's site settings; videos gallery-dl hands to yt-dlp ("ytdl:" items) are
 * fetched by yt-dlp with their page's site settings too.
 *
 * An album is found again by its site key, so a retry, or the same post
 * reached by another URL, only fetches the items it is missing.
 */
class GalleryDownloader
{
    public function __construct(
        private readonly GalleryDl $galleryDl,
        private readonly GallerySiteSettings $siteSettings,
        private readonly MediaStorer $storer,
    ) {}

    /**
     * @param  (callable(int, int): void)|null  $onItem  called with (items saved, items in the post)
     *
     * @throws GalleryDlException when a single image could not be saved
     */
    public function download(string $url, GalleryPlan $plan, DownloadOptions $options, ?callable $onItem = null): GalleryResult
    {
        $post = $plan->post ?? throw new LogicException('A gallery plan needs the listed post');
        $directory = storage_path('app/temp/gallerydl_'.Str::uuid()->toString());
        File::ensureDirectoryExists($directory);

        try {
            return match ($plan->kind) {
                GalleryPlanKind::SingleImage => $this->singleImage($url, $post, $options, $directory),
                GalleryPlanKind::Album => $this->album($url, $post, $options, $directory, $onItem),
                GalleryPlanKind::YtDlp => throw new LogicException('yt-dlp plans are not gallery downloads'),
            };
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function singleImage(string $url, GalleryDlPost $post, DownloadOptions $options, string $directory): GalleryResult
    {
        $item = $post->items[0];
        $errorOutput = $this->fetchWithGalleryDl($url, [$item], $options, $directory);
        $file = $this->galleryDl->fileFor($item, $directory);

        if ($file === null) {
            throw new GalleryDlException('gallery-dl did not save the image'.($errorOutput !== '' ? ': '.$errorOutput : ''));
        }

        $media = $this->storer->store($file, $post->title, $url);

        return new GalleryResult(album: null, media: $media, saved: 1, expected: 1);
    }

    /**
     * @param  (callable(int, int): void)|null  $onItem
     */
    private function album(string $url, GalleryDlPost $post, DownloadOptions $options, string $directory, ?callable $onItem): GalleryResult
    {
        $album = $this->findOrCreateAlbum($url, $post);
        // A saved item is known by its URL key (see GalleryDlItem::key()), so
        // a file URL signed anew since it was saved is not fetched again.
        $present = $album->items()->pluck('source')->all();
        $byPath = array_all($post->items, fn (GalleryDlItem $item) => $item->matchByPath);
        $presentKeys = array_map(fn (string $source) => GalleryDlItem::key($source, $byPath), $present);
        $missing = array_values(array_filter(
            $post->items,
            fn (GalleryDlItem $item) => ! in_array(GalleryDlItem::key($item->fileUrl(), $byPath), $presentKeys, true),
        ));

        if ($missing === []) {
            // Not complete while a linked post is still unread: a retry tries it again.
            return new GalleryResult(
                album: $album,
                media: null,
                saved: count($present),
                expected: $album->expected_count,
                alreadyComplete: $post->failedLinks === [],
                failedLinks: $post->failedLinks,
            );
        }

        $total = count($post->items);
        $done = $total - count($missing);
        $report = function () use (&$done, $total, $onItem): void {
            if ($onItem !== null) {
                $onItem($done, $total);
            }
        };
        $report();

        // One gallery-dl run for every direct file; progress moves as each is saved.
        $direct = array_values(array_filter($missing, fn (GalleryDlItem $item) => ! $item->needsYtDlp()));
        $errorOutput = $this->fetchWithGalleryDl($url, $direct, $options, $directory, function () use (&$done, $report) {
            $done++;
            $report();
        });
        $done = $total - count($missing) + count(array_filter($direct, fn (GalleryDlItem $item) => $this->galleryDl->fileFor($item, $directory) !== null));
        $report();

        $errors = [];
        $outOfTime = false;

        foreach ($missing as $item) {
            // A yt-dlp item can take long; once the download's time is up,
            // the rest are left for a retry.
            if ($item->needsYtDlp() && app(Deadline::class)->passed()) {
                $outOfTime = true;

                continue;
            }

            try {
                $fetched = $item->needsYtDlp()
                    ? $this->fetchWithYtDlp($item, $url, $options, $directory, function () use (&$done, $report) {
                        $done++;
                        $report();
                    })
                    : null;
                $file = $fetched['file'] ?? $this->galleryDl->fileFor($item, $directory);

                if ($file === null) {
                    throw new GalleryDlException("gallery-dl did not save item {$item->index}".($errorOutput !== '' ? ': '.$errorOutput : ''));
                }

                // The title is cut first, so a long one keeps the item's number.
                $suffix = " ({$item->index})";
                $name = ColumnText::fit($album->title, ColumnText::STRING - mb_strlen($suffix)).$suffix;
                $media = $this->storer->store($file, $name, $item->fileUrl(), null, $album, $item->index);
                CaptionFiles::store($media, $fetched['captions'] ?? []);
            } catch (DeadlinePassedException) {
                $outOfTime = true;
            } catch (Throwable $e) {
                Log::warning('Album item was not saved', ['url' => $url, 'item' => $item->fileUrl(), 'error' => $e->getMessage()]);
                $errors[] = "Item {$item->index}: ".$e->getMessage();
            }
        }

        if ($outOfTime) {
            array_unshift($errors, 'The download ran out of time; a retry fetches what is missing.');
        }

        $saved = $album->items()->count();

        // An album this run created that ended up with nothing in it would be
        // a tile with nothing to show; the failed download is retried and
        // creates it again.
        if ($saved === 0 && $album->wasRecentlyCreated) {
            $album->delete();

            return new GalleryResult(album: null, media: null, saved: 0, expected: $album->expected_count, errors: $errors, failedLinks: $post->failedLinks);
        }

        return new GalleryResult(
            album: $album->fresh() ?? $album,
            media: null,
            saved: $saved,
            expected: $album->expected_count,
            errors: $errors,
            failedLinks: $post->failedLinks,
        );
    }

    private function findOrCreateAlbum(string $url, GalleryDlPost $post): Album
    {
        $siteKey = $post->siteKey();
        $album = Album::findForPost($siteKey, $url);

        if ($album === null) {
            return Album::create([
                'title' => $post->title,
                'source' => $url,
                'site_key' => $siteKey,
                'expected_count' => count($post->items),
            ]);
        }

        if (count($post->items) > $album->expected_count) {
            $album->update(['expected_count' => count($post->items)]);
        }

        return $album;
    }

    /**
     * Download $items with gallery-dl: one run per page they were listed
     * from, with that page's site settings. Returns the runs' error output.
     *
     * @param  list<GalleryDlItem>  $items
     * @param  (callable(int): void)|null  $onFile
     */
    private function fetchWithGalleryDl(string $url, array $items, DownloadOptions $options, string $directory, ?callable $onFile = null): string
    {
        $bySource = [];

        foreach ($items as $item) {
            $bySource[self::sourceOf($item, $url)][] = $item;
        }

        $errors = [];

        foreach ($bySource as $source => $sourceItems) {
            $errors[] = $this->siteSettings->apply(
                $source,
                $options,
                $directory,
                fn (GalleryDlRunOptions $runOptions) => $this->galleryDl->download($source, $sourceItems, $directory, $runOptions, $onFile),
            );
        }

        return implode('; ', array_filter($errors));
    }

    /**
     * The page $item was listed from, else the post URL.
     */
    private static function sourceOf(GalleryDlItem $item, string $postUrl): string
    {
        return $item->sourceUrl !== '' ? $item->sourceUrl : $postUrl;
    }

    /**
     * @param  callable(): void  $onDone
     * @return array{file: string, title: string, captions: list<DownloadedCaption>}
     */
    private function fetchWithYtDlp(GalleryDlItem $item, string $postUrl, DownloadOptions $options, string $directory, callable $onDone): array
    {
        $itemDirectory = sprintf('%s/ytdl_%04d', $directory, $item->index);
        File::ensureDirectoryExists($itemDirectory);

        $fetched = app(YtDlpDownloadHandler::class)
            ->withOptions($options)
            ->fetch($item->fileUrl(), $itemDirectory, null, self::sourceOf($item, $postUrl));
        $onDone();

        return $fetched;
    }
}
