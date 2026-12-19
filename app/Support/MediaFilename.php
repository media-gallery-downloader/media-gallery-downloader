<?php

namespace App\Support;

use App\Helpers\MimeTypeHelper;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Builds human-readable, filesystem- and URL-safe media filenames of the form
 * `<sanitized-title>-<unix-seconds>.<ext>` and the public URLs that serve them.
 *
 * Single source of truth for the naming rules used by every ingestion path and
 * by the `media:rename-files` migration command.
 */
class MediaFilename
{
    /** Linux NAME_MAX. Filenames must not exceed this many bytes. */
    public const MAX_BYTES = 255;

    /**
     * Clean a title into a safe filename fragment: strip path separators,
     * Windows-reserved characters and control characters; collapse whitespace;
     * trim surrounding spaces/dots. Unicode letters, digits and emoji are kept.
     */
    public static function sanitizeTitle(string $title): string
    {
        // Path separators, Windows-reserved chars, and ASCII control chars -> space.
        $title = preg_replace('#[/\\\\:*?"<>|\x00-\x1F\x7F]#u', ' ', $title) ?? '';
        // Remove any remaining Unicode control/format characters (e.g. the
        // zero-width joiner inside emoji like 🏃‍♀️). League Flysystem rejects
        // paths matching \p{C}, so these must never survive into a filename.
        $title = preg_replace('#\p{C}#u', '', $title) ?? '';
        // Collapse any run of whitespace to a single space.
        $title = preg_replace('/\s+/u', ' ', $title) ?? '';
        // Windows strips trailing dots/spaces; trim both ends of either.
        $title = trim($title, ' .');

        return $title === '' ? 'video' : $title;
    }

    /**
     * The extension a file may keep in the library: its own when that is a
     * video's or a kept image format's, else the one of its MIME type. A
     * website can name a file "clip.php", and the web server that serves the
     * library runs those.
     */
    public static function extensionFor(string $filePath, string $mimeType): string
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $extensionType = MimeTypeHelper::getMimeTypeFromExtension($extension);

        return str_starts_with($extensionType, 'video/') || isset(ImageType::DECODERS[$extensionType])
            ? $extension
            : MimeTypeHelper::getExtensionFromMimeType($mimeType);
    }

    /**
     * Build `<title>-<timestamp>.<ext>`, capping the total at MAX_BYTES bytes
     * without splitting a multibyte character.
     *
     * The result is one path segment whatever the input: the title loses its
     * separators and the extension keeps only letters and digits.
     *
     * @psalm-taint-escape file
     */
    public static function build(string $title, int $timestamp, string $extension): string
    {
        $title = self::sanitizeTitle($title);
        $suffix = self::suffix($timestamp, $extension);

        $title = self::capToBytes($title, self::MAX_BYTES - strlen($suffix));

        return $title.$suffix;
    }

    /**
     * Build a filename that does not already exist in `$directory` on `$disk`,
     * appending `-2`, `-3`, … (re-capped to MAX_BYTES) on collision. Like
     * build(), the result is one path segment.
     *
     * @psalm-taint-escape file
     */
    public static function generate(
        string $title,
        int $timestamp,
        string $extension,
        string $disk = 'public',
        string $directory = 'media'
    ): string {
        $base = self::build($title, $timestamp, $extension);
        $disposable = Storage::disk($disk);

        if (! $disposable->exists($directory.'/'.$base)) {
            return $base;
        }

        $extPart = self::extPart($extension);
        $stem = ($extPart !== '' && str_ends_with($base, $extPart))
            ? substr($base, 0, -strlen($extPart))
            : $base;

        for ($n = 2; $n <= 1000; $n++) {
            $numSuffix = '-'.$n;
            $cappedStem = self::capToBytes($stem, self::MAX_BYTES - strlen($numSuffix) - strlen($extPart));
            $candidate = $cappedStem.$numSuffix.$extPart;

            if (! $disposable->exists($directory.'/'.$candidate)) {
                return $candidate;
            }
        }

        // Pathological fallback: guaranteed-unique short suffix.
        return $stem.'-'.substr(Str::uuid()->toString(), 0, 8).$extPart;
    }

    /**
     * The thumbnail filename for a given video filename: `<base>_thumb.jpg`.
     */
    public static function thumbnailName(string $videoFileName): string
    {
        return pathinfo($videoFileName, PATHINFO_FILENAME).'_thumb.jpg';
    }

    /**
     * The filename of a caption track of a video: `<base>.<language>.vtt`,
     * beside the video. The base's title is shortened when needed so the
     * name fits MAX_BYTES, and the language keeps only letters, digits, "-" and "_",
     * so the result is one path segment.
     *
     * @psalm-taint-escape file
     */
    public static function captionName(string $videoFileName, string $language): string
    {
        $suffix = '.'.preg_replace('/[^A-Za-z0-9_-]/', '', $language).'.vtt';
        $base = pathinfo($videoFileName, PATHINFO_FILENAME);

        // Shorten the title, never the "-<timestamp>" (and "-2", …) after
        // it: that's what keeps videos of the same title apart.
        preg_match('/-\d+(?:-\d+)?$/', $base, $match);
        $tail = $match[0] ?? '';

        return self::capToBytes(substr($base, 0, strlen($base) - strlen($tail)), self::MAX_BYTES - strlen($suffix) - strlen($tail)).$tail.$suffix;
    }

    /**
     * Public URL for a stored path, with each path segment URL-encoded so that
     * spaces and special characters are safe in `src`/`href` attributes. The
     * underlying `path`/`file_name` stay raw for filesystem operations.
     */
    public static function urlFor(string $path): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));

        return Storage::url($encoded);
    }

    private static function suffix(int $timestamp, string $extension): string
    {
        return '-'.$timestamp.self::extPart($extension);
    }

    /**
     * The extension as it goes into a path, dot included; '' for none.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     * @psalm-taint-escape url_scheme
     */
    public static function extPart(string $extension): string
    {
        // Letters and digits only, which every media extension is: no dot,
        // separator or control character gets into the name this way.
        $ext = (string) preg_replace('/[^a-z0-9]/', '', strtolower($extension));

        return $ext !== '' ? '.'.$ext : '';
    }

    private static function capToBytes(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return 'video';
        }

        if (strlen($value) > $maxBytes) {
            $value = rtrim(mb_strcut($value, 0, $maxBytes, 'UTF-8'), ' .');
        }

        return $value === '' ? 'video' : $value;
    }
}
