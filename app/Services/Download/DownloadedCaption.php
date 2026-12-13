<?php

namespace App\Services\Download;

use App\Models\CaptionSource;

/**
 * A caption file yt-dlp wrote beside a downloaded video, before mgd stores
 * it (see CaptionFiles).
 */
final class DownloadedCaption
{
    public function __construct(
        public readonly string $file,
        public readonly string $language,
        public readonly ?string $label,
        public readonly CaptionSource $source,
    ) {}
}
