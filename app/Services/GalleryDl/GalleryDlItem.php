<?php

namespace App\Services\GalleryDl;

use App\Helpers\MimeTypeHelper;

/**
 * One image or video file of a gallery post, as gallery-dl listed it. The
 * file's URL is its identity (see key()); index is its 1-based place among
 * the post's media files; sourceUrl is the page gallery-dl listed it from
 * (the post, or a post it links to), which is where it is downloaded from.
 */
final class GalleryDlItem
{
    private const YTDL_PREFIX = 'ytdl:';

    public function __construct(
        public readonly string $category,
        public readonly string $url,
        public readonly string $extension,
        public readonly ?string $mimeType,
        public readonly int $index,
        public readonly bool $matchByPath = false,
        public readonly string $sourceUrl = '',
    ) {}

    /**
     * This item at another place in the post (a linked post's items are
     * numbered on from the post's own).
     */
    public function withIndex(int $index): self
    {
        return new self($this->category, $this->url, $this->extension, $this->mimeType, $index, $this->matchByPath, $this->sourceUrl);
    }

    /**
     * What tells a file's URL apart from the post's other files. When every
     * file the post listed has its own path ($byPath), that is the path:
     * without scheme, host, query string and fragment, so a URL signed anew
     * or served from another CDN host on a later run is still the same file.
     * Otherwise, or when the URL has no path, the whole URL.
     *
     * GalleryDl::urlKeyExpression() is the same rule in Python, for
     * gallery-dl; the two must stay alike.
     */
    public static function key(string $url, bool $byPath): string
    {
        if (! $byPath) {
            return $url;
        }

        $address = explode('?', explode('#', $url, 2)[0], 2)[0];
        $afterScheme = str_contains($address, '://') ? explode('://', $address, 2)[1] : $address;
        $path = explode('/', $afterScheme, 2)[1] ?? '';

        return $path !== '' ? $path : $url;
    }

    /**
     * gallery-dl hands some videos (e.g. Reddit's) to yt-dlp with a "ytdl:" URL.
     */
    public function needsYtDlp(): bool
    {
        return str_starts_with($this->url, self::YTDL_PREFIX);
    }

    public function fileUrl(): string
    {
        return $this->needsYtDlp() ? substr($this->url, strlen(self::YTDL_PREFIX)) : $this->url;
    }

    public function isVideo(): bool
    {
        return $this->needsYtDlp() || str_starts_with((string) $this->mimeType, 'video/');
    }

    public function isImage(): bool
    {
        return ! $this->needsYtDlp() && str_starts_with((string) $this->mimeType, 'image/');
    }

    /**
     * The MIME type for a listed file: from its extension, else the one the
     * site reported.
     *
     * @param  array<string, mixed>  $kwdict
     */
    public static function mimeTypeFor(string $extension, array $kwdict): ?string
    {
        $fromExtension = $extension !== '' ? MimeTypeHelper::getMimeTypeFromExtension($extension) : '';

        if ($fromExtension !== '') {
            return $fromExtension;
        }

        return is_string($kwdict['mime_type'] ?? null) ? $kwdict['mime_type'] : null;
    }
}
