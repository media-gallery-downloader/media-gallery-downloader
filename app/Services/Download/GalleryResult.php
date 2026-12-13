<?php

namespace App\Services\Download;

use App\Models\Album;
use App\Models\Media;

/**
 * The outcome of a gallery download: the album (or the single image), how
 * many of the post's items it now holds, and why any are missing.
 */
final class GalleryResult
{
    /** Fewer items saved than the post holds, or a linked post not read. */
    public readonly bool $partial;

    /**
     * @param  list<string>  $errors  why items are missing
     * @param  list<string>  $failedLinks  linked posts that could not be read, and why
     */
    public function __construct(
        public readonly ?Album $album,
        public readonly ?Media $media,
        public readonly int $saved,
        public readonly int $expected,
        public readonly array $errors = [],
        public readonly bool $alreadyComplete = false,
        public readonly array $failedLinks = [],
    ) {
        $this->partial = $saved < $expected || $failedLinks !== [];
    }
}
