<?php

namespace App\Services\Line;

use App\Models\Site;
use App\Settings\MaintenanceSettings;

/**
 * How hard one site may be hit: how many downloads run at once, and the
 * random wait (in seconds) after each one.
 */
final readonly class SiteLimits
{
    /** Also the most that can run at once in all: config/horizon.php has a worker for each. */
    public const MAX_SIMULTANEOUS = 10;

    public const MAX_WAIT_SECONDS = 3600;

    public function __construct(
        public int $simultaneous,
        public int $waitMin,
        public int $waitMax,
    ) {}

    /**
     * The site's own limits, with the default from the settings for each one
     * left empty (and for all of them when there is no site).
     */
    public static function for(?Site $site): self
    {
        $settings = app(MaintenanceSettings::class);

        return new self(
            $site->simultaneous_downloads ?? $settings->download_simultaneous,
            $site->wait_min ?? $settings->download_wait_min,
            $site->wait_max ?? $settings->download_wait_max,
        );
    }

    public function randomWait(): int
    {
        return random_int($this->waitMin, $this->longestWait());
    }

    /**
     * The upper end that applies. A site may set only one end, which can then
     * lie past the other's default.
     */
    public function longestWait(): int
    {
        return max($this->waitMin, $this->waitMax);
    }
}
