<?php

namespace App\Jobs;

use App\Models\FailedDownload;
use App\Models\Media;
use App\Services\Download\DirectDownloadHandler;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryDownloader;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\Download\GalleryResult;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\DownloadService;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryRefusedException;
use App\Support\Deadline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessDownloadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 2 hours. Longer than a single download may take
     * (config mgd.timeouts.download), so a slow one ends with its own error
     * and cleans up instead of the worker being killed. The Horizon
     * supervisor timeout and the queue's retry_after have to stay above this:
     * tests/Unit/QueueTimeoutsTest.php checks.
     */
    public $timeout = 7200;

    /**
     * The download's own work ends this long before $timeout (see Deadline):
     * time to store what was fetched, record the outcome and clean up.
     */
    public const WRAP_UP_SECONDS = 300;

    public $tries = 1; // Single attempt, failures are logged for manual retry

    /** Tracks which handler was actually being used when a failure occurred. */
    protected string $attemptedMethod = 'yt-dlp';

    /**
     * One-off yt-dlp arguments (see DownloadOptions). Declared with defaults,
     * not promoted, so jobs queued before they existed still unserialize.
     */
    public string $extraArgs = '';

    public bool $combineArgs = true;

    public function __construct(
        public string $url,
        public string $downloadId,
        string $extraArgs = '',
        bool $combineArgs = true,
    ) {
        $this->extraArgs = $extraArgs;
        $this->combineArgs = $combineArgs;
    }

    protected function downloadOptions(): DownloadOptions
    {
        return new DownloadOptions($this->extraArgs, $this->combineArgs);
    }

    public function handle(): void
    {
        app()->instance(Deadline::class, Deadline::in($this->timeout - self::WRAP_UP_SECONDS));

        try {
            $this->download();
        } finally {
            app()->forgetInstance(Deadline::class);
        }
    }

    private function download(): void
    {
        $downloadService = app(DownloadService::class);

        try {
            Log::info('Starting download job', [
                'url' => $this->url,
                'downloadId' => $this->downloadId,
            ]);

            $downloadService->updateStatus($this->downloadId, 'downloading');

            $result = $this->executeDownload($downloadService);

            if ($result instanceof GalleryResult && $result->alreadyComplete) {
                // Nothing to fetch: say so on the queue item instead of
                // quietly dropping it.
                $downloadService->updateStatus($this->downloadId, 'skipped', [
                    'error' => sprintf('Already downloaded as album "%s"', $result->album?->title),
                ]);
                $this->resolveFailureRecords();

                return;
            }

            Log::info('Download completed successfully', [
                'downloadId' => $this->downloadId,
                'mediaId' => $result instanceof Media ? $result->id : $result->media?->id,
                'albumId' => $result instanceof GalleryResult ? $result->album?->id : null,
            ]);

            $downloadService->removeFromQueue($this->downloadId);
            $this->resolveFailureRecords();
        } catch (GalleryRefusedException $e) {
            // A collection URL will never download: fail it once, for good.
            $this->handleFailure($e, $downloadService, maxRetries: 1);
        } catch (\Exception $e) {
            $this->handleFailure($e, $downloadService);
        }
    }

    /**
     * A successful download resolves any open failed-download rows for this
     * URL — the job outcome, not the dispatcher, decides resolution.
     */
    protected function resolveFailureRecords(): void
    {
        FailedDownload::where('url', $this->url)
            ->whereIn('status', ['pending', 'retrying'])
            ->get()
            ->each(fn (FailedDownload $row) => $row->markResolved());
    }

    /**
     * gallery-dl decides first: a single image or a multi-item post is a
     * gallery download; anything else takes the yt-dlp path below.
     */
    protected function executeDownload(DownloadService $downloadService): Media|GalleryResult
    {
        try {
            $plan = $this->planDownload();
        } catch (GalleryDlException|GalleryRefusedException $e) {
            // gallery-dl read the URL and failed or refused it. (Refused
            // yt-dlp arguments stay a yt-dlp failure: gallery-dl never ran.)
            $this->attemptedMethod = 'gallery-dl';

            throw $e;
        }

        if ($plan->kind !== GalleryPlanKind::YtDlp) {
            $this->attemptedMethod = 'gallery-dl';

            return $this->downloadGallery($plan, $downloadService);
        }

        return $this->downloadVideo($downloadService);
    }

    protected function planDownload(): GalleryPlan
    {
        $workingDirectory = storage_path('app/temp/gallerydl_'.Str::uuid()->toString());
        File::ensureDirectoryExists($workingDirectory);

        try {
            return app(GalleryPlanner::class)->plan($this->url, $this->downloadOptions(), $workingDirectory);
        } finally {
            File::deleteDirectory($workingDirectory);
        }
    }

    /**
     * @throws \RuntimeException when only part of an album was saved: the
     *                           album keeps what it got and a retry fetches the rest
     */
    protected function downloadGallery(GalleryPlan $plan, DownloadService $downloadService): GalleryResult
    {
        $downloadService->updateStatus($this->downloadId, 'downloading', ['method' => 'gallery-dl']);

        $result = app(GalleryDownloader::class)->download(
            $this->url,
            $plan,
            $this->downloadOptions(),
            function (int $done, int $total) use ($downloadService): void {
                $downloadService->updateStatus($this->downloadId, 'downloading', [
                    'method' => 'gallery-dl',
                    'album_progress' => "{$done} of {$total}",
                ]);
            },
        );

        if ($result->partial) {
            throw new \RuntimeException(trim(sprintf(
                'Saved %d of %d items. %s',
                $result->saved,
                $result->expected,
                [...$result->errors, ...$result->failedLinks][0] ?? '',
            )));
        }

        return $result;
    }

    protected function downloadVideo(DownloadService $downloadService): Media
    {
        $progressCallback = function (float $percent) use ($downloadService) {
            $downloadService->updateStatus($this->downloadId, 'downloading', ['progress' => $percent]);
        };

        // Try yt-dlp first
        $ytDlpError = '';
        $ytDlpHandler = app(YtDlpDownloadHandler::class)->withOptions($this->downloadOptions());
        try {
            // Update method to show we're using yt-dlp
            $downloadService->updateStatus($this->downloadId, 'downloading', ['method' => 'yt-dlp']);

            return $ytDlpHandler->download($this->url, $this->downloadId, $progressCallback);
        } catch (InvalidYtDlpArgumentsException $e) {
            // The download's arguments can't be used: fail it rather than
            // fetch the file directly without them (e.g. without a --proxy).
            throw $e;
        } catch (\Exception $e) {
            // If it's a YouTube URL, we trust yt-dlp's failure and do not fallback.
            if ($this->isYouTubeUrl($this->url)) {
                throw $e;
            }

            $ytDlpError = $e->getMessage();
            // Log at warning so the real reason (e.g. "site requires login") is
            // captured in production, not hidden at info level.
            Log::warning('yt-dlp failed, trying direct download', [
                'downloadId' => $this->downloadId,
                'url' => $this->url,
                'error' => $ytDlpError,
            ]);
        }

        // Fallback to direct download (only meaningful for direct media-file URLs).
        $this->attemptedMethod = 'direct';
        $downloadService->updateStatus($this->downloadId, 'downloading', ['method' => 'direct']);
        $directHandler = new DirectDownloadHandler;
        $directHandler->setTimeout((int) app(Deadline::class)->cap((float) config('mgd.timeouts.download')));

        try {
            return $directHandler->download($this->url, $this->downloadId, $progressCallback);
        } catch (\Exception $directError) {
            // For a page URL (e.g. Reddit), the direct fallback only fetches HTML
            // and fails with a misleading MIME error. yt-dlp's error is the
            // actionable one, so surface it as the primary cause.
            throw new \Exception(
                $ytDlpError.' (direct-download fallback also failed: '.$directError->getMessage().')'
            );
        }
    }

    /**
     * Check if the URL is a YouTube URL
     */
    protected function isYouTubeUrl(string $url): bool
    {
        return (bool) preg_match('/(youtube\.com|youtu\.be)/i', $url);
    }

    /**
     * Handle download failure
     */
    protected function handleFailure(\Exception $e, DownloadService $downloadService, int $maxRetries = 5): void
    {
        Log::error('Download failed', [
            'downloadId' => $this->downloadId,
            'url' => $this->url,
            'error' => $e->getMessage(),
        ]);

        $downloadService->updateStatus($this->downloadId, 'failed', ['error' => $e->getMessage()]);

        // Log to failed downloads table for manual retry
        $this->recordFailure($e->getMessage(), $maxRetries);
    }

    /**
     * Record (or advance) the failed-download row for this URL.
     *
     * Reuses the existing un-resolved row so retries don't accumulate
     * duplicates, and ALWAYS goes through markFailed() so every failure
     * advances the exponential backoff and the 5-attempt cap. (Previously the
     * row was reset to a fresh 'pending' with no next_retry_at, so the hourly
     * retry task re-queued it immediately, forever.)
     */
    protected function recordFailure(string $message, int $maxRetries = 5): void
    {
        $existing = FailedDownload::where('url', $this->url)
            ->whereIn('status', ['pending', 'retrying'])
            ->latest('id')
            ->first();

        if (! $existing) {
            $existing = FailedDownload::create([
                'url' => $this->url,
                'method' => $this->attemptedMethod,
                'error_message' => $message,
                'status' => 'pending',
                'retry_count' => 0,
                'last_attempt_at' => now(),
                ...$this->downloadOptions()->toArray(),
            ]);
        } else {
            $existing->method = $this->attemptedMethod;
            $existing->fill($this->downloadOptions()->toArray());
        }

        $existing->markFailed($message, $maxRetries);
    }

    /**
     * Handle a job failure (e.g., timeout, exception not caught)
     */
    public function failed(?\Throwable $exception): void
    {
        Log::error('Download job failed permanently', [
            'downloadId' => $this->downloadId,
            'url' => $this->url,
            'error' => $exception?->getMessage(),
        ]);

        $this->cleanupStaleTempDirectories();

        // Update status
        $downloadService = app(DownloadService::class);
        $downloadService->updateStatus($this->downloadId, 'failed', [
            'error' => $exception?->getMessage() ?? 'Unknown error',
        ]);

        // Log to failed downloads table
        $this->recordFailure($exception?->getMessage() ?? 'Job failed unexpectedly');
    }

    /**
     * Clean up any stale temp directories
     */
    protected function cleanupStaleTempDirectories(): void
    {
        $tempPatterns = [
            storage_path('app/temp/ytdlp_*'),
            storage_path('app/temp/direct_*'),
            storage_path('app/temp/gallerydl_*'),
        ];

        // These are every download's directories, not only this job's: leave
        // the ones a job that is still running can be downloading into.
        $cutoff = time() - (int) config('mgd.timeouts.stale_temp');

        foreach ($tempPatterns as $pattern) {
            foreach (glob($pattern, GLOB_ONLYDIR) as $dir) {
                if (filemtime($dir) < $cutoff) {
                    // Gallery runs keep subdirectories and dotfiles in theirs.
                    File::deleteDirectory($dir);
                }
            }
        }
    }
}
