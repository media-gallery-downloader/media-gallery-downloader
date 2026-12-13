<?php

namespace App\Services\GalleryDl;

/**
 * gallery-dl has no extractor for the URL (it exits with status 64).
 */
class GalleryDlUnsupportedUrlException extends GalleryDlException {}
