<?php

namespace App\Support;

use App\Models\Album;
use App\Models\Media;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Tags\Tag;

/**
 * The gallery's entries: standalone media and albums in one sorted, searched,
 * tag-filtered and paginated list. An album is one entry; its items never
 * appear on their own.
 */
class GalleryListing
{
    /**
     * @param  list<string>  $tags
     * @return LengthAwarePaginator<int, Media|Album>
     */
    public static function paginate(string $sort, int $perPage, string $search, array $tags, int $page): LengthAwarePaginator
    {
        $entries = DB::query()->fromSub(
            self::mediaEntries($search, $tags)->unionAll(self::albumEntries($search, $tags)),
            'entries'
        );

        [$column, $direction] = match ($sort) {
            'oldest' => ['created_at', 'asc'],
            'name_asc' => ['name', 'asc'],
            'name_desc' => ['name', 'desc'],
            'size_asc' => ['size', 'asc'],
            'size_desc' => ['size', 'desc'],
            default => ['created_at', 'desc'],
        };

        // Ties keep a stable order across pages.
        $rows = $entries->orderBy($column, $direction)
            ->orderBy('kind')
            ->orderBy('id', $direction)
            ->paginate($perPage, ['*'], 'page', $page);

        return $rows->setCollection(self::hydrate($rows->getCollection()->all()));
    }

    /**
     * The highest ids among the entries, 0 when there are none. An album
     * counts from its first item on, like in the list.
     *
     * @return array{media: int, album: int}
     */
    public static function newest(): array
    {
        return [
            'media' => (int) Media::query()->standalone()->max('id'),
            'album' => (int) Media::query()->max('album_id'),
        ];
    }

    /**
     * The tags to show above the gallery, by name: those on any media or
     * album, and those of $selected, the names it is filtered by.
     *
     * @param  array<int, string>  $selected
     * @return Collection<int, Tag>
     */
    public static function tags(array $selected = []): Collection
    {
        $used = DB::table('taggables')->distinct()->pluck('tag_id')->flip();

        return Tag::all()
            ->filter(fn (Tag $tag) => $used->has($tag->id) || in_array($tag->name, $selected, true))
            ->sortBy(fn (Tag $tag) => mb_strtolower((string) $tag->name))
            ->values();
    }

    /**
     * @param  list<string>  $tags
     */
    private static function mediaEntries(string $search, array $tags): QueryBuilder
    {
        $query = Media::query()->standalone();

        if ($tags !== []) {
            $query->withAllTags($tags);
        }

        if ($search !== '') {
            $query->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('file_name', 'like', "%{$search}%"));
        }

        return $query->toBase()->select([
            DB::raw("'media' as kind"),
            'media.id',
            'media.name',
            'media.size',
            'media.created_at',
        ]);
    }

    /**
     * @param  list<string>  $tags
     */
    private static function albumEntries(string $search, array $tags): QueryBuilder
    {
        // An album with nothing in it has nothing to show.
        $query = Album::query()->has('items');

        if ($tags !== []) {
            $query->withAllTags($tags);
        }

        if ($search !== '') {
            $query->where('title', 'like', "%{$search}%");
        }

        $size = Media::query()
            ->selectRaw('coalesce(sum(media.size), 0)')
            ->whereColumn('media.album_id', 'albums.id')
            ->toBase();

        return $query->toBase()->select([
            DB::raw("'album' as kind"),
            'albums.id',
            'albums.title as name',
        ])->selectSub($size, 'size')->addSelect('albums.created_at');
    }

    /**
     * @param  list<object>  $rows
     * @return Collection<int, Media|Album>
     */
    private static function hydrate(array $rows): Collection
    {
        $ids = ['media' => [], 'album' => []];
        foreach ($rows as $row) {
            $ids[$row->kind][] = $row->id;
        }

        $media = Media::query()->whereIn('id', $ids['media'])->get()->keyBy('id');
        // A tile shows counts and a cover: never every item of every album.
        $albums = Album::query()
            ->withCount(['items', 'items as video_count' => fn (Builder $query) => $query->where('mime_type', 'like', 'video/%')])
            ->with(['coverMedia', 'firstItem'])
            ->whereIn('id', $ids['album'])
            ->get()
            ->keyBy('id');

        return collect($rows)
            ->map(fn (object $row) => $row->kind === 'album' ? $albums->get($row->id) : $media->get($row->id))
            ->filter()
            ->values();
    }
}
