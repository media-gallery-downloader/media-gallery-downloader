<?php

use App\Services\ThumbnailService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;

describe('ThumbnailService', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    describe('generateThumbnail', function () {
        // An image thumbnail comes from ImageMagick, or from ffmpeg without it.
        $noImageTool = fn () => (new ExecutableFinder)->find('convert') === null
            && (new ExecutableFinder)->find('ffmpeg') === null;

        it('returns null for non-media types', function () {
            $service = new ThumbnailService;
            $result = $service->generateThumbnail('test.txt', 'text/plain');

            expect($result)->toBeNull();
        });

        it('calls video thumbnail for video mime types', function () {
            $service = new ThumbnailService;

            // This will fail since there's no real video, but tests the routing
            $result = $service->generateThumbnail('media/nonexistent.mp4', 'video/mp4');

            expect($result)->toBeNull();
        });

        it('calls gif thumbnail for gif mime type', function () {
            $service = new ThumbnailService;

            // This will fail since there's no real gif, but tests the routing
            $result = $service->generateThumbnail('media/nonexistent.gif', 'image/gif');

            expect($result)->toBeNull();
        });

        it('handles video/webm mime type', function () {
            $service = new ThumbnailService;
            $result = $service->generateThumbnail('media/test.webm', 'video/webm');

            expect($result)->toBeNull();
        });

        it('handles video/quicktime mime type', function () {
            $service = new ThumbnailService;
            $result = $service->generateThumbnail('media/test.mov', 'video/quicktime');

            expect($result)->toBeNull();
        });

        it('returns null for a missing png', function () {
            $service = new ThumbnailService;
            $result = $service->generateThumbnail('media/test.png', 'image/png');

            expect($result)->toBeNull();
        });

        it('returns null for a missing jpeg', function () {
            $service = new ThumbnailService;
            $result = $service->generateThumbnail('media/test.jpg', 'image/jpeg');

            expect($result)->toBeNull();
        });

        it('makes a 400x400 thumbnail for a jpeg', function () {
            $image = imagecreatetruecolor(800, 200);
            ob_start();
            imagejpeg($image);
            Storage::disk('public')->put('media/wide photo-1.jpg', ob_get_clean());
            imagedestroy($image);

            $result = (new ThumbnailService)->generateThumbnail('media/wide photo-1.jpg', 'image/jpeg');

            expect($result)->toBe('thumbnails/wide photo-1_thumb.jpg')
                ->and(array_slice(getimagesize(Storage::disk('public')->path($result)), 0, 2))->toBe([400, 400]);
        })->skip($noImageTool, 'neither ImageMagick nor ffmpeg installed');

        it('does not render PostScript named like a jpeg', function () {
            Storage::disk('public')->put('media/page-1.jpg', "%!PS\nnewpath 0 0 moveto 10 10 lineto stroke showpage\n");

            expect((new ThumbnailService)->generateThumbnail('media/page-1.jpg', 'image/jpeg'))->toBeNull()
                ->and(Storage::disk('public')->exists('thumbnails/page-1_thumb.jpg'))->toBeFalse();
        });

        it('does not render an SVG named like a jpeg', function () {
            Storage::disk('public')->put('media/drawing-1.jpg', '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>');

            expect((new ThumbnailService)->generateThumbnail('media/drawing-1.jpg', 'image/jpeg'))->toBeNull()
                ->and(Storage::disk('public')->exists('thumbnails/drawing-1_thumb.jpg'))->toBeFalse();
        });

        it('makes a thumbnail for a png named like a jpeg', function () {
            $image = imagecreatetruecolor(50, 50);
            ob_start();
            imagepng($image);
            Storage::disk('public')->put('media/really png-1.jpg', ob_get_clean());
            imagedestroy($image);

            expect((new ThumbnailService)->generateThumbnail('media/really png-1.jpg', 'image/jpeg'))
                ->toBe('thumbnails/really png-1_thumb.jpg');
        })->skip($noImageTool, 'neither ImageMagick nor ffmpeg installed');
    });

    describe('deleteThumbnail', function () {
        it('deletes existing thumbnail', function () {
            Storage::disk('public')->put('thumbnails/test_thumb.jpg', 'fake content');

            $service = new ThumbnailService;
            $service->deleteThumbnail('thumbnails/test_thumb.jpg');

            Storage::disk('public')->assertMissing('thumbnails/test_thumb.jpg');
        });

        it('handles null thumbnail path gracefully', function () {
            $service = new ThumbnailService;
            $service->deleteThumbnail(null);

            // No exception thrown
            expect(true)->toBeTrue();
        });

        it('handles non-existent thumbnail gracefully', function () {
            $service = new ThumbnailService;
            $service->deleteThumbnail('thumbnails/nonexistent.jpg');

            // No exception thrown
            expect(true)->toBeTrue();
        });

        it('handles empty string thumbnail path', function () {
            $service = new ThumbnailService;
            $service->deleteThumbnail('');

            // No exception thrown
            expect(true)->toBeTrue();
        });
    });
});
