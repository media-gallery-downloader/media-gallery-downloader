<?php

namespace App\Support;

use RuntimeException;

/**
 * A download job's deadline has passed: no further gallery-dl or yt-dlp run
 * starts.
 */
class DeadlinePassedException extends RuntimeException {}
