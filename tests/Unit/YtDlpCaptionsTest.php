<?php

use App\Services\Download\YtDlpCaptions;
use Illuminate\Support\Facades\Log;

describe('YtDlpCaptions arguments', function () {
    it('asks for the uploader\'s captions, then the site\'s automatic ones, and lets a missing caption fail only itself', function () {
        expect(YtDlpCaptions::arguments())->toBe([
            '--ignore-errors',
            '--write-subs',
            '--write-auto-subs',
            '--sub-langs', 'en',
            '--embed-subs',
        ]);
    });

    it('leaves out the automatic captions when they are turned off', function () {
        config(['mgd.video_quality.auto_subs' => false]);

        expect(YtDlpCaptions::arguments())->toBe([
            '--ignore-errors', '--write-subs', '--sub-langs', 'en', '--embed-subs',
        ]);
    });

    it('asks for no captions when captions are turned off', function () {
        config(['mgd.video_quality.embed_subs' => false, 'mgd.video_quality.auto_subs' => false]);

        expect(YtDlpCaptions::arguments())->toBe([]);
    });
});

describe('YtDlpCaptions failures', function () {
    it('logs each caption yt-dlp could not download, and nothing else it warned about', function () {
        Log::spy();
        $errorOutput = "WARNING: skipping cookie file entry due to invalid length 3: '.example.com\tTRUE\tsecret'\n"
            ."WARNING: Unable to download video subtitles for 'en': HTTP Error 429: Too Many Requests\n"
            ."WARNING: Skipping embedding en subtitle because the file is missing\n";

        YtDlpCaptions::logFailures($errorOutput, 'https://example.com/watch?v=1', ['yt-dlp', '--', 'https://example.com/watch?v=1']);

        Log::shouldHaveReceived('warning')->once()->with('A caption could not be downloaded; the video was kept without it', [
            'url' => 'https://example.com/watch?v=1',
            'error' => "Unable to download video subtitles for 'en': HTTP Error 429: Too Many Requests",
        ]);
    });

    it('logs nothing when every caption came through', function () {
        Log::spy();

        YtDlpCaptions::logFailures("WARNING: [youtube] Falling back to generic n function search\n", 'https://example.com/watch?v=1', ['yt-dlp']);

        Log::shouldNotHaveReceived('warning');
    });

    it('keeps a proxy password out of a logged caption failure', function () {
        Log::spy();
        $command = ['yt-dlp', '--proxy', 'socks5://me:hunter22@proxy.example:1080', '--', 'https://example.com/watch?v=1'];

        YtDlpCaptions::logFailures(
            "WARNING: Unable to download video subtitles for 'en': Unable to connect to proxy socks5://me:hunter22@proxy.example:1080\n",
            'https://example.com/watch?v=1',
            $command,
        );

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($context['error'], 'socks5://me:***@proxy.example:1080')
                && ! str_contains($context['error'], 'hunter22')
        );
    });
});
