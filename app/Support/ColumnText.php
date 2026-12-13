<?php

namespace App\Support;

/**
 * Text cut to fit a database column. A string column holds 255 characters
 * (MySQL counts characters, not bytes); a longer value would be refused.
 */
final class ColumnText
{
    public const STRING = 255;

    /**
     * The value itself when it fits, else its start and an ellipsis, so the
     * cut is visible.
     */
    public static function fit(string $value, int $max = self::STRING): string
    {
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $max - 1)).'…';
    }
}
