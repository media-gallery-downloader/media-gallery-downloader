<?php

use App\Support\Cancellation;
use App\Support\CommandSecrets;
use App\Support\DownloadCancelledException;
use Symfony\Component\Process\Process;

describe('CommandSecrets', function () {
    it('hides the password in a proxy address', function () {
        $command = ['yt-dlp', '--proxy', 'socks5://me:hunter22@proxy.example:1080', '--', 'https://example.com/v'];
        $text = 'The process "\'yt-dlp\' \'--proxy\' \'socks5://me:hunter22@proxy.example:1080\'" exceeded the timeout of 600 seconds.';

        expect(CommandSecrets::redact($text, $command))
            ->toBe('The process "\'yt-dlp\' \'--proxy\' \'socks5://me:***@proxy.example:1080\'" exceeded the timeout of 600 seconds.');
    });

    it('hides the values of options that carry secrets', function (array $command, string $secret) {
        $text = 'ran '.implode(' ', $command).' and it echoed '.$secret;

        expect(CommandSecrets::redact($text, $command))->not->toContain($secret)->toContain('***');
    })->with([
        'password' => [['yt-dlp', '--password', 'pa55word', '--', 'https://example.com/v'], 'pa55word'],
        'password with =' => [['yt-dlp', '--video-password=vidpa55', '--', 'https://example.com/v'], 'vidpa55'],
        'short password flag' => [['gallery-dl', '-p', 'pa55word', '--', 'https://example.com/v'], 'pa55word'],
        'authorization header' => [['yt-dlp', '--add-headers', 'Authorization:Bearer tok3n-xyz', '--', 'https://example.com/v'], 'Bearer tok3n-xyz'],
        'cookie header' => [['yt-dlp', '--add-header', 'Cookie: sid=abc123', '--', 'https://example.com/v'], 'sid=abc123'],
        'gallery-dl option' => [['gallery-dl', '-o', 'extractor.reddit.client-secret=s3cr3t', '--', 'https://example.com/v'], 's3cr3t'],
    ]);

    it('hides a password the command line had to quote', function () {
        $command = ['yt-dlp', '--password', "it's-me", '--', 'https://example.com/v'];
        $text = "The process \"'yt-dlp' '--password' 'it'\\''s-me' '--' 'https://example.com/v'\" exceeded the timeout of 600 seconds.";

        expect(CommandSecrets::redact($text, $command))->not->toContain('s-me');
    });

    it('hides the password of any address in the text', function () {
        expect(CommandSecrets::redact('Unable to connect to proxy http://a:b0b0b@proxy.example:8080 (refused)', []))
            ->toBe('Unable to connect to proxy http://a:***@proxy.example:8080 (refused)');
    });

    it('leaves everything else alone', function () {
        $command = ['yt-dlp', '-o', '/tmp/x/%(title)s.%(ext)s', '--add-headers', 'Referer: https://example.com', '--', 'https://example.com/watch?v=abc&t=1'];
        $text = 'ERROR: [generic] Unable to download https://example.com/watch?v=abc&t=1 to /tmp/x/%(title)s.%(ext)s (Referer: https://example.com)';

        expect(CommandSecrets::redact($text, $command))->toBe($text);
    });

    it('reports a cancel as one, not as a program that could not run', function () {
        // No run token, so not (or no longer) a running download.
        app()->instance(Cancellation::class, Cancellation::for('dl-1', ''));

        expect(fn () => CommandSecrets::run(new Process(['true']), ['true']))->toThrow(DownloadCancelledException::class);
    });
});
