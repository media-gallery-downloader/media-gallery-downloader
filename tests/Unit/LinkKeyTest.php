<?php

use App\Support\LinkKey;

it('takes every address of a YouTube video for the same link', function (string $url) {
    expect(LinkKey::of($url))->toBe('youtube:dQw4w9WgXcQ');
})->with([
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    'https://m.youtube.com/watch?app=desktop&v=dQw4w9WgXcQ&t=42s',
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123&index=4',
    'https://youtu.be/dQw4w9WgXcQ?si=abc',
    'https://www.youtube.com/shorts/dQw4w9WgXcQ',
    'https://www.youtube.com/live/dQw4w9WgXcQ?feature=share',
]);

it('takes every address of a Reddit post for the same link', function (string $url) {
    expect(LinkKey::of($url))->toBe('reddit:1abc23');
})->with([
    'https://www.reddit.com/r/videos/comments/1abc23/a_title/',
    'https://old.reddit.com/r/videos/comments/1abc23/',
    'https://www.reddit.com/r/videos/comments/1abc23/a_title/?utm_source=share&utm_medium=web2x',
]);

it('ignores only what does not change where a link leads', function () {
    expect(LinkKey::of('https://www.Example.com/a/?b=2&a=1&utm_source=x#top'))->toBe(LinkKey::of('http://example.com/a?a=1&b=2'))
        ->and(LinkKey::of('https://example.com/watch?v=1'))->not->toBe(LinkKey::of('https://example.com/watch?v=2'))
        ->and(LinkKey::of('https://example.com/A'))->not->toBe(LinkKey::of('https://example.com/a'))
        ->and(LinkKey::of('https://example.com/#/v/1'))->not->toBe(LinkKey::of('https://example.com/#/v/2'))
        ->and(LinkKey::of('https://example.com/a?si=5'))->not->toBe(LinkKey::of('https://example.com/a?si=6'))
        ->and(LinkKey::of('https://example.com:8080/a'))->not->toBe(LinkKey::of('https://example.com/a'));
});

it('knows playlists and channels from videos', function () {
    expect(LinkKey::isYouTubePlaylist('https://www.youtube.com/playlist?list=PL1'))->toBeTrue()
        ->and(LinkKey::isYouTubePlaylist('https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL1'))->toBeFalse()
        ->and(LinkKey::isYouTubePlaylist('https://example.com/playlist?list=PL1'))->toBeFalse()
        ->and(LinkKey::isYouTubeChannel('https://www.youtube.com/@name/videos'))->toBeTrue()
        ->and(LinkKey::isYouTubeChannel('https://www.youtube.com/channel/UC1'))->toBeTrue()
        ->and(LinkKey::isYouTubeChannel('https://www.youtube.com/watch?v=dQw4w9WgXcQ'))->toBeFalse();
});
