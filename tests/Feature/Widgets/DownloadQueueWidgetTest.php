<?php

use App\Filament\Widgets\DownloadQueueWidget;
use App\Models\QueueItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Clear download queue cache to ensure test isolation
    Cache::forget('download_queue');
});

describe('DownloadQueueWidget', function () {
    it('renders successfully', function () {
        Livewire::test(DownloadQueueWidget::class)
            ->assertSuccessful();
    });

    it('returns queue data structure', function () {
        $widget = new DownloadQueueWidget;
        $data = $widget->getQueueData();

        expect($data)->toHaveKey('items');
        expect($data)->toHaveKey('stats');
        expect($data['stats'])->toHaveKey('pending');
        expect($data['stats'])->toHaveKey('downloading');
        expect($data['stats'])->toHaveKey('completed');
        expect($data['stats'])->toHaveKey('failed');
        expect($data['stats'])->toHaveKey('total');
    });

    it('shows empty queue by default', function () {
        $widget = new DownloadQueueWidget;
        $data = $widget->getQueueData();

        expect($data['stats']['total'])->toBe(0);
        expect($data['items'])->toBe([]);
    });

    it('shows queue items when downloads exist', function () {
        queueRow('queued', 'https://example.com/video1.mp4', 'test-id-1');
        queueRow('queued', 'https://example.com/video2.mp4', 'test-id-2');

        $widget = new DownloadQueueWidget;
        $data = $widget->getQueueData();

        expect($data['stats']['total'])->toBe(2);
        expect($data['stats']['pending'])->toBe(2);
    });

    it('counts different statuses correctly', function () {
        queueRow('downloading', 'https://example.com/video1.mp4', 'test-id-1');
        queueRow('completed', 'https://example.com/video2.mp4', 'test-id-2');

        $widget = new DownloadQueueWidget;
        $data = $widget->getQueueData();

        expect($data['stats']['downloading'])->toBe(1);
        expect($data['stats']['completed'])->toBe(1);
    });

    it('counts a download that starts as downloading, but not one being cancelled', function () {
        queueRow('starting');
        queueRow('downloading');
        queueRow('cancelling');
        queueRow('queued');

        expect((new DownloadQueueWidget)->getQueueData()['stats'])
            ->toBe(['pending' => 1, 'downloading' => 2, 'completed' => 0, 'failed' => 0, 'total' => 4]);
    });

    it('labels a download that starts or is being cancelled', function (string $status, string $label) {
        queueRow($status);

        Livewire::test(DownloadQueueWidget::class)->assertSee($label);
    })->with([
        ['starting', 'Starting'],
        ['cancelling', 'Cancelling'],
    ]);

    it('shows the running downloads first, then those that ended, then the next ones in line', function () {
        foreach (range(1, 60) as $i) {
            queueRow('queued', id: "waiting-{$i}");
        }
        queueRow('failed', id: 'failed');
        queueRow('downloading', id: 'running');

        $loaded = 0;
        QueueItem::retrieved(function () use (&$loaded) {
            $loaded++;
        });

        expect(array_column((new DownloadQueueWidget)->getQueueData()['items'], 'id'))
            ->toBe(['running', 'failed', ...array_map(fn (int $i): string => "waiting-{$i}", range(1, 8))])
            ->and($loaded)->toBeLessThan(60);
    });

    it('shows an address without its scheme and www., and the whole of it as a title', function () {
        queueRow('queued', 'https://www.clips.example/1');

        Livewire::test(DownloadQueueWidget::class)
            ->assertSeeHtmlInOrder(['title="https://www.clips.example/1"', '>clips.example/1<']);
    });

    it('limits displayed items to 10', function () {
        // Add 15 items to queue
        for ($i = 1; $i <= 15; $i++) {
            queueRow('queued', "https://example.com/video{$i}.mp4", "test-id-{$i}");
        }

        $widget = new DownloadQueueWidget;
        $data = $widget->getQueueData();

        expect($data['stats']['total'])->toBe(15);
        expect(count($data['items']))->toBe(10);
    });

    it('can clear completed downloads', function () {
        queueRow('completed', 'https://example.com/video1.mp4', 'test-id-1');
        queueRow('queued', 'https://example.com/video2.mp4', 'test-id-2');

        Livewire::test(DownloadQueueWidget::class)
            ->call('clearCompleted');

        expect(QueueItem::where('status', 'completed')->count())->toBe(0);
    });

    it('shows album progress in the queue', function () {
        queueRow('downloading', 'https://imgur.com/a/abc123', 'album-1', ['meta' => ['method' => 'gallery-dl', 'album_progress' => '3 of 12']]);

        Livewire::test(DownloadQueueWidget::class)
            ->assertSee('gallery-dl')
            ->assertSee('3 of 12');
    });

    it('shows an already downloaded album as skipped without a retry button', function () {
        queueRow('skipped', 'https://imgur.com/a/abc123', 'album-2', ['meta' => ['error' => 'Already downloaded as album "Trip"']]);

        Livewire::test(DownloadQueueWidget::class)
            ->assertSee('Skipped')
            ->assertSee('Already downloaded as album')
            ->assertDontSeeHtml('retryFailed');
    });

    it('can retry failed downloads', function () {
        Queue::fake();

        queueRow('failed', 'https://example.com/video1.mp4', 'test-id-1', ['meta' => ['error' => 'Connection timeout']]);

        // Retry will create a new download job
        Livewire::test(DownloadQueueWidget::class)
            ->call('retryFailed', 'test-id-1');

        // The original failed item should be removed from queue
        expect(QueueItem::firstWhere('queue_id', 'test-id-1'))->toBeNull();
    });

    it('does not put a link in line that already is, by its automatic retry', function () {
        Queue::fake();
        queueRow('failed', 'https://example.com/video1.mp4', 'test-id-1');
        queueRow('queued', 'https://example.com/video1.mp4', 'retry');

        Livewire::test(DownloadQueueWidget::class)
            ->call('retryFailed', 'test-id-1')
            ->assertNotified('Already in the queue');

        expect(QueueItem::orderBy('id')->pluck('queue_id')->all())->toBe(['test-id-1', 'retry']);
    });

    it('does not retry non-failed downloads', function () {
        queueRow('downloading', 'https://example.com/video1.mp4', 'test-id-1');

        $widget = new DownloadQueueWidget;
        $widget->retryFailed('test-id-1');

        // Item should still exist as downloading
        expect(QueueItem::firstWhere('queue_id', 'test-id-1')->status)->toBe('downloading');
    });

    it('handles retry for non-existent downloads', function () {
        $widget = new DownloadQueueWidget;

        // Should not throw an error
        $widget->retryFailed('non-existent-id');

        expect(true)->toBeTrue(); // Test passed if no exception
    });

    it('preserves queued items when clearing completed', function () {
        queueRow('completed', 'https://example.com/video1.mp4', 'test-id-1');
        queueRow('queued', 'https://example.com/video2.mp4', 'test-id-2');

        Livewire::test(DownloadQueueWidget::class)
            ->call('clearCompleted');

        $item = QueueItem::sole();
        expect($item->queue_id)->toBe('test-id-2');
        expect($item->status)->toBe('queued');
    });
});
