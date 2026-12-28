<?php

namespace App\Services\Download;

use App\Helpers\MimeTypeHelper;
use App\Jobs\GenerateThumbnailJob;
use App\Models\Album;
use App\Models\Media;
use App\Services\FaststartService;
use App\Support\Cancellation;
use App\Support\DownloadCancelledException;
use App\Support\ImageType;
use App\Support\MediaFilename;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;

/**
 * Moves a downloaded image or video into the media library and creates its
 * media row, optionally as an item of an album.
 */
class MediaStorer
{
    /**
     * @throws DownloadCancelledException when the download was cancelled
     *                                    before its file is copied. The answer can be
     *                                    2 seconds old (see Cancellation): after a
     *                                    cancel in that time, as after the copy, the
     *                                    file stays
     */
    public function store(
        string $filePath,
        string $displayName,
        string $sourceUrl,
        ?string $mimeType = null,
        ?Album $album = null,
        ?int $position = null
    ): Media {
        $mimeType = $mimeType ?: self::mimeTypeOf($filePath);

        if (! str_starts_with($mimeType, 'video/') && ! str_starts_with($mimeType, 'image/')) {
            throw new \Exception("Downloaded file is not an image or video file (MIME: $mimeType)");
        }

        if (str_starts_with($mimeType, 'image/')) {
            // An image is kept only in a format a browser shows, read from
            // its contents: never SVG, never something else with a photo's
            // name.
            $mimeType = ImageType::of($filePath)
                ?? throw new \Exception('Downloaded file is not a supported image (contents: '.(mime_content_type($filePath) ?: 'unknown').')');
        }

        if (str_starts_with($mimeType, 'video/')) {
            // Web-optimise mp4/mov (moov atom to the front) so it starts and
            // seeks instantly over HTTP. No-op for other containers.
            app(FaststartService::class)->optimize($filePath);
        }

        $fileSize = filesize($filePath);

        // Build a readable, unique "<title>-<unix-seconds>.<ext>" filename.
        $fileName = MediaFilename::generate($displayName, time(), MediaFilename::extensionFor($filePath, $mimeType));
        $path = 'media/'.$fileName;

        app(Cancellation::class)->check();
        Storage::disk('public')->putFileAs('media', new File($filePath), $fileName);

        $media = Media::create([
            'name' => $displayName,
            'mime_type' => $mimeType,
            'size' => $fileSize,
            'file_name' => $fileName,
            'path' => $path,
            'url' => MediaFilename::urlFor($path),
            'source' => $sourceUrl,
            'album_id' => $album?->id,
            'position' => $position,
        ]);

        // Thumbnails are made off the critical path so a slow ffmpeg or
        // ImageMagick run doesn't hold up the download.
        if ($media->needsThumbnail()) {
            GenerateThumbnailJob::dispatch($media)->onQueue('thumbnails');
        }

        return $media;
    }

    /**
     * The file's MIME type from its extension, else from its contents.
     */
    public static function mimeTypeOf(string $filePath): string
    {
        $mimeType = MimeTypeHelper::getMimeTypeFromExtension(pathinfo($filePath, PATHINFO_EXTENSION));

        if (empty($mimeType)) {
            $mimeType = (string) mime_content_type($filePath);
        }

        return $mimeType;
    }
}
