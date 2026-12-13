<?php

namespace App\Services\Download;

use App\Support\CommandSecrets;
use Illuminate\Support\Facades\Log;

/**
 * The captions of a yt-dlp video download: what to ask yt-dlp for, and what
 * to make of the captions it could not download.
 */
final class YtDlpCaptions
{
    /**
     * yt-dlp options for the captions of a download, in the language set in
     * mgd.video_quality.sub_lang: the uploader's own captions, or else the
     * site's automatic ones, embedded in the video.
     *
     * --ignore-errors turns a caption that can't be downloaded into a
     * warning, so the video is kept without it. Without it, yt-dlp fails the
     * whole run, video and all: YouTube refuses its machine translations
     * with HTTP 429, so every video that isn't in the caption language
     * failed. Every other error still fails the run: yt-dlp exits with 1
     * for a failed download, merge or post-processing step either way.
     *
     * --write-subs is what gets the uploader's captions: --embed-subs only
     * implies it when --write-auto-subs is absent. yt-dlp prefers the
     * uploader's captions to automatic ones in the same language.
     *
     * @return list<string>
     */
    public static function arguments(): array
    {
        $embed = (bool) config('mgd.video_quality.embed_subs', true);
        $automatic = (bool) config('mgd.video_quality.auto_subs', true);

        if (! $embed && ! $automatic) {
            return [];
        }

        return [
            '--ignore-errors',
            '--write-subs',
            ...($automatic ? ['--write-auto-subs'] : []),
            '--sub-langs', (string) config('mgd.video_quality.sub_lang', 'en'),
            ...($embed ? ['--embed-subs'] : []),
        ];
    }

    /**
     * Log each caption a successful yt-dlp run on $url reported it could not
     * download. Only those lines: yt-dlp's other warnings can quote the
     * site's cookies.
     *
     * @param  list<string>  $command
     */
    public static function logFailures(string $errorOutput, string $url, array $command): void
    {
        preg_match_all('/^WARNING: (Unable to download video subtitles for .*)$/m', $errorOutput, $matches);

        foreach ($matches[1] as $failure) {
            Log::warning('A caption could not be downloaded; the video was kept without it', [
                'url' => $url,
                'error' => CommandSecrets::redact(rtrim($failure), $command),
            ]);
        }
    }
}
