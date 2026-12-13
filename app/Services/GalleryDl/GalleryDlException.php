<?php

namespace App\Services\GalleryDl;

use RuntimeException;

/**
 * gallery-dl failed: it errored while reading the post, or its output could
 * not be read.
 */
class GalleryDlException extends RuntimeException {}
