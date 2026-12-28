<?php

namespace App\Services\Line;

use App\Models\Site;
use App\Services\Sites\CookieDomains;
use App\Services\Sites\SiteResolver;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds the lane a URL waits in: that of its site, or else one for its domain.
 * The sites are read once per instance, so make a new one for each run.
 */
class LaneResolver
{
    /** @var Collection<int, Site>|null */
    private ?Collection $sites = null;

    /** @var array<string, Lane> each host's lane: thousands of links share a few hosts */
    private array $lanes = [];

    public function forUrl(string $url): Lane
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $this->lanes[$host] ??= $this->find($url, $host);
    }

    private function find(string $url, string $host): Lane
    {
        $this->sites ??= Site::query()->orderBy('id')->get();

        $resolver = app(SiteResolver::class);
        // A host that is no valid domain (say, with an underscore) stays as
        // it is, so that it doesn't share a lane with other such hosts.
        $normalized = Site::normalizeDomain($host);
        $domain = $normalized === null ? $host : CookieDomains::rootOf($normalized);

        // A short link waits with its site, even when the site doesn't list
        // the short-link domain.
        $site = $resolver->match($url, $this->sites)
            ?? ($normalized !== null && $domain !== $normalized ? $resolver->match("https://{$domain}", $this->sites) : null);
        if ($site !== null) {
            return new Lane("site:{$site->id}", $site->name, SiteLimits::for($site));
        }

        return new Lane("host:{$domain}", $domain, SiteLimits::for(null));
    }
}
