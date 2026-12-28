<?php

namespace App\Support;

use App\Services\Sites\CookieDomains;

/**
 * What tells one link from another, so that two addresses of the same video
 * or post count as one: YouTube by video, Reddit by post, any other link
 * without what doesn't change where it leads.
 */
final class LinkKey
{
    public static function of(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ! isset($parts['host'])) {
            return trim($url);
        }

        $host = (string) preg_replace('/^www\./', '', strtolower($parts['host']));
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);

        $site = CookieDomains::rootOf($host);
        if ($site === 'youtube.com' && ($video = self::youTubeVideo($host, $path, $query)) !== null) {
            return "youtube:{$video}";
        }
        if ($site === 'reddit.com' && preg_match('#/comments/([a-z0-9]+)#i', $path, $match)) {
            return 'reddit:'.strtolower($match[1]);
        }

        // What campaigns and share buttons add to an address.
        $added = 'utm_\w+|fbclid|gclid|igsh'.(in_array($site, ['youtube.com', 'spotify.com', 'soundcloud.com'], true) ? '|si' : '');
        $query = array_filter($query, fn (int|string $name): bool => ! preg_match("/^({$added})$/", (string) $name), ARRAY_FILTER_USE_KEY);
        ksort($query);

        // Most fragments are a place on the page; these are a page's address.
        $fragment = $parts['fragment'] ?? '';
        $fragment = preg_match('#^[/!]#', $fragment) ? "#{$fragment}" : '';

        return $host.(isset($parts['port']) ? ":{$parts['port']}" : '').rtrim($path, '/').($query === [] ? '' : '?'.http_build_query($query)).$fragment;
    }

    /**
     * Whether $url is a YouTube playlist. A video opened from one is a video.
     */
    public static function isYouTubePlaylist(string $url): bool
    {
        return self::onYouTube($url) && preg_match('#^/playlist/?$#', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * Whether $url is a YouTube channel, or one of its pages.
     */
    public static function isYouTubeChannel(string $url): bool
    {
        return self::onYouTube($url) && preg_match('#^/(@|(channel|c|user)/)#', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    public static function onYouTube(string $url): bool
    {
        return CookieDomains::rootOf(strtolower((string) parse_url($url, PHP_URL_HOST))) === 'youtube.com';
    }

    /**
     * @param  array<int|string, mixed>  $query
     */
    private static function youTubeVideo(string $host, string $path, array $query): ?string
    {
        $id = match (true) {
            str_ends_with($host, 'youtu.be') => explode('/', ltrim($path, '/'))[0],
            preg_match('#^/(?:shorts|live|embed|v)/([^/]+)#', $path, $match) === 1 => $match[1],
            rtrim($path, '/') === '/watch' => $query['v'] ?? null,
            default => null,
        };

        return is_string($id) && preg_match('/^[\w-]{11}$/', $id) ? $id : null;
    }
}
