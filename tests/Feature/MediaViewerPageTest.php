<?php

use App\Filament\Pages\MediaViewer;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('MediaViewer Page', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('displays media details when media exists', function () {
        // Create a media entry
        Storage::disk('public')->put('media/test.mp4', 'fake content');

        $media = Media::factory()->create([
            'path' => 'media/test.mp4',
        ]);

        $this->get(MediaViewer::getUrl(['record' => $media->id]))
            ->assertSuccessful();
    });

    it('steps through the album an item belongs to', function () {
        $album = Album::factory()->create(['title' => 'Trip']);
        [$first, $second, $third] = collect([1, 2, 3])->map(fn (int $position) => Media::factory()->create([
            'album_id' => $album->id,
            'position' => $position,
            'mime_type' => 'image/jpeg',
        ]))->all();

        $html = $this->get(MediaViewer::getUrl(['record' => $second->id]))->assertSuccessful()->getContent();

        expect($html)->toContain('Trip')
            ->and($html)->toContain('2 / 3')
            ->and($html)->toContain('rel="prev" href="'.MediaViewer::getUrl(['record' => $first->id]).'"')
            ->and($html)->toContain('rel="next" href="'.MediaViewer::getUrl(['record' => $third->id]).'"')
            ->and(substr_count($html, 'data-testid="viewer-filmstrip-item"'))->toBe(3)
            ->and($html)->toContain('aria-current="true" data-testid="viewer-filmstrip-item" href="'.MediaViewer::getUrl(['record' => $second->id]).'"');
    });

    it('has no previous link on an album\'s first item and no next link on its last', function () {
        $album = Album::factory()->create();
        $first = Media::factory()->create(['album_id' => $album->id, 'position' => 1]);
        $last = Media::factory()->create(['album_id' => $album->id, 'position' => 2]);

        expect($this->get(MediaViewer::getUrl(['record' => $first->id]))->getContent())
            ->not->toContain('rel="prev"')->toContain('rel="next"');
        expect($this->get(MediaViewer::getUrl(['record' => $last->id]))->getContent())
            ->toContain('rel="prev"')->not->toContain('rel="next"');
    });

    it('shows no album navigation for a standalone item', function () {
        $media = Media::factory()->create();

        expect($this->get(MediaViewer::getUrl(['record' => $media->id]))->getContent())
            ->not->toContain('rel="prev"')
            ->not->toContain('rel="next"')
            ->not->toContain('data-testid="viewer-filmstrip-item"');
    });

    it('can render media viewer with record parameter', function () {
        $media = Media::factory()->create();

        Livewire::test(MediaViewer::class, ['record' => $media->id])
            ->assertSuccessful();
    });
});
