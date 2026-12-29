<?php

namespace App\Services\Sites;

use App\Models\Site;
use Illuminate\Support\Carbon;

/**
 * Until when the login in a site's cookies lasts, to show in its settings
 * and to explain a failed download. The tools leave an expired cookie out
 * without a word, and the site then answers as it would to any stranger:
 * Reddit, for one, says "You've been blocked by network security".
 *
 * That date is the latest the login can last. A site can end it sooner, such
 * as after a new password, and the cookies don't show it: only its answers do.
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

    /** A file can hold any number as an expiry date; Carbon can't read them all. */
    private const END_OF_YEAR_9999 = 253402300799;

    /**
     * What to do about it, for a failed download of $url. Null when the login
     * has not expired, or when the cookies don't tell.
     */
    public static function expiredHint(string $url): ?string
    {
        $site = app(SiteResolver::class)->forUrl($url);
        $login = $site !== null ? self::read($site) : null;

        if ($site === null || $login === null) {
            return null;
        }

        if (! $login['found']) {
            return self::message($site, "cookies hold no login: it expired, or the browser they came from wasn't logged in");
        }

        return self::isOver($login['expires'])
            ? self::message($site, ($login['known'] ? 'login expired on ' : 'login seems to have expired on ').self::date($login['expires']))
            : null;
    }

    /**
     * What to do about it, for a download of $url that the site refused as it
     * would refuse a stranger: like expiredHint(), but a login that has not
     * expired may have been ended by the site. Null without cookies for it.
     */
    public static function refusedHint(string $url): ?string
    {
        $site = app(SiteResolver::class)->forUrl($url);

        if ($site === null || self::read($site) === null) {
            return null;
        }

        return self::expiredHint($url)
            ?? self::message($site, "login may have ended, although its cookies haven't expired");
    }

    /**
     * Until when the login in the site's cookies lasts, for its settings.
     * Null without cookies for the site.
     *
     * @return array{text: string, expired: bool}|null
     */
    public static function status(Site $site): ?array
    {
        $login = self::read($site);
        if ($login === null) {
            return null;
        }

        ['known' => $known, 'found' => $found, 'expires' => $expires] = $login;
        $expired = ! $found || self::isOver($expires);

        $text = match (true) {
            ! $found => 'No login in these cookies',
            $expires === 0 => $known ? 'Login has no expiry date' : 'Login seems to have no expiry date',
            $expired => ($known ? 'Login expired on ' : 'Login seems to have expired on ').self::date($expires),
            default => ($known ? 'Login expires on ' : 'Login seems to expire on ').self::date($expires).' at the latest',
        };

        return ['text' => $text, 'expired' => $expired];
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

        foreach (self::logins(self::ownCookies($site, $before)) as $cookie) {
            if (self::isOver(self::expiry($cookie)) && ! in_array(self::key($cookie), $left, true)) {
                $after[] = $cookie;
            }
        }

        return $after;
    }

    /**
     * The login in the site's cookies: whether it is one whose name is known,
     * whether it is there at all, and when the cookie that lasts longest
     * expires (0 without an expiry date). Null when the cookies don't tell.
     *
     * @return array{known: bool, found: bool, expires: int}|null
     */
    private static function read(Site $site): ?array
    {
        if (! $site->hasCookies()) {
            return null;
        }

        $cookies = self::ownCookies($site, NetscapeCookies::parse((string) file_get_contents($site->cookiesPath())));
        $known = array_filter($cookies, fn (array $cookie): bool => self::knownLogin($cookie) !== null) !== [];
        $expiries = array_map(self::expiry(...), self::logins($cookies));

        if ($expiries === []) {
            return $known ? ['known' => true, 'found' => false, 'expires' => 0] : null;
        }

        // Without an expiry date, a login lasts until the site ends it. Only
        // a known login counts: many sites give every visitor a session.
        $endless = $known && in_array(0, $expiries, true);

        return ['known' => $known, 'found' => true, 'expires' => $endless ? 0 : max($expiries)];
    }

    private static function isOver(int $expires): bool
    {
        return $expires !== 0 && $expires <= now()->getTimestamp();
    }

    private static function date(int $expires): string
    {
        return Carbon::createFromTimestamp($expires, config('app.timezone'))->format('F j, Y');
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
        return min((int) self::field($cookie, 4), self::END_OF_YEAR_9999);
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
