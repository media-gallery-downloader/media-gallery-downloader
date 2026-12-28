<?php

namespace App\Services\Download;

use App\Models\Album;
use App\Models\Media;
use App\Support\LinkKey;

/**
 * Which links the library already holds, from the source of its entries. An
 * album that lacks items doesn't count: downloading it again fetches them.
 */
final class OwnedLinks
{
    /**
     * @param  list<string>  $keys  see LinkKey::of()
     * @return array<string, Media|Album> the entry of each key the library holds
     */
    public static function find(array $keys): array
    {
        $wanted = array_flip($keys);
        $found = [];

        // Plain rows, as there can be many thousands of them.
        foreach (Media::query()->toBase()->select(['id', 'source', 'album_id'])->cursor() as $row) {
            $key = LinkKey::of((string) $row->source);
            if (isset($wanted[$key])) {
                // An album's item is shown as its album.
                $found[$key] ??= $row->album_id === null ? [Media::class, $row->id] : [Album::class, $row->album_id];
            }
        }

        foreach (Album::query()->withCount('items')->get(['id', 'source', 'expected_count']) as $album) {
            $key = LinkKey::of($album->source);
            if (isset($wanted[$key]) && ! $album->isPartial()) {
                $found[$key] = [Album::class, $album->id];
            }
        }

        $entries = [];
        foreach ([Media::class, Album::class] as $model) {
            $ids = array_column(array_filter($found, fn (array $entry): bool => $entry[0] === $model), 1);
            $entries[$model] = $ids === [] ? collect() : $model::query()->findMany($ids)->keyBy('id');
        }

        return array_filter(array_map(fn (array $entry): Media|Album|null => $entries[$entry[0]][$entry[1]] ?? null, $found));
    }
}
