<?php

use App\Filament\Pages\Home;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('media info edit action', function () {
    it('updates the title, source and tags', function () {
        $media = Media::factory()->create(['name' => 'Old Title', 'source' => 'local']);

        Livewire::test(Home::class)
            ->mountAction('editMediaInfo', ['id' => $media->id])
            ->callFormComponentAction('source_link', 'editSource', formName: 'mountedActionForm')
            ->setActionData([
                'name' => 'New Title',
                'source' => 'https://example.com/clip',
                'tags' => ['funny', 'cat'],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $media->refresh();
        expect($media->name)->toBe('New Title')
            ->and($media->source)->toBe('https://example.com/clip')
            ->and($media->tags->map(fn ($t) => $t->name)->all())->toEqualCanonicalizing(['funny', 'cat']);
    });

    it('does not rename the file when the title changes', function () {
        $media = Media::factory()->create(['name' => 'A', 'file_name' => 'a-123.mp4', 'path' => 'media/a-123.mp4']);

        Livewire::test(Home::class)
            ->callAction('editMediaInfo', data: ['name' => 'B', 'tags' => []], arguments: ['id' => $media->id]);

        $media->refresh();
        expect($media->name)->toBe('B')
            ->and($media->file_name)->toBe('a-123.mp4')   // filename untouched
            ->and($media->path)->toBe('media/a-123.mp4');
    });

    it('shows the source as a link that opens in a new tab, not as a field', function () {
        $media = Media::factory()->create(['source' => 'https://example.com/clip?a=1&b=2']);

        Livewire::test(Home::class)
            ->mountAction('editMediaInfo', ['id' => $media->id])
            ->assertFormFieldIsHidden('source', 'mountedActionForm')
            ->assertSeeHtml('href="https://example.com/clip?a=1&amp;b=2" target="_blank" rel="noopener noreferrer"');
    });

    it('makes the source editable only after its Edit button is pressed', function () {
        $media = Media::factory()->create(['source' => 'https://example.com/clip']);

        Livewire::test(Home::class)
            ->mountAction('editMediaInfo', ['id' => $media->id])
            ->assertFormComponentActionVisible('source_link', 'editSource', formName: 'mountedActionForm')
            ->callFormComponentAction('source_link', 'editSource', formName: 'mountedActionForm')
            ->assertFormFieldIsVisible('source', 'mountedActionForm')
            ->assertActionDataSet(['source' => 'https://example.com/clip']);
    });

    it('keeps the source when the form is saved without editing it', function () {
        $media = Media::factory()->create(['name' => 'Clip', 'source' => 'https://example.com/clip']);

        Livewire::test(Home::class)
            ->callAction('editMediaInfo', data: ['name' => 'Renamed', 'tags' => []], arguments: ['id' => $media->id])
            ->assertHasNoActionErrors();

        expect($media->fresh()->source)->toBe('https://example.com/clip');
    });

    it('shows a source that is not a web address as plain text', function (string $source) {
        $media = Media::factory()->create(['source' => $source]);

        $html = Livewire::test(Home::class)
            ->mountAction('editMediaInfo', ['id' => $media->id])
            ->html();

        expect($html)->toContain(e($source))
            ->and($html)->not->toContain('href="'.e($source).'"');
    })->with(['a note' => 'from my old phone', 'a script' => 'javascript:alert(1)']);

    it('syncs tags (replaces, not appends)', function () {
        $media = Media::factory()->create();
        $media->syncTags(['old']);

        Livewire::test(Home::class)
            ->callAction('editMediaInfo', data: ['name' => $media->name, 'tags' => ['new']], arguments: ['id' => $media->id]);

        expect($media->fresh()->tags->map(fn ($t) => $t->name)->all())->toBe(['new']);
    });
});

describe('gallery tag filter', function () {
    it('shows only media matching all selected tags', function () {
        $cat = Media::factory()->create(['name' => 'Cat Clip']);
        $cat->syncTags(['cat']);
        $dog = Media::factory()->create(['name' => 'Dog Clip']);
        $dog->syncTags(['dog']);

        Livewire::test(Home::class, ['tags' => ['cat']])
            ->assertSee('Cat Clip')
            ->assertDontSee('Dog Clip');
    });

    it('with no tag filter shows everything', function () {
        Media::factory()->create(['name' => 'Alpha Clip'])->syncTags(['a']);
        Media::factory()->create(['name' => 'Beta Clip'])->syncTags(['b']);

        Livewire::test(Home::class)
            ->assertSee('Alpha Clip')
            ->assertSee('Beta Clip');
    });
});
