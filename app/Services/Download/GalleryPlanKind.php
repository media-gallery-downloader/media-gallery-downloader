<?php

namespace App\Services\Download;

/**
 * How a URL is downloaded: today's yt-dlp path, as one image, or as an album.
 */
enum GalleryPlanKind
{
    case YtDlp;
    case SingleImage;
    case Album;
}
