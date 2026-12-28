<?php

namespace App\Support;

/**
 * An address as a list shows it: without the start that most of them share,
 * so that a narrow screen has room for the part that tells them apart.
 */
final class ShortUrl
{
    public static function from(string $url): string
    {
        return (string) preg_replace('#^https?://(www\.)?#i', '', $url);
    }
}
