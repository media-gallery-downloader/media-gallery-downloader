<?php

namespace App\Services\GalleryDl;

use RuntimeException;

/**
 * The URL is a collection (a subreddit, a user page, a search) rather than a
 * single post. mgd refuses it once and never retries it.
 */
class GalleryRefusedException extends RuntimeException {}
