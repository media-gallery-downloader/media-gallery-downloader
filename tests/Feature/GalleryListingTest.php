<?php

use App\Models\Album;
use App\Models\Media;
use App\Support\GalleryListing;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function listing(string $sort = 'newest', int $perPage = 20, string $search = '', array $tags = [], int $page = 1)
{
    return GalleryListing::paginate($sort, $perPage, $search, $tags, $page);
}

function albumWithItems(array $attributes = [], array $sizes = [1000], string $mime = 'image/jpeg'): Album
{
    $album = Album::factory()->create($attributes);

    foreach ($sizes as $i => $size) {
        Media::factory()->create(['album_id' => $album->id, 'position' => $i + 1, 'size' => $size, 'mime_type' => $mime]);
    }

    return $album;
}

/**
 * @return list<string> "media:<name>" / "album:<title>" in listing order
 */
function listed($paginator): array
{
    return $paginator->getCollection()
        ->map(fn ($entry) => $entry instanceof Album ? 'album:'.$entry->title : 'media:'.$entry->name)
        ->all();
}

describe('GalleryListing', function () {
    it('lists albums and standalone media together, newest first', function () {
        Media::factory()->create(['name' => 'Old clip', 'created_at' => now()->subDays(3)]);
        albumWithItems(['title' => 'Trip', 'created_at' => now()->subDays(2)]);
        Media::factory()->create(['name' => 'New clip', 'created_at' => now()->subDay()]);

        expect(listed(listing()))->toBe(['media:New clip', 'album:Trip', 'media:Old clip'])
            ->and(listed(listing('oldest')))->toBe(['media:Old clip', 'album:Trip', 'media:New clip']);
    });

    it('leaves out an album with no items', function () {
        Album::factory()->create(['title' => 'Empty']);
        albumWithItems(['title' => 'Trip']);

        expect(listed(listing()))->toBe(['album:Trip'])
            ->and(listing()->total())->toBe(1);
    });

    it('never lists album items on their own', function () {
        albumWithItems(['title' => 'Trip'], [1, 2, 3]);

        expect(listed(listing()))->toBe(['album:Trip']);
    });

    it('sorts albums by the sum of their items sizes', function () {
        Media::factory()->create(['name' => 'Big clip', 'size' => 5000]);
        Media::factory()->create(['name' => 'Small clip', 'size' => 100]);
        albumWithItems(['title' => 'Trip'], [1000, 3000]);

        expect(listed(listing('size_desc')))->toBe(['media:Big clip', 'album:Trip', 'media:Small clip'])
            ->and(listed(listing('size_asc')))->toBe(['media:Small clip', 'album:Trip', 'media:Big clip']);
    });

    it('sorts albums by title among media names', function () {
        Media::factory()->create(['name' => 'Alpha']);
        Media::factory()->create(['name' => 'Charlie']);
        albumWithItems(['title' => 'Bravo']);

        expect(listed(listing('name_asc')))->toBe(['media:Alpha', 'album:Bravo', 'media:Charlie'])
            ->and(listed(listing('name_desc')))->toBe(['media:Charlie', 'album:Bravo', 'media:Alpha']);
    });

    it('finds an album by its title', function () {
        albumWithItems(['title' => 'Shakira in the 1990s']);
        albumWithItems(['title' => 'Road trip']);
        Media::factory()->create(['name' => 'Cat video']);

        expect(listed(listing(search: 'shakira')))->toBe(['album:Shakira in the 1990s']);
    });

    it('filters albums by their own tags', function () {
        $tagged = albumWithItems(['title' => 'Tagged']);
        $tagged->syncTags(['holiday']);
        $untagged = albumWithItems(['title' => 'Untagged']);
        $untagged->items->first()->syncTags(['holiday']);
        Media::factory()->create(['name' => 'Tagged clip'])->syncTags(['holiday']);

        expect(listed(listing(tags: ['holiday'])))->toEqualCanonicalizing(['album:Tagged', 'media:Tagged clip']);
    });

    it('counts an album as one entry when paginating', function () {
        Media::factory()->count(3)->create();
        albumWithItems([], [1, 2, 3, 4, 5]);

        $page = listing(perPage: 2);

        expect($page->total())->toBe(4)
            ->and($page->lastPage())->toBe(2)
            ->and(listing(perPage: 2, page: 2)->getCollection())->toHaveCount(2);
    });

    it('gives an album tile its counts and cover without loading its items', function () {
        // A tile needs counts and a cover; loading every item of every album
        // on the page made large albums slow to list.
        $album = albumWithItems(['title' => 'Trip'], [1, 2, 3]);
        $album->items()->where('position', 2)->update(['mime_type' => 'video/mp4']);
        $cover = $album->items()->where('position', 3)->first();
        $album->update(['cover_media_id' => $cover->id]);

        $listed = listing()->getCollection()->first();

        expect($listed->relationLoaded('items'))->toBeFalse()
            ->and($listed->itemCount())->toBe(3)
            ->and($listed->videoCount())->toBe(1)
            ->and($listed->cover()?->id)->toBe($cover->id)
            ->and($listed->relationLoaded('items'))->toBeFalse();
    });

    it('falls back to the first item as cover when the chosen one is gone', function () {
        $album = albumWithItems(['title' => 'Trip'], [1, 2]);
        $album->update(['cover_media_id' => 999999]);

        $listed = listing()->getCollection()->first();

        expect($listed->cover()?->id)->toBe($album->items()->where('position', 1)->value('id'))
            ->and($listed->relationLoaded('items'))->toBeFalse();
    });
});
