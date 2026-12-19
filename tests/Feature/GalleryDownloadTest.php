<?php

use App\Filament\Pages\Home;
use App\Models\Media;
use App\Support\MediaFilename;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// The Download item in a tile's menu runs JavaScript with the file's name in
// it. Titles, and so file names, can contain apostrophes: one left as it is
// ends the string early, and the click does nothing.

describe('the Download item in a gallery tile\'s menu', function () {
    it('escapes an apostrophe in the file name', function () {
        Media::factory()->create([
            'name' => "Chicago's Amazing Road",
            'file_name' => "Chicago's Amazing Road-1.mp4",
            'mime_type' => 'video/mp4',
            'url' => MediaFilename::urlFor("media/Chicago's Amazing Road-1.mp4"),
        ]);

        $html = Livewire::test(Home::class)->assertSuccessful()->html();

        expect($html)
            ->toContain("link.download = 'Chicago\\u0027s Amazing Road-1.mp4';")
            ->not->toContain("link.download = 'Chicago&#039;s");
    });
});
