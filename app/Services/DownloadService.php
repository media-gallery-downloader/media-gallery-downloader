<?php

namespace App\Services;

use App\Models\FailedDownload;
use App\Services\Download\DownloadOptions;
use App\Services\Line\DownloadLine;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class DownloadService
{
    /**
     * Put a URL in the download line and start what is due. $options (the
     * one-off yt-dlp arguments) are kept on the queue item, so retrying it
     * asks for the same.
     *
     * @param  list<string>  $tags  for what it saves
     */
    public function downloadFromUrl(string $url, string $downloadId, ?DownloadOptions $options = null, int $priority = DownloadLine::PRIORITY_USER, array $tags = []): void
    {
        Log::info('Adding download to queue', [
            'url' => $url,
            'downloadId' => $downloadId,
        ]);

        $line = app(DownloadLine::class);
        $line->add($downloadId, $url, $options ?? DownloadOptions::none(), $priority, tags: $tags);
        $line->start();
    }

    /**
     * Put a list of URLs in the download line as one group and start what is
     * due. $options apply to each of them.
     *
     * @param  list<string>  $urls
     * @return int how many were added: those in line already are not
     */
    public function downloadList(string $name, array $urls, ?DownloadOptions $options = null): int
    {
        $line = app(DownloadLine::class);
        $added = $line->addGroup($name, $urls, $options ?? DownloadOptions::none());
        $line->start();

        return $added;
    }

    /**
     * Queue a failed download again with the options it was started with. An
     * automatic retry waits behind the links the user adds. One that still
     * shows in its group is retried there.
     */
    public function retryFailed(FailedDownload $failed, bool $automatic = false): void
    {
        $priority = $automatic ? DownloadLine::PRIORITY_BACKGROUND : DownloadLine::PRIORITY_USER;

        if (app(DownloadLine::class)->retryInGroup($failed->url, $priority)) {
            return;
        }

        $this->downloadFromUrl($failed->url, uniqid('retry_'), $failed->downloadOptions(), $priority, $failed->tags ?? []);
    }

    /**
     * Validate if a URL can be downloaded
     */
    public function validateUrl(string $url): bool
    {
        // Basic URL validation
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        // Check if it's a supported scheme
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! in_array($scheme, ['http', 'https'])) {
            return false;
        }

        return true;
    }

    /**
     * Check if yt-dlp supports this URL (without downloading)
     */
    public function canUseYtdlp(string $url): bool
    {
        try {
            $process = new Process([
                'yt-dlp',
                '--simulate',
                '--quiet',
                $url,
            ]);

            $process->setTimeout(10); // Short timeout for validation
            $process->run();

            return $process->isSuccessful();
        } catch (\Exception $e) {
            Log::debug('yt-dlp validation failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Get estimated download method for a URL
     */
    public function getDownloadMethod(string $url): string
    {
        if ($this->canUseYtdlp($url)) {
            return 'yt-dlp';
        }

        return 'direct';
    }
}
