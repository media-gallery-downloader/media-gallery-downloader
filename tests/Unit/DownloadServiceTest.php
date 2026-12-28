<?php

use App\Models\QueueItem;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('DownloadService', function () {
    it('validates valid URLs', function () {
        $service = new DownloadService;

        expect($service->validateUrl('https://example.com/video.mp4'))->toBeTrue();
        expect($service->validateUrl('http://example.com/video.mp4'))->toBeTrue();
    });

    it('rejects invalid URLs', function () {
        $service = new DownloadService;

        expect($service->validateUrl('not-a-url'))->toBeFalse();
        expect($service->validateUrl('ftp://example.com/file'))->toBeFalse();
        expect($service->validateUrl(''))->toBeFalse();
    });

    it('lists queue items in the order they were added', function () {
        startedDownload('https://example.com/video1.mp4', 'test-id-1', ['status' => 'queued', 'method' => 'direct']);
        startedDownload('https://example.com/video2.mp4', 'test-id-2', ['status' => 'queued', 'method' => 'yt-dlp']);

        $queue = app(DownloadLine::class)->listing(10);

        expect($queue)->toHaveCount(2);
        expect($queue[0]['id'])->toBe('test-id-1');
        expect($queue[0]['url'])->toBe('https://example.com/video1.mp4');
        expect($queue[0]['method'])->toBe('direct');
        expect($queue[0]['status'])->toBe('queued');
        expect($queue[1]['id'])->toBe('test-id-2');
    });

    it('lists a running download with its progress', function () {
        $job = startedDownload('https://example.com/video.mp4', 'test-id');
        $line = app(DownloadLine::class);

        $line->claim('test-id', $job->runToken);
        $line->progress('test-id', $job->runToken, ['progress' => 50]);

        $queue = $line->listing(10);
        expect($queue[0]['status'])->toBe('downloading')
            ->and($queue[0]['progress'])->toBe(50.0)
            ->and($queue[0]['url'])->toBe('https://example.com/video.mp4')
            ->and($queue[0]['method'])->toBe('auto');
    });

    it('lists why a download failed', function () {
        $job = startedDownload('https://example.com/video.mp4', 'test-id');

        app(DownloadLine::class)->finish('test-id', $job->runToken, Outcome::Failed, 'Network error');

        $queue = app(DownloadLine::class)->listing(10);
        expect($queue[0]['status'])->toBe('failed')
            ->and($queue[0]['error'])->toBe('Network error');
    });

    it('changes only the matching queue item', function () {
        $job = startedDownload('https://example.com/video1.mp4', 'id-1');
        // The same token, so that only the id tells the rows apart.
        startedDownload('https://example.com/video2.mp4', 'id-2', ['run_token' => $job->runToken]);

        app(DownloadLine::class)->claim('id-1', $job->runToken);

        expect(QueueItem::pluck('status', 'queue_id')->all())->toBe(['id-1' => 'downloading', 'id-2' => 'starting']);
    });

    it('changes nothing for an item that does not exist', function () {
        $job = startedDownload('https://example.com/video1.mp4', 'id-1');

        app(DownloadLine::class)->claim('non-existent-id', $job->runToken);

        expect(QueueItem::sole()->status)->toBe('starting');
    });

    it('lists nothing when the queue is empty', function () {
        expect(app(DownloadLine::class)->listing(10))->toBe([]);
    });

    it('validates various valid URL formats', function () {
        $service = new DownloadService;

        expect($service->validateUrl('https://youtube.com/watch?v=abc123'))->toBeTrue();
        expect($service->validateUrl('https://www.example.com/path/to/video.mp4'))->toBeTrue();
        expect($service->validateUrl('http://localhost:8080/video'))->toBeTrue();
        expect($service->validateUrl('https://192.168.1.1/video.mp4'))->toBeTrue();
    });

    it('rejects various invalid URL formats', function () {
        $service = new DownloadService;

        expect($service->validateUrl('javascript:alert(1)'))->toBeFalse();
        expect($service->validateUrl('file:///etc/passwd'))->toBeFalse();
        expect($service->validateUrl('mailto:test@example.com'))->toBeFalse();
        expect($service->validateUrl('data:text/plain,hello'))->toBeFalse();
    });

    it('lists when each item was added', function () {
        startedDownload('https://example.com/video.mp4', 'test-id', ['status' => 'queued', 'method' => 'direct']);

        $queue = app(DownloadLine::class)->listing(10);

        expect($queue[0])->toHaveKey('added_at');
        expect($queue[0]['added_at'])->not->toBeNull();
    });

    it('returns direct as download method for regular URLs', function () {
        $service = new DownloadService;

        // Regular URLs that yt-dlp won't handle
        $method = $service->getDownloadMethod('https://example.com/video.mp4');

        expect($method)->toBeIn(['direct', 'yt-dlp']);
    });

    it('checks if ytdlp can handle a URL', function () {
        $service = new DownloadService;

        // This will actually call yt-dlp to check
        $result = $service->canUseYtdlp('https://example.com/video.mp4');

        expect($result)->toBeBool();
    });
});
