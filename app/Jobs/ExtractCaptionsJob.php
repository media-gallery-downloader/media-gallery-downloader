<?php

namespace App\Jobs;

use App\Models\Media;
use App\Services\Download\CaptionFiles;
use App\Services\EmbeddedCaptions;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Keeps the captions embedded in one video as caption files beside it (see
 * EmbeddedCaptions), for videos downloaded before mgd kept caption files.
 * A video that has caption files already is left alone, so the extraction
 * can run again; unique per video, so it isn't queued twice.
 */
class ExtractCaptionsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 900;

    public $tries = 1;

    /**
     * Seconds the job stays unique: a worker killed in the middle of one
     * doesn't keep its video from being queued again for longer than this.
     */
    public $uniqueFor = 86400;

    public function __construct(public int $mediaId) {}

    public function uniqueId(): string
    {
        return (string) $this->mediaId;
    }

    public function handle(): void
    {
        $media = Media::find($this->mediaId);

        if (! $media || ! $media->isVideo() || ! $media->path || $media->captions()->exists()) {
            return;
        }

        $file = Storage::disk('public')->path($media->path);
        if (! is_file($file)) {
            return;
        }

        $directory = storage_path('app/temp/captions_'.Str::uuid()->toString());
        File::ensureDirectoryExists($directory);

        try {
            CaptionFiles::store($media, EmbeddedCaptions::extract($file, $directory));
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
