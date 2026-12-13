<?php

use App\Filament\Pages\Home;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function tileAlbum(array $attributes, array $mimes): Album
{
    $album = Album::factory()->create($attributes);

    foreach ($mimes as $i => $mime) {
        Media::factory()->create([
            'album_id' => $album->id,
            'position' => $i + 1,
            'mime_type' => $mime,
            'url' => '/storage/media/item'.($i + 1).'.bin',
            'thumbnail_path' => 'thumbnails/item'.($i + 1).'_thumb.jpg',
        ]);
    }

    return $album;
}

function homeHtml(): string
{
    return Livewire::test(Home::class)->assertSuccessful()->html();
}

describe('album tiles in the gallery', function () {
    it('shows an album tile with its counts', function () {
        tileAlbum(['title' => 'Trip', 'expected_count' => 5], ['image/jpeg', 'image/jpeg', 'video/mp4', 'image/png', 'image/jpeg']);

        expect(homeHtml())->toContain('▣ 5')
            ->and(homeHtml())->toContain('▶ 1')
            ->and(homeHtml())->toContain('Trip');
    });

    it('shows no video count for an album of images', function () {
        tileAlbum(['title' => 'Photos', 'expected_count' => 2], ['image/jpeg', 'image/jpeg']);

        expect(homeHtml())->toContain('▣ 2')
            ->and(homeHtml())->not->toContain('▶ ');
    });

    it('shows how much of a partial album was saved', function () {
        tileAlbum(['title' => 'Trip', 'expected_count' => 5], ['image/jpeg', 'image/jpeg', 'image/jpeg']);

        expect(homeHtml())->toContain('▣ 3/5');
    });

    it('uses a video thumbnail as cover when the first item is a video', function () {
        tileAlbum(['title' => 'Clips', 'expected_count' => 2], ['video/mp4', 'image/jpeg']);

        $html = homeHtml();

        expect($html)->toContain('▣ 2')
            ->and($html)->toContain('src="/storage/thumbnails/item1_thumb.jpg"')
            ->and($html)->not->toContain('src="/storage/media/item1.bin"');
    });

    it('hands the viewer the album to fetch, not all of its items', function () {
        $album = Album::factory()->create(['title' => 'Trip', 'expected_count' => 3]);
        foreach ([3, 1, 2] as $position) {
            Media::factory()->create(['album_id' => $album->id, 'position' => $position, 'mime_type' => 'image/jpeg', 'url' => "/storage/media/p{$position}.jpg", 'thumbnail_path' => null]);
        }

        $html = homeHtml();

        expect($html)->toContain('\u0022album\u0022:'.$album->id)
            ->and($html)->toContain('\u0022count\u0022:3')
            ->and($html)->toContain('p1.jpg')
            ->and($html)->not->toContain('p2.jpg')
            ->and($html)->not->toContain('p3.jpg');
    });

    it('opens the album info action from the tile', function () {
        $album = tileAlbum(['title' => 'Trip', 'expected_count' => 1], ['image/jpeg']);

        expect(homeHtml())->toContain("mountAction('editAlbumInfo', { id: {$album->id} })");
    });

    it('opens its first item\'s page on a middle click', function () {
        $album = tileAlbum(['title' => 'Trip', 'expected_count' => 2], ['image/jpeg', 'video/mp4']);

        expect(homeHtml())->toContain('data-media-url="/admin/view/'.$album->items->first()->id.'"');
    });

    it('never shows an album item as a tile of its own', function () {
        tileAlbum(['title' => 'Trip', 'expected_count' => 1], ['image/jpeg']);

        expect(homeHtml())->not->toContain("mountAction('editMediaInfo'");
    });
});
