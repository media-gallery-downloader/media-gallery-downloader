<?php

namespace App\Services\Maintenance;

use App\Jobs\ExtractCaptionsJob;
use App\Models\FailedDownload;
use App\Models\Media;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\ThumbnailService;
use App\Services\UpdaterService;
use Illuminate\Support\Facades\Cache;

/**
 * Handles media-related maintenance tasks like thumbnail regeneration,
 * failed download retry, and yt-dlp/Deno/gallery-dl updates.
 */
class MediaMaintenanceService extends BaseMaintenanceService
{
    public function __construct(
        protected UpdaterService $updaterService,
        protected ThumbnailService $thumbnailService
    ) {}

    /**
     * Update yt-dlp
     */
    public function updateYtDlp(): bool
    {
        $result = $this->updaterService->checkAndUpdateYtdlp();
        Cache::put('last_ytdlp_update', now());
        $this->sendNotification('yt-dlp Update', $result ? 'yt-dlp is up to date.' : 'yt-dlp update failed.', $result);

        return $result;
    }

    /**
     * Update Deno
     */
    public function updateDeno(): bool
    {
        $result = $this->updaterService->checkAndUpdateDeno();
        Cache::put('last_deno_update', now());
        $this->sendNotification('Deno Update', $result ? 'Deno is up to date.' : 'Deno update failed.', $result);

        return $result;
    }

    /**
     * Update gallery-dl
     */
    public function updateGalleryDl(): bool
    {
        $result = $this->updaterService->checkAndUpdateGalleryDl();
        Cache::put('last_gallerydl_update', now());
        $this->sendNotification('gallery-dl Update', $result ? 'gallery-dl is up to date.' : 'gallery-dl update failed.', $result);

        return $result;
    }

    /**
     * Generate thumbnails for videos and images that are missing them
     */
    public function regenerateThumbnails(): array
    {
        $results = [
            'processed' => 0,
            'success' => 0,
            'failed' => 0,
        ];

        // Only get video/image media items that are missing thumbnails
        $mediaItems = Media::where(function ($query) {
            $query->where('mime_type', 'like', 'video/%')
                ->orWhere('mime_type', 'like', 'image/%');
        })
            ->whereNull('thumbnail_path')
            ->get();

        foreach ($mediaItems as $media) {
            $results['processed']++;

            // Generate thumbnail
            $newThumbnail = $this->thumbnailService->generateThumbnail($media->path, $media->mime_type);

            if ($newThumbnail) {
                $media->update(['thumbnail_path' => $newThumbnail]);
                $results['success']++;
            } else {
                $results['failed']++;
            }
        }

        Cache::put('last_thumbnail_regeneration', now());
        $this->sendNotification(
            'Thumbnail Regeneration',
            "Generated {$results['success']} missing thumbnails".($results['failed'] > 0 ? ", {$results['failed']} failed" : ''),
            $results['failed'] === 0
        );

        return $results;
    }

    /**
     * Queue an ExtractCaptionsJob for each video without caption files, to
     * keep the captions embedded in it as caption files. Returns how many
     * videos were queued.
     */
    public function queueCaptionExtraction(): int
    {
        $queued = 0;

        Media::query()
            ->where('mime_type', 'like', 'video/%')
            ->whereDoesntHave('captions')
            ->select('id')
            ->chunkById(500, function ($videos) use (&$queued) {
                foreach ($videos as $video) {
                    ExtractCaptionsJob::dispatch($video->id)->onQueue('default');
                    $queued++;
                }
            });

        return $queued;
    }

    /**
     * Retry failed downloads. One that is already in line stays as it is.
     */
    public function retryFailedDownloads(): int
    {
        $retriedCount = 0;
        $downloadService = app(DownloadService::class);

        $line = app(DownloadLine::class);

        // Lazy, so each is looked up only after those before it are in line.
        $pendingRetries = FailedDownload::pendingRetry()->get()->lazy()
            ->reject(fn (FailedDownload $failed): bool => $line->has($failed->url))
            ->take(10);

        foreach ($pendingRetries as $failed) {
            $failed->markRetrying();

            try {
                // Only QUEUES the job — the job's outcome resolves or re-fails
                // the row (with backoff). Resolving here on dispatch made every
                // failure spawn a fresh row that retried immediately, forever.
                $downloadService->retryFailed($failed, automatic: true);
                $retriedCount++;
            } catch (\Exception $e) {
                $failed->markFailed($e->getMessage());
            }
        }

        return $retriedCount;
    }

    /**
     * Log a failed download for retry
     */
    public function logFailedDownload(string $url, string $method, string $errorMessage): FailedDownload
    {
        return FailedDownload::create([
            'url' => $url,
            'method' => $method,
            'error_message' => $errorMessage,
            'status' => 'pending',
            'last_attempt_at' => now(),
        ]);
    }
}
