<?php

namespace App\Jobs;

use App\Models\Media;
use App\Services\Download\CaptionFiles;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GallerySiteSettings;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\FaststartService;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlItem;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\ThumbnailService;
use App\Support\Deadline;
use App\Support\MediaFilename;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\File;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File as FileFacade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Job to download files for restored media records that have a source URL
 * but no local file. This is used during backup restore when videos (with
 * yt-dlp) and images (with gallery-dl) need to be re-downloaded from their
 * original sources.
 */
class ProcessRestoreDownloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 7200; // 2 hours for large files

    public $tries = 1; // Single attempt, log failures

    public function __construct(
        public int $mediaId
    ) {}

    public function handle(): void
    {
        // See ProcessDownloadJob::WRAP_UP_SECONDS.
        app()->instance(Deadline::class, Deadline::in($this->timeout - ProcessDownloadJob::WRAP_UP_SECONDS));

        try {
            $this->restore();
        } finally {
            app()->forgetInstance(Deadline::class);
        }
    }

    private function restore(): void
    {
        $media = Media::find($this->mediaId);

        if (! $media) {
            Log::warning('ProcessRestoreDownloadJob: Media record not found', ['mediaId' => $this->mediaId]);

            return;
        }

        // Skip if file already exists
        if ($media->path && Storage::disk('public')->exists($media->path)) {
            Log::info('ProcessRestoreDownloadJob: File already exists', ['mediaId' => $this->mediaId]);

            return;
        }

        // Skip if no source URL
        if (empty($media->source)) {
            Log::warning('ProcessRestoreDownloadJob: No source URL', ['mediaId' => $this->mediaId]);

            return;
        }

        Log::info('ProcessRestoreDownloadJob: Starting download', [
            'mediaId' => $this->mediaId,
            'source' => $media->source,
            'name' => $media->name,
        ]);

        // The download's temp directory, removed with whatever else the
        // download left in it (yt-dlp keeps the caption files it embedded).
        $tempDirectory = null;
        $captions = [];

        try {
            // Images come back through gallery-dl, which saved them; videos
            // through yt-dlp, as always.
            if (str_starts_with((string) $media->mime_type, 'image/')) {
                $tempDirectory = storage_path('app/temp/gallerydl_restore_'.uniqid());
                $downloadedPath = $this->downloadWithGalleryDl($media->source, $tempDirectory);
            } else {
                // The way a regular download is made, with the source's
                // site settings.
                $tempDirectory = storage_path('app/temp/restore_'.uniqid());
                FileFacade::ensureDirectoryExists($tempDirectory);
                $fetched = app(YtDlpDownloadHandler::class)->fetch($media->source, $tempDirectory);
                $downloadedPath = $fetched['file'];
                $captions = $fetched['captions'];
            }

            if (! $downloadedPath) {
                throw new \Exception('Download returned no file path');
            }

            // Build a readable, unique "<title>-<unix-seconds>.<ext>" filename.
            // Use the record's original download time so a restored file matches
            // what the rename migration would have produced.
            $extension = MediaFilename::extensionFor($downloadedPath, (string) $media->mime_type);
            $timestamp = $media->created_at->timestamp;
            $fileName = MediaFilename::generate($media->name, $timestamp, $extension);
            $path = 'media/'.$fileName;

            // Web-optimise mp4/mov (moov atom to the front) for instant HTTP playback.
            app(FaststartService::class)->optimize($downloadedPath);

            // Move file to storage
            Storage::disk('public')->putFileAs('media', new File($downloadedPath), $fileName);

            // Clean up temp file
            @unlink($downloadedPath);

            // Update media record
            $media->update([
                'path' => $path,
                'file_name' => $fileName,
                'url' => MediaFilename::urlFor($path),
                'size' => Storage::disk('public')->size($path),
            ]);
            CaptionFiles::store($media, $captions);

            // Generate thumbnail if needed
            if ($media->needsThumbnail()) {
                $thumbnailService = app(ThumbnailService::class);
                $thumbnailPath = $thumbnailService->generateThumbnail($path, $media->mime_type);

                if ($thumbnailPath) {
                    $media->update(['thumbnail_path' => $thumbnailPath]);
                }
            }

            Log::info('ProcessRestoreDownloadJob: Download completed', [
                'mediaId' => $this->mediaId,
                'path' => $path,
            ]);
        } catch (\Exception $e) {
            Log::error('ProcessRestoreDownloadJob: Download failed', [
                'mediaId' => $this->mediaId,
                'source' => $media->source,
                'error' => $e->getMessage(),
            ]);

            // Don't retry - the restore service will show failed downloads
        } finally {
            if ($tempDirectory !== null) {
                FileFacade::deleteDirectory($tempDirectory);
            }
        }
    }

    /**
     * Download an image with gallery-dl, with its site's settings: list the
     * source, then fetch its first image (a restored album item's source is
     * its own file URL, so that is the one).
     */
    private function downloadWithGalleryDl(string $url, string $directory): string
    {
        FileFacade::ensureDirectoryExists($directory);
        $galleryDl = app(GalleryDl::class);

        return app(GallerySiteSettings::class)->apply(
            $url,
            DownloadOptions::none(),
            $directory,
            function (GalleryDlRunOptions $options) use ($galleryDl, $url, $directory): string {
                $post = $galleryDl->listPost($url, $options, $directory);
                $item = collect($post->items)->first(fn (GalleryDlItem $item) => $item->isImage()) ?? $post->items[0] ?? null;
                if ($item === null) {
                    throw new \Exception('gallery-dl found nothing to download');
                }

                // From the page gallery-dl listed it on: the source may
                // only point there (Imgur's /gallery/ at the image's page).
                $errorOutput = $galleryDl->download($item->sourceUrl !== '' ? $item->sourceUrl : $url, [$item], $directory, $options);

                return $galleryDl->fileFor($item, $directory)
                    ?? throw new \Exception('gallery-dl did not save the image'.($errorOutput !== '' ? ': '.$errorOutput : ''));
            },
        );
    }
}
