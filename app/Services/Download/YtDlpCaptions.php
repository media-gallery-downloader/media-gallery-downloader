<?php

namespace App\Services\Download;

use App\Models\CaptionSource;
use App\Support\CommandSecrets;
use Illuminate\Support\Facades\Log;

/**
 * The captions of a yt-dlp video download: what to ask yt-dlp for, which
 * captions it wrote, and what to make of the ones it could not download.
 */
final class YtDlpCaptions
{
    /**
     * The file in the download's directory where yt-dlp prints what mgd needs
     * to know about the captions (see arguments()).
     */
    private const METADATA_FILE = 'mgd-captions.json';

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
     * --convert-subs vtt: mgd keeps each caption as a WebVTT file beside the
     * video (see CaptionFiles), the only kind browsers can show.
     *
     * --print-to-file writes the uploader's tracks and the track yt-dlp chose
     * for each language into $directory, the download's directory, for
     * found(). Only those two: the site's own tracks run to thousands of
     * machine translations on YouTube.
     *
     * @return list<string>
     */
    public static function arguments(string $directory): array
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
            '--convert-subs', 'vtt',
            ...($embed ? ['--embed-subs'] : []),
            // A "%" in the path would start a template field.
            '--print-to-file', '%(.{subtitles,requested_subtitles})j', str_replace('%', '%%', $directory).'/'.self::METADATA_FILE,
        ];
    }

    /**
     * The WebVTT captions yt-dlp wrote beside $videoFile, each named
     * `<video name>.<language>.vtt`. A language among the uploader's tracks
     * came from the uploader (yt-dlp prefers those), any other from the site;
     * the label is the site's name for the track, when it gave one.
     *
     * @return list<DownloadedCaption>
     */
    public static function found(string $videoFile): array
    {
        $directory = dirname($videoFile);
        $prefix = pathinfo($videoFile, PATHINFO_FILENAME).'.';
        $metadata = self::metadata($directory);
        $captions = [];

        foreach (scandir($directory) ?: [] as $name) {
            if (! str_starts_with($name, $prefix) || ! str_ends_with($name, '.vtt')) {
                continue;
            }

            $language = substr($name, strlen($prefix), -strlen('.vtt'));
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $language) !== 1) {
                continue;
            }

            $uploader = is_array($metadata['subtitles'][$language] ?? null) ? $metadata['subtitles'][$language] : null;

            $captions[] = new DownloadedCaption(
                $directory.'/'.$name,
                $language,
                self::label([$metadata['requested_subtitles'][$language] ?? null, ...($uploader ?? [])]),
                $uploader !== null ? CaptionSource::Uploader : CaptionSource::Automatic,
            );
        }

        return $captions;
    }

    /**
     * What yt-dlp printed about the captions into $directory; empty when it
     * printed nothing readable.
     *
     * @return array<string, mixed>
     */
    private static function metadata(string $directory): array
    {
        $file = $directory.'/'.self::METADATA_FILE;
        $line = is_file($file) ? strtok((string) file_get_contents($file), "\n") : false;
        $metadata = $line !== false ? json_decode($line, true) : null;

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * The first name among a track's formats (YouTube leaves some unnamed).
     *
     * @param  array<mixed>  $formats
     */
    private static function label(array $formats): ?string
    {
        foreach ($formats as $format) {
            if (is_array($format) && is_string($format['name'] ?? null) && $format['name'] !== '') {
                return $format['name'];
            }
        }

        return null;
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
