<?php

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
 * The hint for a failed download from $domain, whose site has these cookies.
 *
 * @param  array<string, int>  $cookies  name => unix time it expires, or 0 for "when the browser closes"
 */
function loginHint(string $domain, array $cookies): ?string
{
    $lines = array_map(
        fn (string $name, int $expires): string => ".{$domain}\tTRUE\t/\tTRUE\t{$expires}\t{$name}\tSECRET\n",
        array_keys($cookies),
        $cookies,
    );
    makeSite('Example', [$domain])->storeCookies(implode('', $lines));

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
