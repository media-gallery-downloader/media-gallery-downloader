<?php

namespace App\Services\Download;

use App\Models\CaptionSource;
use App\Settings\MaintenanceSettings;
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
     * A language code as sites give them ("en", "pt-BR", "de-orig",
     * "eng-US"): nothing yt-dlp's --sub-langs would read as a pattern.
     */
    private const CODE = '/^[A-Za-z0-9_-]{1,64}$/';

    /**
     * yt-dlp options for the captions of a download, as Settings has them:
     * the tracks languages() chooses from yt-dlp's $metadata for the video,
     * embedded in the video. Without metadata, or when no track is in a
     * language Settings asks for, the languages go to yt-dlp as they are.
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
     * @param  array<string, mixed>  $metadata
     * @return list<string>
     */
    public static function arguments(string $directory, array $metadata = []): array
    {
        $settings = app(MaintenanceSettings::class);
        $languages = self::languages($metadata) ?: $settings->caption_languages;

        if (! $settings->captions_enabled || $languages === []) {
            return [];
        }

        return [
            '--ignore-errors',
            '--write-subs',
            ...(config('mgd.video_quality.auto_subs', true) ? ['--write-auto-subs'] : []),
            '--sub-langs', implode(',', $languages),
            '--convert-subs', 'vtt',
            ...(config('mgd.video_quality.embed_subs', true) ? ['--embed-subs'] : []),
            // A "%" in the path would start a template field.
            '--print-to-file', '%(.{subtitles,requested_subtitles})j', str_replace('%', '%%', $directory).'/'.self::METADATA_FILE,
        ];
    }

    /**
     * The caption tracks to ask yt-dlp for, from its $metadata for the video:
     * for each language in Settings, in order, the uploader's track in it, or
     * else the site's own. Then, when Settings says so, a track in the
     * video's own language (yt-dlp's "language"), unless one is there
     * already. A language the video has no track in is left out.
     *
     * A language matches its regional tracks ("en" matches "en-GB" and
     * TikTok's "eng-US"); a language with a region matches only that
     * region. Of the site's own tracks, YouTube's "<language>-orig" comes
     * first: its speech-to-text of audio in that language (the video's own,
     * or a dubbed audio track), where the plain code is a machine
     * translation, which YouTube often refuses.
     *
     * @param  array<string, mixed>  $metadata
     * @return list<string>
     */
    public static function languages(array $metadata): array
    {
        $settings = app(MaintenanceSettings::class);
        $uploader = self::codes($metadata['subtitles'] ?? null);
        $automatic = config('mgd.video_quality.auto_subs', true) ? self::codes($metadata['automatic_captions'] ?? null) : [];
        $chosen = [];

        foreach ($settings->caption_languages as $language) {
            $track = self::track((string) $language, $uploader, $automatic);
            if ($track !== null && ! in_array($track, $chosen, true)) {
                $chosen[] = $track;
            }
        }

        $own = $metadata['language'] ?? null;
        if ($settings->captions_own_language && is_string($own) && preg_match(self::CODE, $own) === 1) {
            $primary = self::primary($own);
            $covered = array_filter($chosen, fn (string $track) => self::primary($track) === $primary);
            $track = $covered === [] ? self::track($primary, $uploader, $automatic) : null;
            if ($track !== null) {
                $chosen[] = $track;
            }
        }

        return $chosen;
    }

    /**
     * The track for $language: the uploader's, or else the site's own.
     *
     * @param  list<string>  $uploader
     * @param  list<string>  $automatic
     */
    private static function track(string $language, array $uploader, array $automatic): ?string
    {
        $original = self::primary($language).'-orig';
        $speechToText = ! str_contains($language, '-') && in_array($original, $automatic, true) ? $original : null;

        return self::match($language, $uploader) ?? $speechToText ?? self::match($language, $automatic);
    }

    /**
     * The first of $codes in $language: the same code, or else one of its
     * regional tracks (a language with a region: the same locale).
     *
     * @param  list<string>  $codes
     */
    private static function match(string $language, array $codes): ?string
    {
        if (in_array($language, $codes, true)) {
            return $language;
        }

        foreach ($codes as $code) {
            $same = str_contains($language, '-')
                ? \Locale::canonicalize($code) === \Locale::canonicalize($language)
                : self::primary($code) === self::primary($language);
            if ($same) {
                return $code;
            }
        }

        return null;
    }

    /**
     * A code's language without its region or script: "en" for "en-GB" and
     * for TikTok's "eng-US".
     */
    private static function primary(string $code): string
    {
        return strtolower((string) (\Locale::getPrimaryLanguage($code) ?: strtok($code, '-_')));
    }

    /**
     * The track codes of yt-dlp's `subtitles` or `automatic_captions`.
     *
     * @return list<string>
     */
    private static function codes(mixed $tracks): array
    {
        if (! is_array($tracks)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', array_keys($tracks)), fn (string $code) => preg_match(self::CODE, $code) === 1));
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
            if (preg_match(self::CODE, $language) !== 1) {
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
