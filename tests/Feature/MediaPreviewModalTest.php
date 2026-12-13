<?php

use App\Filament\Pages\Home;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Cache::forget('download_queue');
});

it('ships the album viewer controls', function () {
    $html = $this->get(Home::getUrl())->assertSuccessful()->getContent();

    expect($html)
        ->toContain('data-testid="album-filmstrip"')
        ->toContain('data-testid="album-prev"')
        ->toContain('data-testid="album-next"')
        ->toContain('@keydown.arrow-left.window')
        ->toContain('@keydown.arrow-right.window');
});
