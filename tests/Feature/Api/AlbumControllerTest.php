<?php

use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    // The dev container's APP_ENV=local outranks phpunit.xml, which keeps CSRF
    // checks on there; the endpoint's CSRF token is the page's job, not this test's.
    $this->withoutMiddleware(ValidateCsrfToken::class);
});

it('deletes an album, its items and their files', function () {
    $album = Album::factory()->create();
    $items = collect([1, 2])->map(function (int $position) use ($album) {
        Storage::disk('public')->put("media/item-{$position}.jpg", 'image');
        Storage::disk('public')->put("thumbnails/item-{$position}_thumb.jpg", 'thumb');

        return Media::factory()->create([
            'album_id' => $album->id,
            'position' => $position,
            'mime_type' => 'image/jpeg',
            'file_name' => "item-{$position}.jpg",
            'path' => "media/item-{$position}.jpg",
            'thumbnail_path' => "thumbnails/item-{$position}_thumb.jpg",
        ]);
    });
    $standalone = Media::factory()->create();

    $this->deleteJson('/api/albums/'.$album->id)
        ->assertOk()
        ->assertJson(['success' => true]);

    $this->assertDatabaseMissing('albums', ['id' => $album->id]);
    foreach ($items as $item) {
        $this->assertDatabaseMissing('media', ['id' => $item->id]);
    }
    Storage::disk('public')->assertMissing(['media/item-1.jpg', 'media/item-2.jpg', 'thumbnails/item-1_thumb.jpg', 'thumbnails/item-2_thumb.jpg']);
    $this->assertDatabaseHas('media', ['id' => $standalone->id]);
});

it('answers 404 for an album that does not exist', function () {
    $this->deleteJson('/api/albums/999')->assertNotFound();
});

it('lists an album\'s items in order, with full URLs, thumbnails and sizes', function () {
    // The gallery's viewer fetches an album's items from here when it opens.
    $album = Album::factory()->create(['title' => 'Trip']);
    Media::factory()->create(['album_id' => $album->id, 'position' => 2, 'name' => 'Trip (2)', 'mime_type' => 'video/mp4', 'url' => '/storage/media/trip%202.mp4', 'thumbnail_path' => 'thumbnails/trip2_thumb.jpg', 'size' => 2048]);
    Media::factory()->create(['album_id' => $album->id, 'position' => 1, 'name' => 'Trip (1)', 'mime_type' => 'image/jpeg', 'url' => '/storage/media/trip%201.jpg', 'thumbnail_path' => null, 'size' => 1024]);
    Media::factory()->create(['name' => 'Not in it']);

    $this->getJson('/api/albums/'.$album->id)
        ->assertOk()
        ->assertExactJson([
            'id' => $album->id,
            'title' => 'Trip',
            'items' => [
                ['url' => url('/storage/media/trip%201.jpg'), 'name' => 'Trip (1)', 'type' => 'image/jpeg', 'thumbnail' => null, 'size' => '1 KB'],
                ['url' => url('/storage/media/trip%202.mp4'), 'name' => 'Trip (2)', 'type' => 'video/mp4', 'thumbnail' => url('/storage/thumbnails/trip2_thumb.jpg'), 'size' => '2 KB'],
            ],
        ]);
});

it('answers 404 for an album that is not there', function () {
    $this->getJson('/api/albums/999')->assertNotFound();
});
