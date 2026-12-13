<?php

namespace App\Services\Download;

use App\Models\Media;
use App\Support\MediaFilename;
use Illuminate\Http\File;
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
     * @param  list<DownloadedCaption>  $captions
     */
    public static function store(Media $media, array $captions): void
    {
        $directory = dirname($media->path);

        foreach ($captions as $caption) {
            $name = MediaFilename::captionName(basename($media->path), $caption->language);
            Storage::disk('public')->putFileAs($directory, new File($caption->file), $name);

            $media->captions()->create([
                'language' => $caption->language,
                'label' => $caption->label,
                'source' => $caption->source,
                'path' => $directory.'/'.$name,
            ]);
        }
    }
}
