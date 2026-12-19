<?php

namespace App\Services\Sites;

use App\Models\Site;
use Illuminate\Support\Carbon;

/**
 * Whether the login in a site's cookies has expired, to explain a failed
 * download. The tools leave an expired cookie out without a word, and the
 * site then answers as it would to any stranger: Reddit, for one, says
 * "You've been blocked by network security".
 *
 * Some expired cookie proves nothing, as every site also sets short-lived
 * ones. So this goes by the cookies that look like a login, and only once
 * the one that lasts longest has expired.
 *
 * @phpstan-type Cookie array{domain: string, line: string}
 */
final class SiteLogin
{
    /**
     * The login cookie of sites where its name alone would not tell: they
     * give visitors who aren't logged in cookies named like one.
     */
    private const KNOWN = [
        'reddit.com' => 'reddit_session',
        'youtube.com' => 'LOGIN_INFO',
    ];

    /** What the login cookies of most sites have in their names. */
    private const LOOKS_LIKE_LOGIN = '/sess|auth|login|token|remember|user|member|account|sid$/i';

    private const IS_NOT_LOGIN = '/csrf|xsrf|guest|visitor|anon/i';

    /**
     * What to do about it, for a failed download of $url. Null when the login
     * has not expired, or when the cookies don't tell.
     */
    public static function expiredHint(string $url): ?string
    {
        $site = app(SiteResolver::class)->forUrl($url);
        if ($site === null || ! $site->hasCookies()) {
            return null;
        }

        $cookies = self::ownCookies($site, NetscapeCookies::parse((string) file_get_contents($site->cookiesPath())));
        $known = array_filter($cookies, fn (array $cookie): bool => self::knownLogin($cookie) !== null);
        $logins = self::logins($cookies);

        if ($logins === []) {
            return $known === [] ? null : self::message($site, "cookies hold no login: it expired, or the browser they came from wasn't logged in");
        }

        $expiries = array_map(self::expiry(...), $logins);

        // Without an expiry date, a login lasts until the site ends it. Only
        // a known login counts: many sites give every visitor a session.
        if ($known !== [] && in_array(0, $expiries, true)) {
            return null;
        }

        $expires = max($expiries);
        if ($expires === 0 || $expires > now()->getTimestamp()) {
            return null;
        }

        $date = Carbon::createFromTimestamp($expires, config('app.timezone'))->format('F j, Y');

        return self::message($site, ($known === [] ? 'login seems to have expired on ' : 'login expired on ').$date);
    }

    /**
     * $after, the cookies a run left behind, plus the expired logins from
     * $before that it dropped (yt-dlp removes expired cookies from the file).
     * Nothing sends them any more, but without them the next failed download
     * could not be explained.
     *
     * @param  list<Cookie>  $before
     * @param  list<Cookie>  $after
     * @return list<Cookie>
     */
    public static function keepExpired(Site $site, array $before, array $after): array
    {
        $left = array_map(self::key(...), $after);
        $now = now()->getTimestamp();

        foreach (self::logins(self::ownCookies($site, $before)) as $cookie) {
            $expires = self::expiry($cookie);

            if ($expires !== 0 && $expires <= $now && ! in_array(self::key($cookie), $left, true)) {
                $after[] = $cookie;
            }
        }

        return $after;
    }

    /**
     * The cookies that may hold the login; all of them when none is named
     * like one (some sites call theirs "a" and "b").
     *
     * @param  list<Cookie>  $cookies
     * @return list<Cookie>
     */
    private static function logins(array $cookies): array
    {
        $logins = array_values(array_filter($cookies, function (array $cookie): bool {
            $name = self::field($cookie, 5);
            $known = self::knownLogin($cookie);

            return $known !== null
                ? $name === $known
                : preg_match(self::LOOKS_LIKE_LOGIN, $name) && ! preg_match(self::IS_NOT_LOGIN, $name);
        }));

        $unknown = array_values(array_filter($cookies, fn (array $cookie): bool => self::knownLogin($cookie) === null));

        return $logins !== [] ? $logins : $unknown;
    }

    /**
     * $cookies without those for other sites, which a file exported from the
     * whole browser also holds.
     *
     * @param  list<Cookie>  $cookies
     * @return list<Cookie>
     */
    private static function ownCookies(Site $site, array $cookies): array
    {
        return array_values(array_filter($cookies, fn (array $cookie): bool => $site->coversCookieDomain($cookie['domain'])));
    }

    /**
     * The name of the login cookie on this cookie's domain, when known.
     *
     * @param  Cookie  $cookie
     */
    private static function knownLogin(array $cookie): ?string
    {
        foreach (self::KNOWN as $domain => $name) {
            if ($cookie['domain'] === $domain || str_ends_with($cookie['domain'], '.'.$domain)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * When the cookie expires; 0 when it has no expiry date.
     *
     * @param  Cookie  $cookie
     */
    private static function expiry(array $cookie): int
    {
        return (int) self::field($cookie, 4);
    }

    /**
     * What makes it the same cookie: a new one replaces it.
     *
     * @param  Cookie  $cookie
     */
    private static function key(array $cookie): string
    {
        return $cookie['domain']."\t".self::field($cookie, 2)."\t".self::field($cookie, 5);
    }

    /**
     * @param  Cookie  $cookie
     */
    private static function field(array $cookie, int $index): string
    {
        return explode("\t", $cookie['line'])[$index];
    }

    private static function message(Site $site, string $problem): string
    {
        return "The {$site->name} site's {$problem}. Paste fresh cookies from a logged-in browser into the {$site->name} site in Settings → Sites.";
    }
}
