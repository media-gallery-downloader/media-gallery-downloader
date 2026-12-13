<?php

namespace App\Services\Download;

use App\Services\Sites\SiteResolver;

/**
 * Making yt-dlp's error output safe to show and log.
 */
final class YtDlpOutput
{
    /**
     * yt-dlp quotes a cookie line it cannot load, value included. Those lines
     * never reach messages, the Logs page or the log files: a skipped line is
     * dropped, and an unreadable cookie file becomes a hint.
     */
    public static function withoutCookieLines(string $output): string
    {
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            if (str_contains($line, 'skipping cookie file entry')) {
                continue;
            }

            $lines[] = str_contains($line, 'invalid Netscape format cookies file')
                ? 'ERROR: yt-dlp could not read this site\'s stored cookies; paste them again in Settings → Sites.'
                : $line;
        }

        return implode("\n", $lines);
    }

    /**
     * When a site stops accepting the login cookies it was given, yt-dlp only
     * warns and carries on without a login, so a run that then fails most
     * likely failed because of it. The hint names the site in Settings →
     * Sites that holds the cookies for $url, or the platform yt-dlp named
     * when no site covers it. Null when yt-dlp gave no such warning.
     */
    public static function expiredCookiesHint(string $output, string $url): ?string
    {
        if (! preg_match('/^WARNING: .*?The provided (\S+) account cookies are no longer valid/m', $output, $match)) {
            return null;
        }

        $site = app(SiteResolver::class)->forUrl($url);

        return $site !== null
            ? "The {$site->name} site's cookies have expired. Paste fresh cookies from a logged-in browser into the {$site->name} site in Settings → Sites."
            : "The {$match[1]} cookies have expired. Paste fresh cookies from a logged-in browser into the site for this URL in Settings → Sites.";
    }

    /**
     * $output without yt-dlp's warning lines. A failed run's message keeps
     * to its errors: the runs print warnings so that YtDlpCaptions can log
     * the captions that failed and expiredCookiesHint can spot expired
     * cookies.
     */
    public static function withoutWarnings(string $output): string
    {
        $lines = array_filter(
            preg_split('/\r\n|\r|\n/', $output) ?: [],
            fn (string $line) => ! str_starts_with($line, 'WARNING:'),
        );

        return implode("\n", $lines);
    }
}
