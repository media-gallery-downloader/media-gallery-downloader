<?php

use App\Models\CaptionSource;
use App\Services\Download\DownloadedCaption;
use App\Services\Download\YtDlpCaptions;
use App\Settings\MaintenanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

/**
 * @param  list<string>  $languages
 */
function captionSettings(bool $enabled = true, array $languages = ['en'], bool $ownLanguage = true): void
{
    $settings = app(MaintenanceSettings::class);
    $settings->captions_enabled = $enabled;
    $settings->caption_languages = $languages;
    $settings->captions_own_language = $ownLanguage;
    $settings->save();
}

/**
 * yt-dlp's metadata for a video, trimmed to what YtDlpCaptions reads: the
 * video's language, the uploader's tracks and the site's own, by code.
 *
 * @param  list<string>  $uploader
 * @param  list<string>  $automatic
 */
function captionTracks(?string $language, array $uploader, array $automatic = []): array
{
    $tracks = fn (array $codes) => array_fill_keys($codes, [['ext' => 'vtt']]);

    return ['language' => $language, 'subtitles' => $tracks($uploader), 'automatic_captions' => $tracks($automatic)];
}

/** YouTube's automatic tracks for a video in $language: its speech-to-text, and translations of it. */
function youtubeAutomatic(string $language): array
{
    return [$language.'-orig', 'en', 'de', 'fr', 'pt-BR', 'zh-Hans'];
}

describe('YtDlpCaptions arguments', function () {
    it('asks for the uploader\'s captions, then the site\'s automatic ones, as WebVTT files, and lets a missing caption fail only itself', function () {
        expect(YtDlpCaptions::arguments('/tmp/run'))->toBe([
            '--ignore-errors',
            '--write-subs',
            '--write-auto-subs',
            '--sub-langs', 'en',
            '--convert-subs', 'vtt',
            '--embed-subs',
            '--print-to-file', '%(.{subtitles,requested_subtitles})j', '/tmp/run/mgd-captions.json',
        ]);
    });

    it('leaves out the automatic captions when they are turned off', function () {
        config(['mgd.video_quality.auto_subs' => false]);

        expect(YtDlpCaptions::arguments('/tmp/run'))->toBe([
            '--ignore-errors', '--write-subs', '--sub-langs', 'en', '--convert-subs', 'vtt', '--embed-subs',
            '--print-to-file', '%(.{subtitles,requested_subtitles})j', '/tmp/run/mgd-captions.json',
        ]);
    });

    it('asks for no captions when captions are turned off', function () {
        captionSettings(enabled: false);

        expect(YtDlpCaptions::arguments('/tmp/run', captionTracks('en', ['en'])))->toBe([]);
    });

    it('asks for the tracks it chose from the metadata', function () {
        captionSettings(languages: ['en', 'fr']);

        expect(YtDlpCaptions::arguments('/tmp/run', captionTracks('de-DE', ['de-DE-G-ASfWnHZMk'], youtubeAutomatic('de'))))
            ->toContain('--sub-langs', 'en,fr,de-DE-G-ASfWnHZMk');
    });

    it('asks for the setting\'s languages as they are when the metadata lists no tracks', function () {
        captionSettings(languages: ['en', 'fr']);

        expect(YtDlpCaptions::arguments('/tmp/run', captionTracks(null, [])))->toContain('--sub-langs', 'en,fr');
    });

    it('writes the caption metadata to a path yt-dlp reads literally', function () {
        expect(YtDlpCaptions::arguments('/tmp/100%'))->toContain('/tmp/100%%/mgd-captions.json');
    });
});

describe('YtDlpCaptions::languages', function () {
    it('asks for English by default, and nothing more for an English video', function () {
        expect(YtDlpCaptions::languages(captionTracks('en', ['en', 'de', 'pt-BR'], youtubeAutomatic('en'))))->toBe(['en']);
    });

    it('adds the video\'s own language: the uploader\'s track in it', function () {
        expect(YtDlpCaptions::languages(captionTracks('de-DE', ['de-DE-G-ASfWnHZMk'], youtubeAutomatic('de'))))
            ->toBe(['en', 'de-DE-G-ASfWnHZMk']);
    });

    it('adds the video\'s own language: or else YouTube\'s speech-to-text in it, which is no translation', function () {
        expect(YtDlpCaptions::languages(captionTracks('de', [], youtubeAutomatic('de'))))->toBe(['en', 'de-orig']);
    });

    it('takes the site\'s speech-to-text for a language it is the video\'s own', function () {
        captionSettings(languages: ['de', 'en']);

        expect(YtDlpCaptions::languages(captionTracks('de', [], youtubeAutomatic('de'))))->toBe(['de-orig', 'en']);
    });

    it('leaves the video\'s own language out when that is turned off', function () {
        captionSettings(ownLanguage: false);

        expect(YtDlpCaptions::languages(captionTracks('de', [], youtubeAutomatic('de'))))->toBe(['en']);
    });

    it('keeps the order of the setting, and the uploader\'s tracks before the site\'s', function () {
        captionSettings(languages: ['fr', 'en']);

        expect(YtDlpCaptions::languages(captionTracks('en', ['en', 'fr'], youtubeAutomatic('en'))))->toBe(['fr', 'en']);
    });

    it('takes a regional track for a language, whatever code the site gives it', function () {
        expect(YtDlpCaptions::languages(captionTracks(null, ['en-GB'])))->toBe(['en-GB'])
            ->and(YtDlpCaptions::languages(captionTracks(null, ['eng-US'])))->toBe(['eng-US']);
    });

    it('takes only the region asked for', function () {
        captionSettings(languages: ['pt-BR'], ownLanguage: false);

        expect(YtDlpCaptions::languages(captionTracks('en', ['pt-PT', 'pt-BR'])))->toBe(['pt-BR'])
            ->and(YtDlpCaptions::languages(captionTracks('en', ['pt-PT'])))->toBe([]);
    });

    it('takes none of the site\'s own tracks when those are turned off', function () {
        config(['mgd.video_quality.auto_subs' => false]);

        expect(YtDlpCaptions::languages(captionTracks('de', [], youtubeAutomatic('de'))))->toBe([]);
    });

    it('leaves out codes yt-dlp would read as a pattern', function () {
        expect(YtDlpCaptions::languages(captionTracks(null, ['en.*', 'en'])))->toBe(['en']);
    });
});

describe('YtDlpCaptions::found', function () {
    beforeEach(function () {
        $this->dir = storage_path('framework/testing/captions_'.str_replace('.', '', uniqid('', true)));
        File::ensureDirectoryExists($this->dir);
    });

    afterEach(function () {
        File::deleteDirectory($this->dir);
    });

    it('finds each caption yt-dlp wrote beside the video, with its language, the site\'s name for it and its source', function () {
        File::put("{$this->dir}/A [b] c.d.mp4", 'video');
        File::put("{$this->dir}/A [b] c.d.de-orig.vtt", "WEBVTT\n");
        File::put("{$this->dir}/A [b] c.d.de-DE-G-ASfWnHZMk.vtt", "WEBVTT\n");
        // What yt-dlp printed for this run, trimmed: the uploader's tracks,
        // and the format it chose for each language asked for.
        File::put("{$this->dir}/mgd-captions.json", json_encode([
            'subtitles' => ['de-DE-G-ASfWnHZMk' => [['ext' => 'json3', 'name' => 'German (Germany)']]],
            'requested_subtitles' => [
                'de-DE-G-ASfWnHZMk' => ['ext' => 'vtt'],
                'de-orig' => ['ext' => 'vtt', 'name' => 'German (Original)'],
            ],
        ])."\n");

        $found = YtDlpCaptions::found("{$this->dir}/A [b] c.d.mp4");
        usort($found, fn (DownloadedCaption $a, DownloadedCaption $b) => strcmp($a->language, $b->language));

        expect($found)->toEqual([
            new DownloadedCaption("{$this->dir}/A [b] c.d.de-DE-G-ASfWnHZMk.vtt", 'de-DE-G-ASfWnHZMk', 'German (Germany)', CaptionSource::Uploader),
            new DownloadedCaption("{$this->dir}/A [b] c.d.de-orig.vtt", 'de-orig', 'German (Original)', CaptionSource::Automatic),
        ]);
    });

    it('takes a caption it knows nothing about for the site\'s own, without a name', function () {
        File::put("{$this->dir}/Clip.mp4", 'video');
        File::put("{$this->dir}/Clip.fr.vtt", "WEBVTT\n");

        expect(YtDlpCaptions::found("{$this->dir}/Clip.mp4"))
            ->toEqual([new DownloadedCaption("{$this->dir}/Clip.fr.vtt", 'fr', null, CaptionSource::Automatic)]);
    });

    it('leaves out files that aren\'t a WebVTT caption of this video', function () {
        File::put("{$this->dir}/Clip.mp4", 'video');
        File::put("{$this->dir}/Clip.en.srt", "1\n");
        File::put("{$this->dir}/Clip.live_chat.json", '{}');
        File::put("{$this->dir}/Other.en.vtt", "WEBVTT\n");
        File::put("{$this->dir}/Clip.a b.vtt", "WEBVTT\n");
        File::put("{$this->dir}/Clip.vtt", "WEBVTT\n");
        File::put("{$this->dir}/mgd-captions.json", 'not json');

        expect(YtDlpCaptions::found("{$this->dir}/Clip.mp4"))->toBe([]);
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
