<?php

use App\Jobs\GenerateThumbnailJob;
use App\Models\Album;
use App\Models\Media;
use App\Services\Download\MediaStorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
});

function tinyJpeg(): string
{
    $path = sys_get_temp_dir().'/mgd-storer-'.uniqid().'.jpg';
    $image = imagecreatetruecolor(8, 8);
    imagejpeg($image, $path);
    imagedestroy($image);

    return $path;
}

describe('MediaStorer', function () {
    it('stores an image as an image item and queues its thumbnail', function () {
        $file = tinyJpeg();

        $media = app(MediaStorer::class)->store($file, 'A photo', 'https://imgur.com/abc');

        expect($media->mime_type)->toBe('image/jpeg')
            ->and($media->source)->toBe('https://imgur.com/abc')
            ->and($media->album_id)->toBeNull()
            ->and(Storage::disk('public')->exists($media->path))->toBeTrue();

        Queue::assertPushedOn('thumbnails', GenerateThumbnailJob::class);

        @unlink($file);
    });

    it('links an item to its album and position', function () {
        $album = Album::factory()->create();
        $file = tinyJpeg();

        $media = app(MediaStorer::class)->store($file, 'Trip (3)', 'https://i.redd.it/x.jpg', null, $album, 3);

        expect($media->album_id)->toBe($album->id)
            ->and($media->position)->toBe(3)
            ->and($album->fresh()->items->pluck('id')->all())->toBe([$media->id]);

        @unlink($file);
    });

    it('refuses a file that is neither image nor video', function () {
        $file = sys_get_temp_dir().'/mgd-storer-'.uniqid().'.txt';
        file_put_contents($file, 'hello');

        expect(fn () => app(MediaStorer::class)->store($file, 'Notes', 'https://example.com/n.txt'))
            ->toThrow(Exception::class, 'not an image or video file');

        expect(Media::count())->toBe(0);

        @unlink($file);
    });

    it('refuses an SVG', function () {
        $file = sys_get_temp_dir().'/mgd-storer-'.uniqid().'.svg';
        file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>');

        expect(fn () => app(MediaStorer::class)->store($file, 'Drawing', 'https://example.com/d.svg'))
            ->toThrow(Exception::class, 'not a supported image');

        expect(Media::count())->toBe(0);

        @unlink($file);
    });

    it('refuses a file named like an image whose contents are not one', function () {
        $file = sys_get_temp_dir().'/mgd-storer-'.uniqid().'.jpg';
        file_put_contents($file, "%!PS\nnewpath 0 0 moveto 10 10 lineto stroke showpage\n");

        expect(fn () => app(MediaStorer::class)->store($file, 'Not a photo', 'https://example.com/p.jpg'))
            ->toThrow(Exception::class, 'not a supported image');

        expect(Media::count())->toBe(0);

        @unlink($file);
    });

    it('records the type an image really is, not the one its name claims', function () {
        $file = sys_get_temp_dir().'/mgd-storer-'.uniqid().'.jpg';
        $image = imagecreatetruecolor(8, 8);
        imagepng($image, $file);
        imagedestroy($image);

        $media = app(MediaStorer::class)->store($file, 'A png', 'https://i.imgur.com/x.jpg');

        expect($media->mime_type)->toBe('image/png');

        @unlink($file);
    });
});
