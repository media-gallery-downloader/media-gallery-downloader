<?php

use App\Services\Sites\RedditLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->cookiesDir = useTemporaryCookiesDirectory();
    $this->site = makeSite('Reddit', ['reddit.com', 'redd.it']);
    $this->post = 'https://www.reddit.com/r/a/comments/1/b/';
});

afterEach(fn () => File::deleteDirectory($this->cookiesDir));

/** A stored cookie line; $expires is a unix time, or 0 for "until the browser closes". */
function redditCookieLine(string $name, int $expires, string $domain = '.reddit.com'): string
{
    return "{$domain}\tTRUE\t/\tTRUE\t{$expires}\t{$name}\tSECRET\n";
}

it('says when the login expired', function () {
    $this->site->storeCookies(redditCookieLine('reddit_session', 1796688000).redditCookieLine('theme', 9999999999));

    expect(RedditLogin::expiredHint($this->post))->toBe('The Reddit site\'s login expired on December 8, 2026. Paste fresh cookies from a logged-in browser into the Reddit site in Settings → Sites.');
});

it('says when the cookies hold no login, as after yt-dlp dropped an expired one', function () {
    $this->site->storeCookies(redditCookieLine('theme', 9999999999));

    expect(RedditLogin::expiredHint($this->post))->toBe('The Reddit site\'s cookies hold no login: it expired, or the browser they came from wasn\'t logged in. Paste fresh cookies from a logged-in browser into the Reddit site in Settings → Sites.');
});

it('says nothing while a login still works', function (string $cookies) {
    $this->site->storeCookies($cookies);

    expect(RedditLogin::expiredHint($this->post))->toBeNull();
})->with([
    'not expired' => [redditCookieLine('reddit_session', 9999999999)],
    'without an expiry date' => [redditCookieLine('reddit_session', 0)],
    'beside an older, expired one' => [redditCookieLine('reddit_session', 1796688000).redditCookieLine('reddit_session', 9999999999, 'www.reddit.com')],
]);

it('says nothing about other sites', function () {
    makeSite('Imgur', ['imgur.com'])->storeCookies(redditCookieLine('sid', 1796688000, '.imgur.com'));

    expect(RedditLogin::expiredHint('https://imgur.com/a/abc'))->toBeNull();
});

it('says nothing without cookies or without a site', function () {
    expect(RedditLogin::expiredHint($this->post))->toBeNull()
        ->and(RedditLogin::expiredHint('https://example.com/v'))->toBeNull()
        ->and(RedditLogin::expiredHint(''))->toBeNull();
});
