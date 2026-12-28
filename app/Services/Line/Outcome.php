<?php

namespace App\Services\Line;

/**
 * How one run of a download ended.
 */
enum Outcome
{
    case Done;

    /** There was nothing to download. */
    case Skipped;

    case Failed;

    /** The site refused it for asking too often. */
    case Throttled;

    case Cancelled;
}
