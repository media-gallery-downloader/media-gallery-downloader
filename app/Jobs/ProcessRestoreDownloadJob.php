<?php

namespace App\Jobs;

use App\Models\Media;
use App\Services\Download\CaptionFiles;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GallerySiteSettings;
use App\Services\Download\Throttling;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\FaststartService;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlItem;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Services\ThumbnailService;
use App\Support\Cancellation;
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

    /**
     * The download's row in the queue and which run of it this is (see
     * DownloadLine). Declared with defaults, not promoted, so jobs queued
     * before they existed still unserialize.
     */
    public string $downloadId = '';

    public string $runToken = '';

    public function __construct(
        public int $mediaId,
        string $downloadId = '',
        string $runToken = '',
    ) {
        $this->downloadId = $downloadId;
        $this->runToken = $runToken;
    }

    public function handle(): void
    {
        // Queued before the download line: no row, so nothing would start it.
        if ($this->downloadId === '') {
            $this->joinLine();

            return;
        }

        $line = app(DownloadLine::class);
        if (! $line->claim($this->downloadId, $this->runToken)) {
            return;
        }

        // See ProcessDownloadJob::WRAP_UP_SECONDS.
        app()->instance(Deadline::class, Deadline::in($this->timeout - ProcessDownloadJob::WRAP_UP_SECONDS));
        app()->instance(Cancellation::class, Cancellation::for($this->downloadId, $this->runToken));

        try {
            $media = $this->mediaToRestore();
            [$outcome, $error] = $media === null ? [Outcome::Done, null] : $this->restore($media);
        } finally {
            app()->forgetInstance(Cancellation::class);
            app()->forgetInstance(Deadline::class);
        }

        try {
            $applied = $line->finish($this->downloadId, $this->runToken, $outcome);
        } catch (\Throwable $finishError) {
            Log::error('ProcessRestoreDownloadJob: Could not record how a download ended', [
                'mediaId' => $this->mediaId,
                'error' => $finishError->getMessage() ?: $finishError::class,
            ]);

            // The download's own error is what failed() then goes by. Without
            // one the restore worked or was cancelled: the job must not fail.
            if ($error !== null) {
                throw $error;
            }

            return;
        }

        if ($applied === Outcome::Cancelled) {
            Log::info('ProcessRestoreDownloadJob: Download cancelled', ['mediaId' => $this->mediaId]);
        } elseif ($applied === Outcome::Failed && $outcome === Outcome::Throttled) {
            // Throttled a last time, the restore has failed after all.
            $this->logFailed($error, $media?->source);
        }
    }

    /**
     * Handle a job failure (e.g., timeout). Like any restore's, it only goes
     * to the log.
     */
    public function failed(?\Throwable $exception): void
    {
        $applied = app(DownloadLine::class)->finish($this->downloadId, $this->runToken, $this->outcomeOf($exception));

        if ($applied === Outcome::Throttled) {
            $this->logThrottled($exception, $this->source());
        } elseif ($applied === Outcome::Failed) {
            $this->logFailed($exception, $this->source());
        }
    }

    /** For the log, which matters more than this: null when it can't be read. */
    private function source(): ?string
    {
        return rescue(fn () => Media::find($this->mediaId)?->source, report: false);
    }

    private function outcomeOf(?\Throwable $error): Outcome
    {
        return $error !== null && Throttling::detected($error->getMessage()) ? Outcome::Throttled : Outcome::Failed;
    }

    private function logThrottled(?\Throwable $error, ?string $source): void
    {
        Log::warning('ProcessRestoreDownloadJob: The site asked to slow down', [
            'mediaId' => $this->mediaId,
            'url' => $source,
            'error' => $error?->getMessage(),
        ]);
    }

    private function logFailed(?\Throwable $error, ?string $source): void
    {
        Log::error('ProcessRestoreDownloadJob: Download failed', [
            'mediaId' => $this->mediaId,
            'source' => $source,
            'error' => $error?->getMessage(),
        ]);
    }

    private function joinLine(): void
    {
        $media = $this->mediaToRestore();
        if ($media === null) {
            return;
        }

        $line = app(DownloadLine::class);
        $line->add(uniqid('restore_', true), (string) $media->source, DownloadOptions::none(), DownloadLine::PRIORITY_BACKGROUND, $media->id);
        $line->start();
    }

    /**
     * The record whose file has to be fetched; null when there is nothing to do.
     */
    private function mediaToRestore(): ?Media
    {
        $media = Media::find($this->mediaId);

        if (! $media) {
            Log::warning('ProcessRestoreDownloadJob: Media record not found', ['mediaId' => $this->mediaId]);

            return null;
        }

        // Skip if file already exists
        if ($media->path && Storage::disk('public')->exists($media->path)) {
            Log::info('ProcessRestoreDownloadJob: File already exists', ['mediaId' => $this->mediaId]);

            return null;
        }

        // Skip if no source URL
        if (empty($media->source)) {
            Log::warning('ProcessRestoreDownloadJob: No source URL', ['mediaId' => $this->mediaId]);

            return null;
        }

        return $media;
    }

    /**
     * @return array{Outcome, ?\Exception} how it ended, and the error if it failed
     */
    private function restore(Media $media): array
    {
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

            // From here on the file is stored, whether or not it is cancelled.
            app(Cancellation::class)->check();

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

            return [Outcome::Done, null];
        } catch (\Exception $e) {
            // Whatever a cancelled download ends with is no failure.
            if (app(Cancellation::class)->requested()) {
                return [Outcome::Cancelled, null];
            }

            $outcome = $this->outcomeOf($e);

            if ($outcome === Outcome::Throttled) {
                $this->logThrottled($e, $media->source);
            } else {
                // Don't retry - the restore service will show failed downloads
                $this->logFailed($e, $media->source);
            }

            return [$outcome, $e];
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
