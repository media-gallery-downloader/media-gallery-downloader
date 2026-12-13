<?php

use App\Models\Caption;
use App\Models\CaptionSource;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
});

function videoWithCaption(string $language = 'en', CaptionSource $source = CaptionSource::Uploader): Media
{
    $media = Media::create([
        'name' => 'Clip',
        'mime_type' => 'video/mp4',
        'size' => 5,
        'file_name' => 'Clip-1700000000.mp4',
        'path' => 'media/Clip-1700000000.mp4',
        'url' => '/storage/media/Clip-1700000000.mp4',
        'source' => 'https://example.com/watch?v=1',
    ]);
    $media->captions()->create([
        'language' => $language,
        'label' => 'English',
        'source' => $source,
        'path' => "media/Clip-1700000000.{$language}.vtt",
    ]);
    Storage::disk('public')->put($media->path, 'video');
    Storage::disk('public')->put("media/Clip-1700000000.{$language}.vtt", "WEBVTT\n");

    return $media;
}

describe('Caption', function () {
    it('belongs to its video, with where it came from', function () {
        $media = videoWithCaption(source: CaptionSource::Automatic);

        $caption = $media->captions()->sole();

        expect($caption->language)->toBe('en')
            ->and($caption->label)->toBe('English')
            ->and($caption->source)->toBe(CaptionSource::Automatic)
            ->and($caption->media->is($media))->toBeTrue();
    });

    it('is served from the public disk', function () {
        $caption = videoWithCaption()->captions()->sole();

        expect($caption->url)->toBe(Storage::disk('public')->url('media/Clip-1700000000.en.vtt'));
    });

    it('goes with its video, file and all', function () {
        $media = videoWithCaption();

        $media->delete();

        expect(Storage::disk('public')->exists('media/Clip-1700000000.en.vtt'))->toBeFalse()
            ->and(Caption::count())->toBe(0);
    });
});
