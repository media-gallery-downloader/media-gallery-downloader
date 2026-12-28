<?php

use App\Services\Download\DirectDownloadHandler;
use App\Support\Cancellation;
use App\Support\DownloadCancelledException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function assertPublicUrl(string $url): void
{
    $handler = new DirectDownloadHandler;
    $method = new ReflectionMethod($handler, 'assertPublicUrl');
    $method->setAccessible(true);
    $method->invoke($handler, $url);
}

describe('DirectDownloadHandler SSRF guard', function () {
    it('rejects loopback, link-local and private addresses', function (string $url) {
        expect(fn () => assertPublicUrl($url))->toThrow(Exception::class);
    })->with([
        'loopback v4' => 'http://127.0.0.1/file.mp4',
        'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
        'private 10/8' => 'http://10.0.0.5/file.mp4',
        'private 192.168' => 'http://192.168.1.10/file.mp4',
        'private 172.16' => 'http://172.16.5.5/file.mp4',
        'loopback v6' => 'http://[::1]/file.mp4',
        'no host' => 'file:///etc/passwd',
    ]);

    it('allows a public IP literal', function () {
        expect(fn () => assertPublicUrl('https://8.8.8.8/file.mp4'))->not->toThrow(Exception::class);
    });

    it('can be disabled via config', function () {
        config(['mgd.downloads.block_private_hosts' => false]);

        expect(fn () => assertPublicUrl('http://127.0.0.1/file.mp4'))->not->toThrow(Exception::class);
    });
});

describe('DirectDownloadHandler storage', function () {
    it('still refuses an image from the direct-download fallback', function () {
        Storage::fake('public');
        $file = sys_get_temp_dir().'/mgd-direct-'.uniqid().'.jpg';
        $image = imagecreatetruecolor(8, 8);
        imagejpeg($image, $file);
        imagedestroy($image);

        $handler = new DirectDownloadHandler;
        $method = new ReflectionMethod($handler, 'storeAndCreateMedia');

        expect(fn () => $method->invoke($handler, $file, 'Photo', 'https://example.com/p.jpg', 'image/jpeg'))
            ->toThrow(Exception::class, 'not a video file');

        @unlink($file);
    });
});

it('reports a cancel as one, not as the failed request it causes', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 42: Callback aborted'));
    // No run token, so not (or no longer) a running download.
    app()->instance(Cancellation::class, Cancellation::for('dl-1', ''));
    $download = new ReflectionMethod(DirectDownloadHandler::class, 'downloadFile');

    expect(fn () => $download->invoke(new DirectDownloadHandler, 'https://example.com/v.mp4', storage_path('framework/testing/never-written')))
        ->toThrow(DownloadCancelledException::class);
});
