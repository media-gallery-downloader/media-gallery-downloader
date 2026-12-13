<?php

namespace App\Services\Download;

use App\Models\Media;
use App\Support\MediaFilename;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Keeping a download's captions: each a WebVTT file on the public disk
 * beside its video, with a Caption record.
 */
final class CaptionFiles
{
    /**
     * Copy each of $captions beside $media's file, named after it (see
     * MediaFilename::captionName), and record it. The caller removes the
     * downloaded files with the rest of the download.
     *
     * A caption that can't be kept is logged and left out: by now the video
     * is stored, and failing its download over a caption would download it
     * again.
     *
     * @param  list<DownloadedCaption>  $captions
     */
    public static function store(Media $media, array $captions): void
    {
        $directory = dirname($media->path);
        $disk = Storage::disk('public');

        foreach ($captions as $caption) {
            $path = $directory.'/'.MediaFilename::captionName(basename($media->path), $caption->language);
            $copied = false;

            try {
                $disk->putFileAs($directory, new File($caption->file), basename($path));
                $copied = true;

                $media->captions()->create([
                    'language' => $caption->language,
                    'label' => $caption->label,
                    'source' => $caption->source,
                    'path' => $path,
                ]);
            } catch (\Throwable $e) {
                if ($copied) {
                    $disk->delete($path);
                }

                Log::warning('A caption could not be kept; the video was kept without it', [
                    'mediaId' => $media->id,
                    'language' => $caption->language,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
