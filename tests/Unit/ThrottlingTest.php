<?php

use App\Services\Download\Throttling;

it('recognises a site asking us to slow down', fn (string $error) => expect(Throttling::detected($error))->toBeTrue())->with([
    'yt-dlp error: ERROR: [Reddit] abc: Unable to download JSON metadata: HTTP Error 429: Too Many Requests',
    "gallery-dl could not read the post: '429 Too Many Requests' for 'https://example.com/x'",
    'Error downloading file. Status: 429',
    'ERROR: [youtube] abc: Video unavailable. The current session has been rate-limited by YouTube for up to an hour.',
    'ERROR: [youtube] abc: This content isn’t available, try again later.',
    "ERROR: [youtube] abc: This content isn't available, try again later.",
    "WARNING: Unable to download video subtitles for 'de': HTTP Error 429: Too Many Requests\nERROR: [youtube] abc: HTTP Error 429: Too Many Requests",
    "Saved 1 of 3 items. Item 2: \xff HTTP Error 429",
    "gallery-dl could not read the post: '429 Too Many Requests' for 'https://www.reddit.com/r/pics/comments/abc/caption_this/'",
    'Unable to download JSON metadata: HTTP Error 429: Too Many Requests (https://example.com/subtitles)',
    'The process "gallery-dl" exceeded the timeout of 120 seconds. gallery-dl last reported: Waiting for 8 minutes until 12:00:00 (rate limit)',
    'gallery-dl could not read the post: Rate limit reached',
    'gallery-dl could not read the post: Aborting - Rate limit will reset at 12:00:00',
    "gallery-dl could not read the post: KeyError: 'data'. gallery-dl also reported: API rate limit exceeded",
]);

it('does not take other errors for throttling', fn (string $error) => expect(Throttling::detected($error))->toBeFalse())->with([
    "Unable to download video subtitles for 'de': HTTP Error 429: Too Many Requests\nERROR: [youtube] abc: Video unavailable",
    'ERROR: Unable to download video captions: HTTP Error 429: Too Many Requests',
    'ERROR: [generic] 429 ways to fold a map: HTTP Error 404: Not Found',
    'HTTP Error 403: Forbidden',
    'The process "gallery-dl --limit-rate 512000" exceeded the timeout of 120 seconds.',
    "[downloader.http][warning] Invalid rate limit ('fast')",
]);
