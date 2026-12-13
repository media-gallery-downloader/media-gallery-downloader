<?php

use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
});

function albumItem(Album $album, int $position, array $attributes = []): Media
{
    return Media::factory()->create(array_merge([
        'album_id' => $album->id,
        'position' => $position,
        'mime_type' => 'image/jpeg',
    ], $attributes));
}

describe('Album', function () {
    it('cuts a title longer than its column to 255 characters', function () {
        $album = new Album(['title' => str_repeat('é', 300)]);

        expect(mb_strlen($album->title))->toBe(255)
            ->and($album->title)->toEndWith('…');
    });

    it('lists items in position order', function () {
        $album = Album::factory()->create();
        albumItem($album, 3);
        albumItem($album, 1);
        albumItem($album, 2);

        expect($album->items->pluck('position')->all())->toBe([1, 2, 3]);
    });

    it('uses the first item as cover unless one is set', function () {
        $album = Album::factory()->create();
        albumItem($album, 2);
        albumItem($album, 1);
        $third = albumItem($album, 3);

        expect($album->cover()->position)->toBe(1);

        $album->update(['cover_media_id' => $third->id]);

        expect($album->fresh()->cover()->id)->toBe($third->id);
    });

    it('has no cover without items', function () {
        expect(Album::factory()->create()->cover())->toBeNull();
    });

    it('counts videos and reports a partial album', function () {
        $album = Album::factory()->create(['expected_count' => 4]);
        albumItem($album, 1);
        albumItem($album, 2, ['mime_type' => 'video/mp4']);
        albumItem($album, 3);

        expect($album->itemCount())->toBe(3)
            ->and($album->videoCount())->toBe(1)
            ->and($album->isPartial())->toBeTrue();

        $album->update(['expected_count' => 3]);

        expect($album->fresh()->isPartial())->toBeFalse();
    });

    it('sums its items sizes', function () {
        $album = Album::factory()->create();
        albumItem($album, 1, ['size' => 1000]);
        albumItem($album, 2, ['size' => 2500]);

        expect($album->totalSize())->toBe(3500);
    });

    it('deletes its items and their files with it', function () {
        $album = Album::factory()->create();
        Storage::disk('public')->put('media/a.jpg', 'a');
        Storage::disk('public')->put('media/b.mp4', 'b');
        Storage::disk('public')->put('thumbnails/b_thumb.jpg', 't');
        albumItem($album, 1, ['path' => 'media/a.jpg']);
        albumItem($album, 2, [
            'path' => 'media/b.mp4',
            'mime_type' => 'video/mp4',
            'thumbnail_path' => 'thumbnails/b_thumb.jpg',
        ]);

        $album->delete();

        expect(Media::count())->toBe(0)
            ->and(Storage::disk('public')->exists('media/a.jpg'))->toBeFalse()
            ->and(Storage::disk('public')->exists('media/b.mp4'))->toBeFalse()
            ->and(Storage::disk('public')->exists('thumbnails/b_thumb.jpg'))->toBeFalse();
    });

    it('keeps tags of its own', function () {
        $album = Album::factory()->create();
        $album->syncTags(['holiday']);

        expect($album->fresh()->tags->pluck('name')->all())->toBe(['holiday']);
    });
});
