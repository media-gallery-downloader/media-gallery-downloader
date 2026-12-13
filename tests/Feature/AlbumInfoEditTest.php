<?php

use App\Filament\Pages\Home;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('album info edit action', function () {
    it('edits an album title and tags', function () {
        $album = Album::factory()->create(['title' => 'Old album']);
        $item = Media::factory()->create(['album_id' => $album->id, 'position' => 1]);
        $item->syncTags(['item-tag']);

        Livewire::test(Home::class)
            ->callAction('editAlbumInfo', data: [
                'title' => 'Holiday photos',
                'tags' => ['travel', 'beach'],
            ], arguments: ['id' => $album->id])
            ->assertHasNoActionErrors();

        $album->refresh();
        expect($album->title)->toBe('Holiday photos')
            ->and($album->tags->map(fn ($t) => $t->name)->all())->toEqualCanonicalizing(['travel', 'beach'])
            // The album's tags are its own; its items keep theirs.
            ->and($item->fresh()->tags->map(fn ($t) => $t->name)->all())->toBe(['item-tag']);
    });

    it('requires a title', function () {
        $album = Album::factory()->create(['title' => 'Keep me']);

        Livewire::test(Home::class)
            ->callAction('editAlbumInfo', data: ['title' => '', 'tags' => []], arguments: ['id' => $album->id])
            ->assertHasActionErrors(['title' => 'required']);

        expect($album->fresh()->title)->toBe('Keep me');
    });

    it('fills the form with the album and shows its details', function () {
        $album = Album::factory()->create(['title' => 'Trip', 'source' => 'https://imgur.com/a/abc123']);
        Media::factory()->create(['album_id' => $album->id, 'position' => 1, 'size' => 1024]);
        Media::factory()->create(['album_id' => $album->id, 'position' => 2, 'size' => 1024]);
        $album->syncTags(['travel']);

        Livewire::test(Home::class)
            ->mountAction('editAlbumInfo', ['id' => $album->id])
            ->assertActionDataSet(['title' => 'Trip', 'tags' => ['travel']])
            ->assertSee('2 items · 2 KB');
    });

    it('shows the album source as a link that opens in a new tab', function () {
        $album = Album::factory()->create(['source' => 'https://imgur.com/a/abc123']);
        Media::factory()->create(['album_id' => $album->id, 'position' => 1]);

        Livewire::test(Home::class)
            ->mountAction('editAlbumInfo', ['id' => $album->id])
            ->assertFormFieldIsHidden('source', 'mountedActionForm')
            ->assertSeeHtml('href="https://imgur.com/a/abc123" target="_blank" rel="noopener noreferrer"');
    });

    it('edits the album source after its Edit button is pressed', function () {
        $album = Album::factory()->create(['title' => 'Trip', 'source' => 'https://imgur.com/a/abc123']);
        Media::factory()->create(['album_id' => $album->id, 'position' => 1]);

        Livewire::test(Home::class)
            ->mountAction('editAlbumInfo', ['id' => $album->id])
            ->callFormComponentAction('source_link', 'editSource', formName: 'mountedActionForm')
            ->assertFormFieldIsVisible('source', 'mountedActionForm')
            ->setActionData(['source' => 'https://imgur.com/a/xyz789'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect($album->fresh()->source)->toBe('https://imgur.com/a/xyz789');
    });

    it('keeps the album source when the form is saved without editing it', function () {
        $album = Album::factory()->create(['title' => 'Trip', 'source' => 'https://imgur.com/a/abc123']);
        Media::factory()->create(['album_id' => $album->id, 'position' => 1]);

        Livewire::test(Home::class)
            ->callAction('editAlbumInfo', data: ['title' => 'Trip 2', 'tags' => []], arguments: ['id' => $album->id])
            ->assertHasNoActionErrors();

        expect($album->fresh()->source)->toBe('https://imgur.com/a/abc123');
    });
});
