<?php

namespace App\Services\Line;

/**
 * One waiting line: the downloads that share a site's limits.
 */
final readonly class Lane
{
    public function __construct(
        public string $key,
        public string $name,
        public SiteLimits $limits,
    ) {}
}
