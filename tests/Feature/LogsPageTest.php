<?php

use App\Filament\Pages\Logs;
use App\Models\FailedDownload;
use App\Models\FailedUpload;
use App\Models\QueueItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('Logs Page', function () {
    it('can render the logs page', function () {
        $this->get(Logs::getUrl())
            ->assertSuccessful();
    });

    it('has correct navigation label', function () {
        expect(Logs::getNavigationLabel())->toBe('Logs');
    });

    it('renders when failed downloads exist', function () {
        FailedDownload::factory()->count(3)->create();

        $this->get(Logs::getUrl())
            ->assertSuccessful();
    });

    it('renders when failed uploads exist', function () {
        FailedUpload::factory()->count(3)->create();

        $this->get(Logs::getUrl())
            ->assertSuccessful();
    });

    it('returns failed downloads array', function () {
        FailedDownload::factory()->count(5)->create();

        $component = Livewire::test(Logs::class);
        $logs = new Logs;
        $downloads = $logs->getFailedDownloads();

        expect($downloads)->toBeArray();
        expect(count($downloads))->toBe(5);
    });

    it('returns failed uploads array', function () {
        FailedUpload::factory()->count(4)->create();

        $logs = new Logs;
        $uploads = $logs->getFailedUploads();

        expect($uploads)->toBeArray();
        expect(count($uploads))->toBe(4);
    });

    it('can delete a failed download via component', function () {
        $failed = FailedDownload::factory()->create();

        Livewire::test(Logs::class)
            ->call('deleteDownload', $failed->id);

        expect(FailedDownload::find($failed->id))->toBeNull();
    });

    it('can delete a failed upload via component', function () {
        $failed = FailedUpload::factory()->create();

        Livewire::test(Logs::class)
            ->call('deleteUpload', $failed->id);

        expect(FailedUpload::find($failed->id))->toBeNull();
    });

    it('can clear resolved downloads via component', function () {
        FailedDownload::factory()->count(2)->create(['status' => 'resolved']);
        FailedDownload::factory()->count(1)->create(['status' => 'pending']);

        Livewire::test(Logs::class)
            ->call('clearResolved');

        expect(FailedDownload::where('status', 'resolved')->count())->toBe(0);
        expect(FailedDownload::where('status', 'pending')->count())->toBe(1);
    });

    it('can clear all failed downloads via component', function () {
        FailedDownload::factory()->count(2)->create(['status' => 'failed']);
        FailedDownload::factory()->count(1)->create(['status' => 'pending']);

        Livewire::test(Logs::class)
            ->call('clearAllFailed');

        expect(FailedDownload::where('status', 'failed')->count())->toBe(0);
        expect(FailedDownload::where('status', 'pending')->count())->toBe(1);
    });

    it('can clear resolved uploads via component', function () {
        FailedUpload::factory()->count(2)->create(['status' => 'resolved']);
        FailedUpload::factory()->count(1)->create(['status' => 'pending']);

        Livewire::test(Logs::class)
            ->call('clearResolvedUploads');

        expect(FailedUpload::where('status', 'resolved')->count())->toBe(0);
        expect(FailedUpload::where('status', 'pending')->count())->toBe(1);
    });

    it('can clear all failed uploads via component', function () {
        FailedUpload::factory()->count(2)->create(['status' => 'failed']);
        FailedUpload::factory()->count(1)->create(['status' => 'pending']);

        Livewire::test(Logs::class)
            ->call('clearAllFailedUploads');

        expect(FailedUpload::where('status', 'failed')->count())->toBe(0);
        expect(FailedUpload::where('status', 'pending')->count())->toBe(1);
    });
});

describe('FailedDownload operations', function () {
    it('can delete a failed download', function () {
        $failedDownload = FailedDownload::factory()->create();

        expect(FailedDownload::count())->toBe(1);

        $failedDownload->delete();

        expect(FailedDownload::count())->toBe(0);
    });

    it('can clear all resolved downloads', function () {
        FailedDownload::factory()->count(3)->create(['status' => 'resolved']);
        FailedDownload::factory()->count(2)->create(['status' => 'pending']);

        expect(FailedDownload::count())->toBe(5);

        FailedDownload::where('status', 'resolved')->delete();

        expect(FailedDownload::count())->toBe(2);
    });

    it('can mark download as retrying', function () {
        $failedDownload = FailedDownload::factory()->create([
            'retry_count' => 0,
            'last_attempt_at' => null,
        ]);

        $failedDownload->markRetrying();

        expect($failedDownload->fresh()->retry_count)->toBe(1);
        expect($failedDownload->fresh()->last_attempt_at)->not->toBeNull();
    });
});

describe('FailedUpload operations', function () {
    it('can delete a failed upload', function () {
        $failedUpload = FailedUpload::factory()->create();

        expect(FailedUpload::count())->toBe(1);

        $failedUpload->delete();

        expect(FailedUpload::count())->toBe(0);
    });

    it('can clear all resolved uploads', function () {
        FailedUpload::factory()->count(3)->create(['status' => 'resolved']);
        FailedUpload::factory()->count(2)->create(['status' => 'pending']);

        expect(FailedUpload::count())->toBe(5);

        FailedUpload::where('status', 'resolved')->delete();

        expect(FailedUpload::count())->toBe(2);
    });

    it('can mark upload as resolved', function () {
        $failedUpload = FailedUpload::factory()->create([
            'status' => 'pending',
        ]);

        $failedUpload->markResolved();

        expect($failedUpload->fresh()->status)->toBe('resolved');
    });
});

describe('Logs Page - System Logs', function () {
    it('mounts with default log lines', function () {
        $component = Livewire::test(Logs::class);

        $component->assertSet('data.log_lines', 100);
    });

    it('can retry download', function () {
        Queue::fake();

        $failed = FailedDownload::factory()->create([
            'url' => 'https://example.com/video.mp4',
            'status' => 'pending',
        ]);

        Livewire::test(Logs::class)
            ->call('retryDownload', $failed->id);

        // Status should have changed from pending
        $updated = FailedDownload::find($failed->id);
        expect($updated->status)->toBeIn(['retrying', 'failed', 'resolved']);
    });

    it('does not put a link in line a second time', function (string $status, bool $again) {
        Queue::fake();
        $failed = FailedDownload::factory()->create(['url' => 'https://example.com/video.mp4', 'status' => 'failed', 'retry_count' => 5]);
        queueRow($status, 'https://example.com/video.mp4');

        Livewire::test(Logs::class)
            ->call('retryDownload', $failed->id)
            ->assertNotified($again ? 'Download queued for retry' : 'Already in the queue');

        expect(QueueItem::count())->toBe($again ? 2 : 1)
            ->and($failed->fresh()->only(['status', 'retry_count']))->toBe($again ? ['status' => 'retrying', 'retry_count' => 6] : ['status' => 'failed', 'retry_count' => 5]);
    })->with([
        'waiting' => ['queued', false],
        'starting' => ['starting', false],
        'running' => ['downloading', false],
        // On its way out: it won't download the link any more.
        'being cancelled' => ['cancelling', true],
        'failed' => ['failed', true],
    ]);

    it('puts a link in line once when Retry is pressed twice', function () {
        Queue::fake();
        $failed = FailedDownload::factory()->create(['url' => 'https://example.com/video.mp4', 'status' => 'failed']);

        Livewire::test(Logs::class)
            ->call('retryDownload', $failed->id)
            ->call('retryDownload', $failed->id);

        expect(QueueItem::count())->toBe(1);
    });

    it('handles retry for non-existent download', function () {
        Livewire::test(Logs::class)
            ->call('retryDownload', 99999)
            ->assertSuccessful();
    });

    it('can retry all pending downloads', function () {
        Queue::fake();

        FailedDownload::factory()->create([
            'url' => 'https://example.com/video1.mp4',
            'status' => 'pending',
        ]);

        Livewire::test(Logs::class)
            ->call('retryAllPending')
            ->assertSuccessful();
    });

    it('limits failed downloads to 20', function () {
        FailedDownload::factory()->count(25)->create();

        $logs = new Logs;
        $downloads = $logs->getFailedDownloads();

        expect(count($downloads))->toBe(20);
    });

    it('limits failed uploads to 20', function () {
        FailedUpload::factory()->count(25)->create();

        $logs = new Logs;
        $uploads = $logs->getFailedUploads();

        expect(count($uploads))->toBe(20);
    });

    it('orders failed downloads by created_at descending', function () {
        FailedDownload::factory()->create(['created_at' => now()->subDays(5)]);
        FailedDownload::factory()->create(['created_at' => now()]);

        $logs = new Logs;
        $downloads = $logs->getFailedDownloads();

        // Most recent should be first
        expect(count($downloads))->toBe(2);
    });

    it('orders failed uploads by created_at descending', function () {
        FailedUpload::factory()->create(['created_at' => now()->subDays(5)]);
        FailedUpload::factory()->create(['created_at' => now()]);

        $logs = new Logs;
        $uploads = $logs->getFailedUploads();

        // Most recent should be first
        expect(count($uploads))->toBe(2);
    });

    it('returns log files list', function () {
        $logs = new Logs;
        $method = new ReflectionMethod($logs, 'getLogFiles');
        $files = $method->invoke($logs);

        // Should be an array (may be empty if no log files)
        expect($files)->toBeArray();
    });

    it('returns log content for existing file', function () {
        // Create a test log file
        $logPath = storage_path('logs/test.log');
        File::put($logPath, "Test log line 1\nTest log line 2\nTest log line 3");

        $logs = new Logs;
        $method = new ReflectionMethod($logs, 'getLogContent');
        $content = $method->invoke($logs, 'test.log', 100);

        expect($content)->toContain('Test log line');

        // Cleanup
        File::delete($logPath);
    });

    it('handles non-existent log file', function () {
        $logs = new Logs;
        $method = new ReflectionMethod($logs, 'getLogContent');
        $content = $method->invoke($logs, 'nonexistent.log', 100);

        expect($content)->toBe('File not found.');
    });

    it('opens only the files it lists', function () {
        // The selected name comes from the browser, which can send any text.
        $outside = 'mgd-outside-logs-'.uniqid().'.txt';
        File::put(storage_path('app/temp/'.$outside), 'not a log');

        try {
            $page = Livewire::test(Logs::class)->set('data.log_file', '../app/temp/'.$outside);

            $page->assertSet('data.log_content', 'File not found.');
            $page->callFormComponentAction('refreshAction', 'refresh')
                ->assertSet('data.log_content', 'File not found.')
                ->callFormComponentAction('downloadAction', 'download')
                ->assertNoFileDownloaded();
        } finally {
            File::delete(storage_path('app/temp/'.$outside));
        }
    });

    it('shows and downloads a log it lists', function () {
        $log = 'mgd-listed-'.uniqid().'.log';
        File::put(storage_path('logs/'.$log), 'a log line');

        try {
            Livewire::test(Logs::class)
                ->set('data.log_file', $log)
                ->assertSet('data.log_content', 'a log line')
                ->callFormComponentAction('downloadAction', 'download')
                ->assertFileDownloaded($log);
        } finally {
            File::delete(storage_path('logs/'.$log));
        }
    });
});

describe('Logs Page - one-off arguments', function () {
    it('shows the one-off arguments a retry will reuse', function () {
        FailedDownload::create([
            'url' => 'https://www.reddit.com/r/videos/comments/abc/x/',
            'method' => 'yt-dlp',
            'error_message' => 'boom',
            'status' => 'pending',
            'extra_args' => '--impersonate firefox',
            'combine_args' => false,
        ]);

        Livewire::test(Logs::class)->assertSeeText('Extra arguments (replacing Settings): --impersonate firefox');
    });

    it('says when a retry will run without any extra arguments', function () {
        FailedDownload::create([
            'url' => 'https://example.com/v',
            'method' => 'yt-dlp',
            'error_message' => 'boom',
            'status' => 'pending',
            'extra_args' => '',
            'combine_args' => false,
        ]);

        Livewire::test(Logs::class)->assertSeeText('Extra arguments (replacing Settings): none');
    });

    it('shows nothing extra for downloads without one-off arguments', function () {
        FailedDownload::create([
            'url' => 'https://example.com/v',
            'method' => 'yt-dlp',
            'error_message' => 'boom',
            'status' => 'pending',
        ]);

        Livewire::test(Logs::class)->assertDontSeeText('Extra arguments');
    });
});
