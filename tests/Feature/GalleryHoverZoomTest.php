<?php

use App\Filament\Pages\Home;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Hover-zoom browser extensions follow the link around what the pointer is
// over: a tile links to the full-size file, and an album tile to its item
// list, so they can show the original instead of enlarging the 400x400
// thumbnail.

function hoverZoomHtml(): string
{
    return Livewire::test(Home::class)->assertSuccessful()->html();
}

describe('gallery tiles for hover-zoom extensions', function () {
    it('links an image tile to its full-size file', function () {
        Media::factory()->create([
            'name' => 'Sunset',
            'mime_type' => 'image/jpeg',
            'url' => '/storage/media/sunset-1.jpg',
            'thumbnail_path' => 'thumbnails/sunset-1_thumb.jpg',
        ]);

        expect(hoverZoomHtml())->toContain('href="/storage/media/sunset-1.jpg"');
    });

    it('names an image after its title, which hover-zoom popups show as the caption', function () {
        Media::factory()->create(['name' => 'Sunset', 'file_name' => 'sunset-1.jpg', 'mime_type' => 'image/jpeg', 'url' => '/storage/media/sunset-1.jpg']);

        expect(hoverZoomHtml())->toContain('alt="Sunset"')
            ->and(hoverZoomHtml())->not->toContain('alt="sunset-1.jpg"');
    });

    it('links a video tile to its file', function () {
        Media::factory()->create(['mime_type' => 'video/mp4', 'url' => '/storage/media/clip-1.mp4']);

        expect(hoverZoomHtml())->toContain('href="/storage/media/clip-1.mp4"');
    });

    it('links an album tile to its item list', function () {
        $album = Album::factory()->create(['title' => 'Clips', 'expected_count' => 2]);
        foreach (['video/mp4', 'image/jpeg'] as $i => $mime) {
            Media::factory()->create(['album_id' => $album->id, 'position' => $i + 1, 'mime_type' => $mime]);
        }

        expect(hoverZoomHtml())->toContain('href="'.url('/api/albums/'.$album->id).'"');
    });

    it('keeps a click on a tile in the page, opening the viewer', function () {
        Media::factory()->create(['mime_type' => 'image/jpeg', 'url' => '/storage/media/sunset-1.jpg']);

        // The link is only for extensions: a click (and a middle click, which
        // the page turns into "open the item's page") must not follow it.
        expect(hoverZoomHtml())->toMatch('/<a\s[^>]*href="\/storage\/media\/sunset-1\.jpg"[^>]*x-on:click\.prevent[^>]*x-on:auxclick\.prevent/s');
    });
});
