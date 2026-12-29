<?php

use App\Models\Site;
use App\Services\Sites\SiteLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

const DECEMBER_8 = 1796688000;
const FAR_AWAY = 9999999999;

beforeEach(function () {
    $this->cookiesDir = useTemporaryCookiesDirectory();
});

afterEach(fn () => File::deleteDirectory($this->cookiesDir));

/**
 * A site for $domain with these cookies.
 *
 * @param  array<string, int|string>  $cookies  name => unix time it expires, or 0 for "when the browser closes"
 */
function siteWithCookies(string $domain, array $cookies): Site
{
    $lines = array_map(
        fn (string $name, int|string $expires): string => ".{$domain}\tTRUE\t/\tTRUE\t{$expires}\t{$name}\tSECRET\n",
        array_keys($cookies),
        $cookies,
    );

    return tap(makeSite('Example', [$domain]))->storeCookies(implode('', $lines));
}

/**
 * The hint for a failed download from $domain, whose site has these cookies.
 *
 * @param  array<string, int>  $cookies
 */
function loginHint(string $domain, array $cookies): ?string
{
    siteWithCookies($domain, $cookies);

    return SiteLogin::expiredHint("https://www.{$domain}/post/1");
}

const PASTE_FRESH = ' Paste fresh cookies from a logged-in browser into the Example site in Settings → Sites.';

it('says when the login of a site it knows expired', function (string $domain, string $login) {
    expect(loginHint($domain, [$login => DECEMBER_8, 'theme' => FAR_AWAY, 'other_token' => FAR_AWAY]))
        ->toBe('The Example site\'s login expired on December 8, 2026.'.PASTE_FRESH);
})->with([['reddit.com', 'reddit_session'], ['youtube.com', 'LOGIN_INFO']]);

it('says when the cookies of a site it knows hold no login', function () {
    expect(loginHint('reddit.com', ['theme' => FAR_AWAY]))
        ->toBe('The Example site\'s cookies hold no login: it expired, or the browser they came from wasn\'t logged in.'.PASTE_FRESH);
});

it('recognizes the login cookie of any other site by its name', function (string $login) {
    expect(loginHint('site.example', [$login => DECEMBER_8, '_ga' => FAR_AWAY, 'csrftoken' => FAR_AWAY]))
        ->toBe('The Example site\'s login seems to have expired on December 8, 2026.'.PASTE_FRESH);
})->with(['sessionid', 'auth_token', 'accesstoken', 'user_session', 'SESSDATA', 'PHPSESSID', 'remember_user_token', 'xf_user', 'phpbb3_x1_sid', 'ipb_member_id']);

it('goes by the login cookie that lasts longest', function () {
    expect(loginHint('a.example', ['auth_token' => FAR_AWAY, 'short_token' => DECEMBER_8]))->toBeNull()
        ->and(loginHint('b.example', ['auth_token' => DECEMBER_8, 'short_token' => DECEMBER_8 - 86400 * 30]))->toContain('December 8, 2026');
});

it('goes by every cookie when none is named like a login', function () {
    expect(loginHint('a.example', ['a' => DECEMBER_8, 'b' => DECEMBER_8 - 86400]))->toContain('seems to have expired on December 8, 2026')
        ->and(loginHint('b.example', ['a' => DECEMBER_8, 'b' => FAR_AWAY]))->toBeNull();
});

it('says nothing while a login still works, or may', function (string $domain, array $cookies) {
    expect(loginHint($domain, $cookies))->toBeNull();
})->with([
    'known site' => ['reddit.com', ['reddit_session' => FAR_AWAY, 'token_v2' => DECEMBER_8]],
    'known site, login without an expiry date' => ['reddit.com', ['reddit_session' => 0, 'token_v2' => DECEMBER_8]],
    'other site' => ['site.example', ['sessionid' => FAR_AWAY]],
    'other site, no expiry dates at all' => ['site.example', ['sessionid' => 0]],
]);

it('ignores cookies for other sites in the same file', function () {
    $site = makeSite('Example', ['site.example']);
    $site->storeCookies(".site.example\tTRUE\t/\tTRUE\t".DECEMBER_8."\tsessionid\tSECRET\n.bank.example\tTRUE\t/\tTRUE\t".FAR_AWAY."\tsessionid\tSECRET\n");

    expect(SiteLogin::expiredHint('https://site.example/post/1'))->toContain('December 8, 2026');
});

it('goes by the valid copy when a login is there twice', function () {
    $site = makeSite('Example', ['reddit.com']);
    $site->storeCookies(".reddit.com\tTRUE\t/\tTRUE\t".DECEMBER_8."\treddit_session\tSECRET\nwww.reddit.com\tFALSE\t/\tTRUE\t".FAR_AWAY."\treddit_session\tSECRET\n");

    expect(SiteLogin::expiredHint('https://www.reddit.com/r/a'))->toBeNull();
});

it('says nothing without cookies or without a site', function () {
    makeSite('Example', ['site.example']);

    expect(SiteLogin::expiredHint('https://site.example/post/1'))->toBeNull()
        ->and(SiteLogin::expiredHint('https://elsewhere.example/v'))->toBeNull()
        ->and(SiteLogin::expiredHint(''))->toBeNull();
});

describe('SiteLogin::refusedHint', function () {
    it('says that a login the site refused may have ended', function (string $domain, array $cookies) {
        siteWithCookies($domain, $cookies);

        expect(SiteLogin::refusedHint("https://www.{$domain}/post/1"))
            ->toBe("The Example site's login may have ended, although its cookies haven't expired.".PASTE_FRESH);
    })->with([
        'known site' => ['reddit.com', ['reddit_session' => FAR_AWAY]],
        'known site, login without an expiry date' => ['reddit.com', ['reddit_session' => 0]],
        'other site' => ['site.example', ['sessionid' => FAR_AWAY]],
    ]);

    it('names the date when the login has expired', function () {
        siteWithCookies('reddit.com', ['reddit_session' => DECEMBER_8]);

        expect(SiteLogin::refusedHint('https://www.reddit.com/r/a'))
            ->toBe('The Example site\'s login expired on December 8, 2026.'.PASTE_FRESH);
    });

    it('says nothing without cookies or without a site', function () {
        makeSite('Example', ['site.example']);

        expect(SiteLogin::refusedHint('https://site.example/post/1'))->toBeNull()
            ->and(SiteLogin::refusedHint('https://elsewhere.example/v'))->toBeNull();
    });
});

describe('SiteLogin::status', function () {
    it('says until when a login lasts', function (string $domain, array $cookies, string $text) {
        expect(SiteLogin::status(siteWithCookies($domain, $cookies)))->toBe(['text' => $text, 'expired' => false]);
    })->with([
        'known site' => ['reddit.com', ['reddit_session' => FAR_AWAY, 'token_v2' => DECEMBER_8], 'Login expires on November 20, 2286 at the latest'],
        'other site' => ['site.example', ['sessionid' => FAR_AWAY, 'csrftoken' => DECEMBER_8], 'Login seems to expire on November 20, 2286 at the latest'],
        'known site, no expiry date' => ['reddit.com', ['reddit_session' => 0, 'theme' => FAR_AWAY], 'Login has no expiry date'],
        'other site, no expiry date' => ['site.example', ['sessionid' => 0, '_ga' => FAR_AWAY], 'Login seems to have no expiry date'],
    ]);

    it('says when there is no working login', function (string $domain, array $cookies, string $text) {
        expect(SiteLogin::status(siteWithCookies($domain, $cookies)))->toBe(['text' => $text, 'expired' => true]);
    })->with([
        'known site' => ['reddit.com', ['reddit_session' => DECEMBER_8, 'theme' => FAR_AWAY], 'Login expired on December 8, 2026'],
        'other site' => ['site.example', ['sessionid' => DECEMBER_8, '_ga' => FAR_AWAY], 'Login seems to have expired on December 8, 2026'],
        'known site without a login' => ['reddit.com', ['theme' => FAR_AWAY], 'No login in these cookies'],
    ]);

    it('copes with an expiry date no calendar has', function () {
        expect(SiteLogin::status(siteWithCookies('reddit.com', ['reddit_session' => str_repeat('9', 30)])))
            ->toBe(['text' => 'Login expires on December 31, 9999 at the latest', 'expired' => false]);
    });

    it('is null without cookies for the site', function () {
        $site = siteWithCookies('site.example', ['sessionid' => FAR_AWAY]);
        $site->update(['domains' => ['elsewhere.example']]);

        expect(SiteLogin::status($site))->toBeNull()
            ->and(SiteLogin::status(makeSite('Empty', ['empty.example'])))->toBeNull();
    });
});
