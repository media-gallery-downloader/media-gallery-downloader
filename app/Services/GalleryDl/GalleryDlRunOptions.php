<?php

namespace App\Services\GalleryDl;

/**
 * Per-run gallery-dl options: the site's cookie copy and the network options
 * taken from the yt-dlp arguments.
 */
final class GalleryDlRunOptions
{
    public function __construct(
        public readonly ?string $cookiesPath = null,
        public readonly ?string $proxy = null,
        public readonly ?string $sourceAddress = null,
        public readonly ?int $rateLimit = null,
    ) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * @param  array{proxy?: ?string, source_address?: ?string, ratelimit?: ?int}  $network  from YtDlpArguments::networkOptions()
     */
    public static function fromNetwork(array $network, ?string $cookiesPath): self
    {
        return new self(
            cookiesPath: $cookiesPath,
            proxy: $network['proxy'] ?? null,
            sourceAddress: $network['source_address'] ?? null,
            rateLimit: $network['ratelimit'] ?? null,
        );
    }

    /**
     * @return list<string>
     */
    public function toArguments(): array
    {
        $arguments = [];

        if ($this->cookiesPath !== null) {
            array_push($arguments, '--cookies', $this->cookiesPath);
        }

        if ($this->proxy !== null) {
            array_push($arguments, '--proxy', $this->proxy);
        }

        // yt-dlp's -4/-6 are stored as source addresses 0.0.0.0 and ::.
        match ($this->sourceAddress) {
            null => null,
            '0.0.0.0' => $arguments[] = '-4',
            '::' => $arguments[] = '-6',
            default => array_push($arguments, '--source-address', $this->sourceAddress),
        };

        if ($this->rateLimit !== null) {
            array_push($arguments, '--limit-rate', (string) $this->rateLimit);
        }

        return $arguments;
    }
}
