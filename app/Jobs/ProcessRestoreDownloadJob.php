<?php

namespace App\Jobs;

use App\Helpers\MimeTypeHelper;
use App\Models\Media;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GallerySiteSettings;
use App\Services\Download\YtDlpArguments;
use App\Services\Download\YtDlpOutput;
use App\Services\FaststartService;
use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlItem;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\Sites\SiteCookieCopy;
use App\Services\ThumbnailService;
use App\Support\CommandSecrets;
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
use Symfony\Component\Process\Process;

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

        $galleryDirectory = null;

        try {
            // Images come back through gallery-dl, which saved them; videos
            // through yt-dlp, as always.
            if (str_starts_with((string) $media->mime_type, 'image/')) {
                $galleryDirectory = storage_path('app/temp/gallerydl_restore_'.uniqid());
                $downloadedPath = $this->downloadWithGalleryDl($media->source, $galleryDirectory);
            } else {
                $downloadedPath = $this->downloadWithYtdlp($media->source);
            }

            if (! $downloadedPath) {
                throw new \Exception('Download returned no file path');
            }

            // Build a readable, unique "<title>-<unix-seconds>.<ext>" filename.
            // Use the record's original download time so a restored file matches
            // what the rename migration would have produced.
            $extension = pathinfo($downloadedPath, PATHINFO_EXTENSION);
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
            if ($galleryDirectory !== null) {
                FileFacade::deleteDirectory($galleryDirectory);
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

    /**
     * Download using yt-dlp
     */
    private function downloadWithYtdlp(string $url): string
    {
        $tempDir = storage_path('app/temp/restore_'.uniqid());
        if (! file_exists($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        try {
            $outputTemplate = $tempDir.'/%(title)s.%(ext)s';

            // yt-dlp works on a private copy of the site's cookies (see
            // SiteCookieCopy), written back (and removed) right after the run.
            $cookies = app(YtDlpArguments::class)->copyCookies($url, $tempDir);

            try {
                // Run in the temp directory so nothing lands in the app's working directory.
                $command = $this->buildCommand($url, $outputTemplate, $cookies);
                $process = new Process($command, $tempDir);
                $process->setTimeout(app(Deadline::class)->cap((float) config('mgd.timeouts.download', 600)));
                CommandSecrets::run($process, $command);
            } finally {
                $cookies?->writeBack();
            }

            if (! $process->isSuccessful()) {
                throw new \Exception('yt-dlp error: '.CommandSecrets::redact(YtDlpOutput::withoutCookieLines($process->getErrorOutput()), $command));
            }

            $files = glob($tempDir.'/*');
            if (empty($files)) {
                throw new \Exception('No files were downloaded');
            }

            // Find video file
            $downloadedFile = null;
            foreach ($files as $file) {
                $ext = pathinfo($file, PATHINFO_EXTENSION);
                $mime = MimeTypeHelper::getMimeTypeFromExtension($ext);
                if (str_starts_with($mime, 'video/')) {
                    $downloadedFile = $file;
                    break;
                }
            }

            if (! $downloadedFile) {
                throw new \Exception('No video file found in download');
            }

            return $downloadedFile;
        } catch (\Exception $e) {
            // Clean up temp directory
            if (file_exists($tempDir)) {
                array_map('unlink', glob($tempDir.'/*'));
                @rmdir($tempDir);
            }
            throw $e;
        }
    }

    /**
     * Build the yt-dlp command for a restore download, with the same cookies
     * and validated extra arguments as a regular download.
     *
     * @return list<string>
     */
    private function buildCommand(string $url, string $outputTemplate, ?SiteCookieCopy $cookies = null): array
    {
        $arguments = app(YtDlpArguments::class);

        $command = [
            'yt-dlp',
            '--no-playlist',
            '--no-warnings',
            '--merge-output-format',
            config('mgd.video_quality.format', 'mp4'),
            '-f',
            config(
                'mgd.video_quality.format_selector',
                'bestvideo[height<=1080]+bestaudio/best[height<=1080]/bestvideo[height<=720]+bestaudio/best[height<=720]/best'
            ),
            '-o',
            $outputTemplate,
            ...($cookies !== null ? ['--cookies', $cookies->path] : []),
        ];

        if (config('mgd.video_quality.embed_subs', true)) {
            $command[] = '--embed-subs';
        }

        if (config('mgd.video_quality.auto_subs', true)) {
            $command[] = '--write-auto-subs';
            $command[] = '--sub-langs';
            $command[] = config('mgd.video_quality.sub_lang', 'en');
        }

        // Extra arguments go last, right before "--" (which stops the URL -
        // here the restored record's source - from ever being read as an
        // option) and the URL.
        return [...$command, ...$arguments->extraArguments($url), '--', $url];
    }
}
