<?php

use App\Models\CaptionSource;
use App\Models\Media;
use App\Services\Download\CaptionFiles;
use App\Services\Download\DownloadedCaption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    $this->dir = storage_path('framework/testing/captions_'.str_replace('.', '', uniqid('', true)));
    File::ensureDirectoryExists($this->dir);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

describe('CaptionFiles::store', function () {
    it('keeps each caption beside its video, named after it, with a record', function () {
        $media = Media::factory()->create(['path' => 'media/Clip-1700000000.mp4']);
        File::put("{$this->dir}/Clip.en.vtt", "WEBVTT\n\nen");
        File::put("{$this->dir}/Clip.de-orig.vtt", "WEBVTT\n\nde");

        CaptionFiles::store($media, [
            new DownloadedCaption("{$this->dir}/Clip.en.vtt", 'en', 'English', CaptionSource::Uploader),
            new DownloadedCaption("{$this->dir}/Clip.de-orig.vtt", 'de-orig', null, CaptionSource::Automatic),
        ]);

        expect(Storage::disk('public')->get('media/Clip-1700000000.en.vtt'))->toBe("WEBVTT\n\nen")
            ->and(Storage::disk('public')->get('media/Clip-1700000000.de-orig.vtt'))->toBe("WEBVTT\n\nde")
            ->and($media->captions()->orderBy('id')->get(['language', 'label', 'source', 'path'])->toArray())->toBe([
                ['language' => 'en', 'label' => 'English', 'source' => 'uploader', 'path' => 'media/Clip-1700000000.en.vtt'],
                ['language' => 'de-orig', 'label' => null, 'source' => 'automatic', 'path' => 'media/Clip-1700000000.de-orig.vtt'],
            ]);
    });

    it('keeps nothing for a download without captions', function () {
        $media = Media::factory()->create(['path' => 'media/Clip-1700000000.mp4']);

        CaptionFiles::store($media, []);

        expect($media->captions()->count())->toBe(0)
            ->and(Storage::disk('public')->allFiles('media'))->toBe([]);
    });
});
