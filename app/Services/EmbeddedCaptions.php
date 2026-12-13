<?php

namespace App\Services;

use App\Models\CaptionSource;
use App\Services\Download\DownloadedCaption;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * The caption tracks embedded in a video file, copied out to WebVTT files:
 * the only captions the browser player can show.
 */
final class EmbeddedCaptions
{
    /**
     * Subtitle codecs that hold text, which ffmpeg can turn into WebVTT.
     * Every other one (DVD, Blu-ray and DVB bitmaps) is left alone.
     */
    private const TEXT_CODECS = ['mov_text', 'subrip', 'webvtt', 'ass', 'ssa', 'text'];

    /**
     * ISO 639-2 bibliographic codes, which Matroska files often use, and
     * their terminology codes, which intl knows ("ger" is "deu", so "de").
     */
    private const BIBLIOGRAPHIC = [
        'alb' => 'sqi', 'arm' => 'hye', 'baq' => 'eus', 'bur' => 'mya', 'chi' => 'zho',
        'cze' => 'ces', 'dut' => 'nld', 'fre' => 'fra', 'geo' => 'kat', 'ger' => 'deu',
        'gre' => 'ell', 'ice' => 'isl', 'mac' => 'mkd', 'mao' => 'mri', 'may' => 'msa',
        'per' => 'fas', 'rum' => 'ron', 'slo' => 'slk', 'tib' => 'bod', 'wel' => 'cym',
    ];

    /**
     * Names muxers give a track that has none of its own.
     */
    private const GENERIC_NAMES = '/handler$|^Core Media Text$/i';

    /**
     * Copy each of $videoFile's text caption tracks (see tracks()) to a
     * WebVTT file in $directory. A track ffmpeg can't convert is logged and
     * left out.
     *
     * @return list<DownloadedCaption>
     */
    public static function extract(string $videoFile, string $directory): array
    {
        $captions = [];

        foreach (self::tracks(self::probe($videoFile)) as $track) {
            $file = $directory.'/'.$track['index'].'.vtt';
            $process = new Process([
                'ffmpeg', '-nostdin', '-v', 'error', '-y',
                '-i', $videoFile,
                '-map', '0:'.$track['index'],
                '-c:s', 'webvtt',
                $file,
            ]);
            $process->setTimeout(300);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($file)) {
                Log::warning('A caption track could not be copied out of a video', [
                    'file' => $videoFile,
                    'track' => $track['index'],
                    'error' => trim($process->getErrorOutput()),
                ]);

                continue;
            }

            $captions[] = new DownloadedCaption($file, $track['language'], $track['label'], CaptionSource::Embedded);
        }

        return $captions;
    }

    /**
     * The text caption tracks among ffprobe's $probe streams, one per
     * language: the first that isn't forced (a forced track only covers
     * the parts in another language), or else the first. The language is
     * the track's tag as a short code ("eng" is "en"), "und" when it has
     * none; the label is the track's title, when it has one.
     *
     * @param  array<string, mixed>  $probe
     * @return list<array{index: int, language: string, label: ?string}>
     */
    public static function tracks(array $probe): array
    {
        $byLanguage = [];

        foreach (is_array($probe['streams'] ?? null) ? $probe['streams'] : [] as $stream) {
            if (! is_array($stream) || ! in_array($stream['codec_name'] ?? null, self::TEXT_CODECS, true) || ! is_int($stream['index'] ?? null)) {
                continue;
            }

            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $language = self::language($tags['language'] ?? null);
            $forced = (bool) ($stream['disposition']['forced'] ?? false);

            if (isset($byLanguage[$language]) && ($forced || ! $byLanguage[$language]['forced'])) {
                continue;
            }

            $byLanguage[$language] = [
                'track' => ['index' => $stream['index'], 'language' => $language, 'label' => self::label($tags)],
                'forced' => $forced,
            ];
        }

        $tracks = array_column($byLanguage, 'track');
        usort($tracks, fn (array $a, array $b) => $a['index'] <=> $b['index']);

        return $tracks;
    }

    /**
     * ffprobe's subtitle streams in $videoFile; empty when it can't read it.
     *
     * @return array<string, mixed>
     */
    private static function probe(string $videoFile): array
    {
        $process = new Process([
            'ffprobe', '-v', 'error',
            '-select_streams', 's',
            '-show_entries', 'stream=index,codec_name:stream_disposition=forced:stream_tags=language,title,handler_name',
            '-of', 'json',
            $videoFile,
        ]);
        $process->setTimeout(60);
        $process->run();

        $probe = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;

        return is_array($probe) ? $probe : [];
    }

    /**
     * A track's language tag as a short code: "eng" and "ger" are "en" and
     * "de". "und" when it has none.
     */
    private static function language(mixed $tag): string
    {
        if (! is_string($tag) || preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $tag) !== 1) {
            return 'und';
        }

        $code = str_replace('_', '-', (string) \Locale::canonicalize(self::BIBLIOGRAPHIC[strtolower($tag)] ?? $tag));

        return $code !== '' ? $code : 'und';
    }

    /**
     * The track's title: Matroska's "title", or the handler name MP4 files
     * keep it in, unless that is a muxer's name for an unnamed track.
     *
     * @param  array<mixed>  $tags
     */
    private static function label(array $tags): ?string
    {
        foreach ([$tags['title'] ?? null, $tags['handler_name'] ?? null] as $name) {
            if (is_string($name) && trim($name) !== '' && preg_match(self::GENERIC_NAMES, trim($name)) !== 1) {
                return trim($name);
            }
        }

        return null;
    }
}
