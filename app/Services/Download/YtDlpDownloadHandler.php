<?php

namespace App\Services\Download;

use App\Models\Media;
use App\Services\Sites\SiteCookieCopy;
use App\Services\Sites\SiteLogin;
use App\Services\Sites\SiteResolver;
use App\Support\CommandSecrets;
use App\Support\Deadline;
use Symfony\Component\Process\Process;

/**
 * Downloads media using yt-dlp for supported platforms
 * (YouTube, Vimeo, Twitter, etc.)
 */
class YtDlpDownloadHandler extends BaseDownloadHandler
{
    private DownloadOptions $options;

    /** The URL whose site settings (cookies, arguments) this run uses, when not its own. */
    private ?string $siteUrl = null;

    public function __construct(private ?YtDlpArguments $arguments = null)
    {
        $this->options = DownloadOptions::none();
    }

    /**
     * The download's own options (one-off yt-dlp arguments), applied on top
     * of the Settings arguments for every yt-dlp command of this download.
     */
    public function withOptions(DownloadOptions $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function getName(): string
    {
        return 'yt-dlp';
    }

    public function canHandle(string $url): bool
    {
        // yt-dlp supports most video platforms, we'll try it first
        // and let it fail gracefully if not supported
        return true;
    }

    public function download(string $url, string $downloadId, ?callable $progressCallback = null): Media
    {
        $tempDir = $this->createTempDirectory('ytdlp');

        try {
            $fetched = $this->fetch($url, $tempDir, $progressCallback);
            $media = $this->storeAndCreateMedia($fetched['file'], $fetched['title'], $url);
            CaptionFiles::store($media, $fetched['captions']);

            return $media;
        } finally {
            $this->cleanupTempDirectory($tempDir);
        }
    }

    /**
     * Run yt-dlp on $url into $tempDir (metadata, then the download) and
     * return the downloaded video, its title and its captions (see
     * YtDlpCaptions::found). Cookies and extra arguments
     * are those of $siteUrl when given: a Reddit post's video is fetched from
     * v.redd.it with the post's site settings.
     *
     * @return array{file: string, title: string, captions: list<DownloadedCaption>}
     */
    public function fetch(string $url, string $tempDir, ?callable $progressCallback = null, ?string $siteUrl = null): array
    {
        $this->siteUrl = $siteUrl;
        $cookies = null;

        try {
            // yt-dlp works on a private copy of the site's cookies (see
            // SiteCookieCopy), written back once both runs are over.
            $cookies = $this->arguments()->copyCookies($this->settingsUrl($url), $tempDir);

            // Get video metadata (this will fail if yt-dlp can't handle the URL)
            $metadata = $this->fetchMetadata($url, $tempDir, $cookies);
            $videoTitle = $metadata['fulltitle'] ?? $metadata['title'];

            $downloadedFile = $this->executeDownload($url, $tempDir, '', $progressCallback, $cookies, $metadata);

            return ['file' => $downloadedFile, 'title' => (string) $videoTitle, 'captions' => YtDlpCaptions::found($downloadedFile)];
        } finally {
            $cookies?->writeBack();
            $this->siteUrl = null;
        }
    }

    /**
     * The URL whose site settings apply to a run on $url.
     */
    private function settingsUrl(string $url): string
    {
        return $this->siteUrl ?? $url;
    }

    /**
     * Fetch video metadata from yt-dlp. Runs in $workingDirectory (the
     * download's temp directory) so anything yt-dlp writes relative to its
     * working directory stays in there.
     *
     * @throws PlaylistFoundException when the URL is a playlist
     */
    protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
    {
        return $this->runMetadata($url, $workingDirectory, $cookies, flat: true)
            // A page with one video, which some sites give as a playlist of
            // one: ask for the video itself.
            ?? $this->runMetadata($url, $workingDirectory, $cookies, flat: false)
            ?? throw new \Exception('Error parsing video metadata');
    }

    /**
     * With $flat, a playlist is only listed. Null when that gave no more than
     * the address of a video.
     *
     * @return array<string, mixed>|null
     */
    private function runMetadata(string $url, ?string $workingDirectory, ?SiteCookieCopy $cookies, bool $flat): ?array
    {
        $command = $this->buildMetadataCommand($url, $cookies, $flat);
        $metadataProcess = $this->process($command, $workingDirectory);
        $metadataProcess->setTimeout(app(Deadline::class)->cap((float) config('mgd.timeouts.metadata', 120)));
        CommandSecrets::run($metadataProcess, $command);

        if (! $metadataProcess->isSuccessful()) {
            throw new \Exception(CommandSecrets::redact($this->parseError($metadataProcess->getErrorOutput(), self::noCookiesHint($this->settingsUrl($url), $cookies), $this->settingsUrl($url)), $command));
        }

        $playlist = YtDlpPlaylist::from($metadataProcess->getOutput(), $url);
        if ($playlist !== null) {
            throw $playlist;
        }

        $metadata = json_decode($metadataProcess->getOutput(), true);
        if (YtDlpPlaylist::isEntry($metadata)) {
            return null;
        }

        if (json_last_error() !== JSON_ERROR_NONE || ! isset($metadata['title'])) {
            throw new \Exception('Error parsing video metadata');
        }

        return $metadata;
    }

    /**
     * The process that runs $command.
     *
     * @param  list<string>  $command
     */
    protected function process(array $command, ?string $workingDirectory): Process
    {
        return new Process($command, $workingDirectory);
    }

    /**
     * Build the yt-dlp metadata command. It is the first request to the site,
     * so it gets the same cookies and extra arguments as the download:
     * options such as impersonation, a proxy, headers or the IP family can
     * decide whether the site can be reached at all.
     *
     * @return list<string>
     */
    protected function buildMetadataCommand(string $url, ?SiteCookieCopy $cookies = null, bool $flat = true): array
    {
        return [
            'yt-dlp',
            '--no-playlist',
            // No --no-warnings: yt-dlp only warns when the site's cookies have
            // expired (see YtDlpOutput::expiredCookiesHint).
            '--dump-json',
            ...($flat ? ['--flat-playlist'] : []),
            ...self::cookieArguments($cookies),
            // Extra arguments go last, right before "--" (which stops the
            // URL from ever being read as an option) and the URL.
            ...$this->arguments()->extraArguments($this->settingsUrl($url), $this->options),
            '--',
            $url,
        ];
    }

    /**
     * Execute the download command
     */
    protected function executeDownload(
        string $url,
        string $tempDir,
        string $downloadId,
        ?callable $progressCallback,
        ?SiteCookieCopy $cookies = null,
        array $metadata = [],
    ): string {
        $outputTemplate = $tempDir.'/%(title)s.%(ext)s';
        $command = $this->buildDownloadCommand($url, $outputTemplate, $cookies, $metadata);

        // Run in the temp directory so nothing lands in the app's working directory.
        $process = $this->process($command, $tempDir);
        $process->setTimeout(app(Deadline::class)->cap((float) config('mgd.timeouts.download', 600)));

        CommandSecrets::run($process, $command, function ($type, $buffer) use ($progressCallback) {
            if ($type === Process::OUT && $progressCallback) {
                if (preg_match('/\[download\]\s+(\d+(?:\.\d+)?)%/', $buffer, $matches)) {
                    $percent = (float) $matches[1];
                    $progressCallback($percent);
                }
            }
        });

        if (! $process->isSuccessful()) {
            throw new \Exception(CommandSecrets::redact($this->parseError($process->getErrorOutput(), self::noCookiesHint($this->settingsUrl($url), $cookies), $this->settingsUrl($url)), $command));
        }

        YtDlpCaptions::logFailures($process->getErrorOutput(), $url, $command);

        $files = glob($tempDir.'/*');
        if (empty($files)) {
            throw new \Exception('No files were downloaded');
        }

        $downloadedFile = $this->findVideoFile($files);
        if (! $downloadedFile) {
            $foundFiles = implode(', ', array_map('basename', $files));
            throw new \Exception('yt-dlp did not download a video file. Found: '.$foundFiles);
        }

        return $downloadedFile;
    }

    /**
     * Build the yt-dlp download command. $metadata is yt-dlp's metadata for
     * the video, which the captions to ask for are chosen from.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function buildDownloadCommand(string $url, string $outputTemplate, ?SiteCookieCopy $cookies = null, array $metadata = []): array
    {
        $preferredFormat = config(
            'mgd.video_quality.format_selector',
            'bestvideo[height<=1080]+bestaudio/best[height<=1080]/bestvideo[height<=720]+bestaudio/best[height<=720]/best'
        );

        // No --no-warnings: the captions yt-dlp could not download are only
        // reported as warnings (see YtDlpCaptions).
        $command = [
            'yt-dlp',
            '--no-playlist',
            '--merge-output-format',
            config('mgd.video_quality.format', 'mp4'),
            '-f',
            $preferredFormat,
            '-o',
            $outputTemplate,
        ];

        // Add cookie arguments
        $command = array_merge($command, self::cookieArguments($cookies));

        $command = array_merge($command, YtDlpCaptions::arguments(dirname($outputTemplate), $metadata));

        // Extra arguments go last, right before "--" (which stops the URL
        // from ever being read as an option) and the URL: they can override
        // the defaults above, and nothing the app adds comes after them.
        $command = array_merge($command, $this->arguments()->extraArguments($this->settingsUrl($url), $this->options));

        $command[] = '--';
        $command[] = $url;

        return $command;
    }

    /**
     * For login errors from a run without cookies: says whether no site covers
     * the URL yet or its site has no cookies. Empty when cookies were used.
     */
    private static function noCookiesHint(string $url, ?SiteCookieCopy $cookies): string
    {
        if ($cookies !== null) {
            return '';
        }

        $site = app(SiteResolver::class)->forUrl($url);
        if ($site !== null) {
            return " The {$site->name} site in Settings → Sites has no cookies yet.";
        }

        $host = parse_url($url, PHP_URL_HOST);

        return $host ? " No site in Settings → Sites covers {$host} yet." : '';
    }

    /**
     * @return list<string>
     */
    private static function cookieArguments(?SiteCookieCopy $cookies): array
    {
        return $cookies !== null ? ['--cookies', $cookies->path] : [];
    }

    protected function arguments(): YtDlpArguments
    {
        return $this->arguments ??= app(YtDlpArguments::class);
    }

    /**
     * Parse error output for user-friendly messages. $settingsUrl is the URL
     * whose site supplied the run's cookies.
     */
    protected function parseError(string $errorOutput, string $noCookiesHint = '', string $settingsUrl = ''): string
    {
        $errorOutput = YtDlpOutput::withoutCookieLines($errorOutput);
        $expiredCookies = YtDlpOutput::expiredCookiesHint($errorOutput, $settingsUrl);
        $errorOutput = YtDlpOutput::withoutWarnings($errorOutput);

        if ($expiredCookies !== null) {
            $errors = trim($errorOutput);

            return $errors === '' ? $expiredCookies : "{$expiredCookies} yt-dlp error: {$errors}";
        }

        $expiredLogin = SiteLogin::expiredHint($settingsUrl);
        if ($expiredLogin !== null) {
            $error = 'yt-dlp error: '.(trim($errorOutput) ?: 'URL not supported');

            // The first words are what lists show. A video that is gone, say,
            // would not come back with a login.
            return preg_match('/--cookies|sign in|log ?in\b|authentication|HTTP Error 40[13]/i', $error)
                ? "{$expiredLogin} {$error}"
                : $error.(preg_match('/[.!?]$/', $error) ? ' ' : '. ').$expiredLogin;
        }

        if (str_contains($errorOutput, 'Sign in to confirm your age')) {
            return 'This video is age-restricted. Add cookies from a logged-in YouTube account to the YouTube site in Settings → Sites.'.$noCookiesHint;
        }

        // yt-dlp says "Your IP address is unable to access the Reddit API"
        // whenever a reddit_session cookie was sent and Reddit still refused
        // the request. That is rarely about the IP address: Reddit also
        // refuses yt-dlp's own connection unless it impersonates a browser.
        if (str_contains($errorOutput, 'unable to access the Reddit API')) {
            return 'Reddit refused the request even with the Reddit site\'s cookies. Add --impersonate firefox to the Reddit site\'s arguments in Settings → Sites: Reddit now needs a browser-like connection as well as cookies. If that\'s already there, re-export fresh Reddit cookies; if that doesn\'t help either, a yt-dlp update is needed (Settings → Maintenance → yt-dlp update → Run Now).';
        }

        // Sites that need an authenticated session: cookies from a logged-in
        // browser, added to the site in Settings → Sites. Reddit also needs
        // browser impersonation, so name both at once.
        if (str_contains($errorOutput, 'authentication is required') || str_contains($errorOutput, 'Account authentication')) {
            if (stripos($errorOutput, '[reddit]') !== false) {
                return 'Reddit needs a logged-in account and a browser-like connection: in Settings → Sites, give the Reddit site cookies from a logged-in Reddit account and add --impersonate firefox to its arguments.'.$noCookiesHint;
            }

            return 'This site requires you to be logged in. Add this site\'s cookies in Settings → Sites.'.$noCookiesHint;
        }

        return 'yt-dlp error: '.($errorOutput ?: 'URL not supported');
    }
}
