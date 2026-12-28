<?php

namespace App\Services\Download;

use App\Services\GalleryDl\GalleryRefusedException;
use App\Support\LinkKey;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reads yt-dlp's flat listing: one JSON object per line, each an entry of the
 * playlist. A video by itself is one object, and no entry.
 */
final class YtDlpPlaylist
{
    public const CHANNEL = 'This is a YouTube channel; mgd downloads single videos and playlists.';

    /** YouTube's names for the videos of a playlist that are gone. */
    private const GONE = ['[Private video]', '[Deleted video]'];

    /**
     * The playlist $output lists, or null when it is a video. A page some
     * site gives as a playlist of one is a video, too.
     *
     * @throws GalleryRefusedException when it lists channels or playlists, not videos
     */
    public static function from(string $output, string $url): ?PlaylistFoundException
    {
        $entries = array_values(array_filter(
            array_map(fn (string $line): mixed => json_decode($line, true), preg_split('/\R/', trim($output)) ?: []),
            is_array(...),
        ));

        if (count($entries) < 2 && ! (LinkKey::isYouTubePlaylist($url) && self::isEntry($entries[0] ?? null))) {
            return null;
        }

        // Not every address of a channel shows that it is one.
        if (LinkKey::onYouTube($url) && str_starts_with((string) ($entries[0]['playlist_id'] ?? ''), 'UC')) {
            throw new GalleryRefusedException(self::CHANNEL);
        }

        $videos = array_filter($entries, fn (array $entry): bool => ! in_array($entry['title'] ?? null, self::GONE, true));
        $urls = array_values(array_unique(array_filter(
            array_map(self::address(...), $videos),
            // The page's own address is what a site gives for videos that have
            // none of their own: they would lead back here.
            fn (?string $address): bool => $address !== null
                && LinkKey::of($address) !== LinkKey::of($url)
                && ! LinkKey::isYouTubeChannel($address)
                && ! LinkKey::isYouTubePlaylist($address),
        )));

        if ($urls === []) {
            throw new GalleryRefusedException('This page holds several videos, but none that can be downloaded by itself.');
        }

        $lost = count(array_filter($videos, fn (array $entry): bool => LinkKey::of(self::address($entry) ?? $url) === LinkKey::of($url)));
        if ($lost > 0) {
            Log::warning('A page holds videos that have no address of their own; they are left out', ['url' => $url, 'videos' => $lost]);
        }

        $name = $entries[0]['playlist_title'] ?? $entries[0]['playlist'] ?? null;
        $title = trim((string) preg_replace('/\s+/u', ' ', is_string($name) ? $name : ''));

        return new PlaylistFoundException($title === '' ? (string) parse_url($url, PHP_URL_HOST) : Str::limit($title, 100, '…'), $urls);
    }

    /**
     * Whether $metadata only points to a video, as the entries of a flat
     * listing do.
     */
    public static function isEntry(mixed $metadata): bool
    {
        return is_array($metadata) && in_array($metadata['_type'] ?? null, ['url', 'url_transparent'], true);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function address(array $entry): ?string
    {
        foreach (['webpage_url', 'original_url', 'url'] as $key) {
            if (is_string($entry[$key] ?? null) && preg_match('#^https?://#i', $entry[$key])) {
                return $entry[$key];
            }
        }

        return null;
    }
}
