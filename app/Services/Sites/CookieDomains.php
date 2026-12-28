<?php

namespace App\Services\Sites;

use App\Models\Site;

/**
 * Which sites a cookies.txt is for, and the domains a site for them covers.
 */
final class CookieDomains
{
    /**
     * Short-link domains that need the same cookies as their site, so links
     * like youtu.be work too.
     */
    private const SHORT_LINK_DOMAINS = [
        'youtube.com' => ['youtu.be', 'youtube-nocookie.com'],
        'reddit.com' => ['redd.it'],
    ];

    /**
     * The domains of a new site for these cookies, the main one first. Empty
     * when there are no cookies, or cookies for several sites (an export of
     * the whole browser): which one is meant is not ours to guess.
     *
     * @return list<string>
     */
    public static function ofSingleSite(string $content): array
    {
        $roots = array_keys(self::groupByRoot(NetscapeCookies::parse($content)));
        $domain = count($roots) === 1 ? Site::normalizeDomain($roots[0]) : null;

        return $domain === null ? [] : [$domain, ...self::shortLinksFor($domain)];
    }

    /**
     * The main domain of a site with short-link domains, when $host is that
     * domain, a short-link domain or a subdomain of either; else $host.
     */
    public static function rootOf(string $host): string
    {
        foreach (self::SHORT_LINK_DOMAINS as $root => $shortLinks) {
            foreach ([$root, ...$shortLinks] as $domain) {
                if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                    return $root;
                }
            }
        }

        return $host;
    }

    /**
     * $root's short-link domains.
     *
     * @return list<string>
     */
    public static function shortLinksOf(string $root): array
    {
        return self::SHORT_LINK_DOMAINS[$root] ?? [];
    }

    /**
     * $root's short-link domains, except those with cookies of their own
     * ($roots; they get their own site) or already on a site.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    public static function shortLinksFor(string $root, array $roots = []): array
    {
        $resolver = app(SiteResolver::class);

        return array_values(array_filter(
            self::shortLinksOf($root),
            fn (string $domain): bool => ! in_array($domain, $roots, true) && $resolver->domainOwner($domain) === null,
        ));
    }

    /**
     * The cookie lines of each root domain, in file order. A domain that is a
     * subdomain of another domain in the file is folded into that one.
     *
     * @param  list<array{domain: string, line: string}>  $cookies
     * @return array<string, list<string>>
     */
    public static function groupByRoot(array $cookies): array
    {
        $domains = array_values(array_unique(array_column($cookies, 'domain')));
        // Parents before their subdomains, so each subdomain finds its root.
        usort($domains, fn (string $a, string $b): int => substr_count($a, '.') <=> substr_count($b, '.') ?: strcmp($a, $b));

        $rootOf = [];
        foreach ($domains as $domain) {
            $rootOf[$domain] = $domain;
            foreach (array_unique($rootOf) as $root) {
                if (str_ends_with($domain, '.'.$root)) {
                    $rootOf[$domain] = $root;
                    break;
                }
            }
        }

        $groups = [];
        foreach ($cookies as $cookie) {
            $groups[$rootOf[$cookie['domain']]][] = $cookie['line'];
        }

        return $groups;
    }
}
