<?php

namespace App\Services\Download;

use App\Helpers\MimeTypeHelper;
use App\Models\Media;
use Illuminate\Support\Str;

/**
 * Base class for download handlers providing common functionality
 */
abstract class BaseDownloadHandler implements DownloadHandlerInterface
{
    /**
     * Create a unique temporary directory
     */
    protected function createTempDirectory(string $prefix): string
    {
        $tempDir = storage_path("app/temp/{$prefix}_".Str::uuid()->toString());
        if (! file_exists($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        return $tempDir;
    }

    /**
     * Clean up a temporary directory
     */
    protected function cleanupTempDirectory(string $tempDir): void
    {
        if (file_exists($tempDir)) {
            array_map('unlink', glob($tempDir.'/*'));
            @rmdir($tempDir);
        }
    }

    /**
     * Store a downloaded video and create a media record. yt-dlp and the
     * direct-download fallback only ever save videos; images come in through
     * the gallery path.
     */
    protected function storeAndCreateMedia(
        string $filePath,
        string $displayName,
        string $sourceUrl,
        ?string $mimeType = null
    ): Media {
        $mimeType = $mimeType ?: MediaStorer::mimeTypeOf($filePath);

        if (! str_starts_with($mimeType, 'video/')) {
            throw new \Exception("Downloaded file is not a video file (MIME: $mimeType)");
        }

        return app(MediaStorer::class)->store($filePath, $displayName, $sourceUrl, $mimeType);
    }

    /**
     * Find a video file in a list of files
     */
    protected function findVideoFile(array $files): ?string
    {
        foreach ($files as $file) {
            $ext = pathinfo($file, PATHINFO_EXTENSION);
            $mime = MimeTypeHelper::getMimeTypeFromExtension($ext);
            if (str_starts_with($mime, 'video/')) {
                return $file;
            }
        }

        return null;
    }
}
