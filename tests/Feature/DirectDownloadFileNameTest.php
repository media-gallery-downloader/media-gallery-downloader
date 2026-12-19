<?php

use App\Models\Media;
use App\Services\Download\DirectDownloadHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

// A link without a path (https://example.com/) carries no file name, so the
// server names the file. That name is whatever the server says: it must never
// decide where the download is written, and asking for it must not reach an
// address the download itself would refuse.

/**
 * Start a local web server that answers each path with the given response.
 *
 * @param  array<string, array{status?: int, headers?: list<string>, body?: string}>  $responses
 */
function serveResponses(string $dir, array $responses): array
{
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/responses.json', json_encode($responses));
    file_put_contents($dir.'/router.php', <<<'ROUTER'
        <?php
        file_put_contents(__DIR__.'/hits', $_SERVER['REQUEST_URI']."\n", FILE_APPEND);
        $response = json_decode(file_get_contents(__DIR__.'/responses.json'), true)[$_SERVER['REQUEST_URI']];
        foreach ($response['headers'] ?? [] as $header) {
            header($header);
        }
        http_response_code($response['status'] ?? 200);
        echo base64_decode($response['body'] ?? '');
        ROUTER);

    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:0', $dir.'/router.php']);
    $server->start();
    $started = $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));
    preg_match('#http://127\.0\.0\.1:(\d+)#', $server->getErrorOutput().$server->getOutput(), $match);
    expect($started)->toBeTrue()->and((int) ($match[1] ?? 0))->toBeGreaterThan(0);

    return [$server, "http://127.0.0.1:{$match[1]}"];
}

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    config(['mgd.downloads.block_private_hosts' => false]);

    // The smallest thing file(1) calls an mp4: an ftyp box, then an empty moov.
    $this->video = base64_encode("\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08moov");
    $this->name = 'named-by-server-'.uniqid();
    $this->serverDir = sys_get_temp_dir().'/mgd_server_'.uniqid();
    $this->serve = function (array $responses): string {
        [$this->server, $address] = serveResponses($this->serverDir, $responses);

        return $address;
    };
    $this->hits = fn (): array => file($this->serverDir.'/hits', FILE_IGNORE_NEW_LINES);
});

afterEach(function () {
    $this->server->stop(0);
    File::deleteDirectory($this->serverDir);
    File::delete(storage_path("app/temp/{$this->name}.mp4"));
});

it('never writes outside the download folder, whatever name the server gives', function () {
    $address = ($this->serve)(['/' => [
        'headers' => ["Content-Disposition: attachment; filename=\"../{$this->name}.mp4\""],
        'body' => $this->video,
    ]]);

    $media = (new DirectDownloadHandler)->download($address, 'id');

    expect(storage_path("app/temp/{$this->name}.mp4"))->not->toBeFile()
        ->and($media->name)->toBe($this->name)
        ->and($media->file_name)->toStartWith($this->name)->toEndWith('.mp4');
});

it('takes the name from where a redirect ends', function () {
    $address = ($this->serve)([
        '/' => [
            'status' => 302,
            'headers' => ['Location: /?final', 'Content-Disposition: attachment; filename="redirect.mp4"'],
        ],
        '/?final' => [
            'headers' => ["Content-Disposition: attachment; filename=\"{$this->name}.mp4\""],
            'body' => $this->video,
        ],
    ]);

    expect((new DirectDownloadHandler)->download($address, 'id')->name)->toBe($this->name);
});

it('does not follow a redirect to a refused address to learn the name', function () {
    $address = ($this->serve)([
        '/' => ['status' => 302, 'headers' => ['Location: /internal']],
        '/internal' => ['body' => $this->video],
    ]);

    // Stands in for a public site redirecting to a private address.
    $handler = new class extends DirectDownloadHandler
    {
        protected function assertPublicUrl(string $url): void
        {
            if (str_contains($url, '/internal')) {
                throw new Exception('Refusing to download from a private or reserved address.');
            }
        }
    };

    expect(fn () => $handler->download($address, 'id'))->toThrow(Exception::class, 'Refusing to download')
        ->and(($this->hits)())->toBe(['/'])
        ->and(Media::count())->toBe(0);
});

it('falls back to the content type for a file the server does not name', function (string $contentType) {
    $address = ($this->serve)(['/' => ['headers' => ["Content-Type: {$contentType}"], 'body' => $this->video]]);

    $media = (new DirectDownloadHandler)->download($address, 'id');

    expect($media->name)->toBe(md5($address))->and($media->file_name)->toEndWith('.mp4');
})->with(['video/mp4', 'video/mp4; charset=binary']);

it('never stores a file the web server would run', function () {
    // A real video's first bytes, then PHP: the contents pass as a video.
    $address = ($this->serve)(["/{$this->name}.php" => [
        'body' => base64_encode(base64_decode($this->video).'<?php echo "ran";'),
    ]]);

    $media = (new DirectDownloadHandler)->download("{$address}/{$this->name}.php", 'id');

    expect($media->file_name)->toStartWith($this->name)->toEndWith('.mp4')
        ->and(Storage::disk('public')->allFiles())->toBe([$media->path]);
});

it('keeps naming a file after the link when the link has a name', function () {
    $address = ($this->serve)(["/{$this->name}.mp4" => [
        'headers' => ['Content-Disposition: attachment; filename="other.mp4"'],
        'body' => $this->video,
    ]]);

    expect((new DirectDownloadHandler)->download("{$address}/{$this->name}.mp4", 'id')->name)->toBe($this->name);
});
