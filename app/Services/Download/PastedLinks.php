<?php

namespace App\Services\Download;

use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\Line\LaneResolver;
use App\Support\LinkKey;

/**
 * What was pasted into the URL field: one link per line, checked against each
 * other, the library and the download line. A line that is no link is left
 * out, not searched for one.
 */
final class PastedLinks
{
    /**
     * @param  list<string>  $new  the links to download, in the order they were pasted
     * @param  int  $links  how many different links there are
     * @param  int  $repeated  how many lines only repeat a link
     * @param  int  $owned  how many links the library holds
     * @param  int  $waiting  how many links are in line
     * @param  list<string>  $ignored  the lines that are no links
     */
    private function __construct(
        public readonly array $new,
        public readonly int $links,
        public readonly int $repeated,
        public readonly int $owned,
        public readonly int $waiting,
        public readonly array $ignored,
        public readonly ?string $first,
    ) {}

    public static function check(string $text): self
    {
        $links = $ignored = [];
        $lines = 0;

        foreach (preg_split('/\R/u', mb_scrub($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (! app(DownloadService::class)->validateUrl($line)) {
                $ignored[] = $line;

                continue;
            }

            $lines++;
            $links[LinkKey::of($line)] ??= $line;
        }

        $keys = array_map(strval(...), array_keys($links));
        $waiting = $links === [] ? [] : array_intersect_key($links, app(DownloadLine::class)->keysInLine());
        $owned = $links === [] ? [] : array_diff_key(array_intersect_key($links, OwnedLinks::find($keys)), $waiting);

        return new self(
            array_values(array_diff_key($links, $owned, $waiting)),
            count($links),
            $lines - count($links),
            count($owned),
            count($waiting),
            $ignored,
            array_values($links)[0] ?? null,
        );
    }

    /**
     * For the page, which keeps it between requests.
     *
     * @return array{links: int, new: int, repeated: int, owned: int, waiting: int, ignored: list<string>, ignored_count: int, playlists: int, sites: array<string, int>}
     */
    public function summary(): array
    {
        $resolver = new LaneResolver;
        $sites = [];
        foreach ($this->new as $url) {
            $name = $resolver->forUrl($url)->name;
            $sites[$name] = ($sites[$name] ?? 0) + 1;
        }
        arsort($sites);

        return [
            'links' => $this->links,
            'new' => count($this->new),
            'repeated' => $this->repeated,
            'owned' => $this->owned,
            'waiting' => $this->waiting,
            'ignored' => array_map(fn (string $line): string => mb_strimwidth($line, 0, 60, '…'), array_slice($this->ignored, 0, 3)),
            'ignored_count' => count($this->ignored),
            'playlists' => count(array_filter($this->new, LinkKey::isYouTubePlaylist(...))),
            'sites' => $sites,
        ];
    }
}
