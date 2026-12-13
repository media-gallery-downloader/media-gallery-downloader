<?php

namespace App\Support;

/**
 * The image formats mgd keeps, as their contents show them, never as their
 * names claim. A downloaded file's bytes come from a website, so they only
 * reach a decoder named for the format they really are: ImageMagick left to
 * guess would also render PostScript (through Ghostscript), SVG and other
 * formats with far more to exploit.
 */
class ImageType
{
    /**
     * Each kept MIME type and its ImageMagick decoder.
     */
    public const DECODERS = [
        'image/jpeg' => 'jpeg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/bmp' => 'bmp',
    ];

    /**
     * The file's MIME type, read from its contents, if it is a kept format.
     */
    public static function of(string $filePath): ?string
    {
        $mimeType = is_file($filePath) ? mime_content_type($filePath) : false;

        return is_string($mimeType) && isset(self::DECODERS[$mimeType]) ? $mimeType : null;
    }
}
