<?php

namespace App\Services\Download;

use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\GalleryDl\GalleryDlUnsupportedUrlException;
use App\Services\Sites\SiteLogin;
use App\Services\Sites\SiteResolver;

/**
 * Gives a gallery-dl run the same site settings a yt-dlp run gets: the
 * matching site's cookies (copied into the run's directory and written back
 * afterwards, as gallery-dl may refresh them) and the network options from the
 * yt-dlp arguments.
 */
class GallerySiteSettings
{
    public function __construct(private readonly YtDlpArguments $arguments) {}

    /**
     * @template T
     *
     * @param  callable(GalleryDlRunOptions): T  $run
     * @return T
     *
     * @throws InvalidYtDlpArgumentsException
     * @throws GalleryDlException whatever gallery-dl error $run lets through
     */
    public function apply(string $url, DownloadOptions $options, string $directory, callable $run): mixed
    {
        $network = $this->arguments->networkOptions($url, $options);
        $cookies = $this->arguments->copyCookies($url, $directory);

        try {
            return $run(GalleryDlRunOptions::fromNetwork($network, $cookies?->path));
        } catch (GalleryDlException $e) {
            // An unsupported URL isn't a failure: it goes on to yt-dlp.
            if ($e instanceof GalleryDlUnsupportedUrlException) {
                throw $e;
            }

            $hint = match (true) {
                $cookies === null => self::noCookiesHint($url),
                self::isRefusal($e->getMessage()) => SiteLogin::refusedHint($url),
                default => SiteLogin::expiredHint($url),
            };
            if ($hint === null) {
                throw $e;
            }

            throw new GalleryDlException(trim($e->getMessage().' '.$hint), 0, $e);
        } finally {
            $cookies?->writeBack();
        }
    }

    /**
     * Whether $error reads like the site refusing someone who isn't logged
     * in: Reddit's block page, HTTP 401 and 403, and gallery-dl's own errors
     * about a missing login. A bot check is a 403 too, but no login helps.
     */
    private static function isRefusal(string $error): bool
    {
        // An address in the error can hold any of these words.
        $error = (string) preg_replace('#https?://\S+#i', '', $error);

        return preg_match('/network security|\b40[13]\b|log ?in\b|credentials|privileges|authenticat/i', $error) === 1
            && ! preg_match('/challenge|captcha/i', $error);
    }

    /**
     * For a failed run without cookies: the site may need a login, so say
     * whether its site has no cookies yet or no site covers the URL.
     */
    private static function noCookiesHint(string $url): ?string
    {
        $site = app(SiteResolver::class)->forUrl($url);

        if ($site !== null) {
            return "The {$site->name} site in Settings → Sites has no cookies yet: if the site needs a login, add cookies from a logged-in browser there.";
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? "No site in Settings → Sites covers {$host} yet: if the site needs a login, add one with cookies from a logged-in browser." : null;
    }
}
