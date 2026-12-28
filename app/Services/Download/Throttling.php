<?php

namespace App\Services\Download;

/**
 * Recognising a site that refuses a download for asking too often, from the
 * error message of yt-dlp, gallery-dl or the direct download.
 */
final class Throttling
{
    /**
     * The rate limits are gallery-dl's words: for a limit that is used up, and
     * for the time it waits until it isn't.
     */
    private const PATTERN = '/Too Many Requests|HTTP Error 429|Status: 429|rate limit (?:exceeded|reached|will reset)|\(rate limit\)|rate-limited by YouTube|This content isn(?:\'|’)t available, try again later/i';

    private const FAILED_CAPTIONS = '/unable to download [^:]*(subtitle|caption)/i';

    public static function detected(string $error): bool
    {
        foreach (preg_split('/\R/', $error) ?: [] as $line) {
            // Sites throttle subtitle requests on their own; the video still
            // downloads, or failed for another reason. Only yt-dlp's report of
            // that is left out: a URL can mention captions too.
            if (preg_match(self::PATTERN, $line) && ! preg_match(self::FAILED_CAPTIONS, $line)) {
                return true;
            }
        }

        return false;
    }
}
