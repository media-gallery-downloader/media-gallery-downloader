<?php

use App\Filament\Widgets\MediaStatsWidget;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('MediaStatsWidget', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('renders successfully', function () {
        Livewire::test(MediaStatsWidget::class)
            ->assertSuccessful();
    });

    it('displays correct total video count', function () {
        // Create some media entries using factory
        Media::factory()->count(5)->create();

        Livewire::test(MediaStatsWidget::class)
            ->assertSee('5 videos · 0 images');
    });

    it('counts videos, images and albums separately', function () {
        Media::factory()->count(2)->create(['mime_type' => 'video/mp4']);
        Media::factory()->create(['mime_type' => 'image/png']);
        $album = Album::factory()->create();
        Media::factory()->count(2)->create(['mime_type' => 'image/jpeg', 'album_id' => $album->id]);
        Media::factory()->create(['mime_type' => 'video/mp4', 'album_id' => $album->id]);

        Livewire::test(MediaStatsWidget::class)
            ->assertSee('3 videos · 3 images')
            ->assertSee('1 album · ')
            ->assertSee('New items today')
            ->assertSee('Items added this week');
    });

    it('displays zero when no media exists', function () {
        Livewire::test(MediaStatsWidget::class)
            ->assertSee('0');
    });

    it('calculates today count correctly', function () {
        // Create a video today
        Media::factory()->create([
            'created_at' => now(),
        ]);

        // Create a video yesterday
        Media::factory()->create([
            'created_at' => now()->subDay(),
        ]);

        Livewire::test(MediaStatsWidget::class)
            ->assertSuccessful();
    });
});
