<?php

namespace App\Services\Sites;

use Illuminate\Support\Carbon;

/**
 * Explains a refused Reddit download when the site's cookies hold no working
 * login. Nothing else does: Reddit says "You've been blocked by network
 * security" whether the login expired or there never was one, and the tools
 * leave an expired cookie out without a word.
 */
final class RedditLogin
{
    private const COOKIE = 'reddit_session';

    /**
     * What to do about it, for a failed download of $url. Null when the login
     * has not expired, or when the URL's site has no Reddit cookies.
     */
    public static function expiredHint(string $url): ?string
    {
        $site = app(SiteResolver::class)->forUrl($url);
        if ($site === null || ! $site->hasCookies()) {
            return null;
        }

        $hasRedditCookies = false;
        $expires = null;

        foreach (NetscapeCookies::parse((string) file_get_contents($site->cookiesPath())) as $cookie) {
            if ($cookie['domain'] !== 'reddit.com' && ! str_ends_with($cookie['domain'], '.reddit.com')) {
                continue;
            }

            $hasRedditCookies = true;
            $fields = explode("\t", $cookie['line']);

            if ($fields[5] === self::COOKIE) {
                // Without an expiry date, it lasts until Reddit ends it.
                $expires = max($expires, (int) $fields[4] ?: PHP_INT_MAX);
            }
        }

        if (! $hasRedditCookies || $expires > time()) {
            return null;
        }

        // yt-dlp drops an expired cookie from the file it writes back, so a
        // login that is missing may have been there before.
        $reason = $expires === null
            ? "The {$site->name} site's cookies hold no login: it expired, or the browser they came from wasn't logged in."
            : "The {$site->name} site's login expired on ".Carbon::createFromTimestamp($expires, config('app.timezone'))->format('F j, Y').'.';

        return "{$reason} Paste fresh cookies from a logged-in browser into the {$site->name} site in Settings → Sites.";
    }
}
