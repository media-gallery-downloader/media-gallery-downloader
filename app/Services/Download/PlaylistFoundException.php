<?php

namespace App\Services\Download;

/**
 * The URL is a playlist: its videos are to be downloaded one by one.
 */
class PlaylistFoundException extends \RuntimeException
{
    /**
     * @param  list<string>  $urls  the videos' addresses
     */
    public function __construct(public readonly string $title, public readonly array $urls)
    {
        parent::__construct(sprintf('"%s" is a playlist of %d videos', $title, count($urls)));
    }
}
