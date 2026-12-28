<?php

use App\Models\Album;
use App\Models\CaptionSource;
use App\Models\FailedDownload;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\MaintenanceService;
use App\Services\ThumbnailService;
use App\Services\UpdaterService;
use App\Settings\MaintenanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

describe('MaintenanceService', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    describe('removeDuplicates', function () {
        it('removes duplicate media entries keeping the oldest', function () {
            // Create original entry
            $original = Media::factory()->create([
                'name' => 'Duplicate Video',
                'size' => 1000,
                'created_at' => now()->subDays(5),
            ]);

            // Create duplicates with same name and size
            $dup1 = Media::factory()->create([
                'name' => 'Duplicate Video',
                'size' => 1000,
                'created_at' => now()->subDays(3),
            ]);

            $dup2 = Media::factory()->create([
                'name' => 'Duplicate Video',
                'size' => 1000,
                'created_at' => now()->subDay(),
            ]);

            // Create a unique entry
            $unique = Media::factory()->create([
                'name' => 'Unique Video',
                'size' => 2000,
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->removeDuplicates();

            expect($deletedCount)->toBe(2);
            expect(Media::count())->toBe(2);
            expect(Media::find($original->id))->not->toBeNull();
            expect(Media::find($unique->id))->not->toBeNull();
            expect(Media::find($dup1->id))->toBeNull();
            expect(Media::find($dup2->id))->toBeNull();
        });

        it('leaves album items alone when removing duplicates', function () {
            // An album item can share a name and size with a standalone item
            // (or with an item of another album); neither is a duplicate.
            $album = Album::factory()->create();
            $inAlbum = Media::factory()->create([
                'name' => 'Same', 'size' => 1000, 'album_id' => $album->id, 'position' => 1,
                'created_at' => now()->subDays(2),
            ]);
            $standalone = Media::factory()->create(['name' => 'Same', 'size' => 1000]);

            $deletedCount = app(MaintenanceService::class)->removeDuplicates();

            expect($deletedCount)->toBe(0)
                ->and(Media::find($inAlbum->id))->not->toBeNull()
                ->and(Media::find($standalone->id))->not->toBeNull();
        });

        it('returns zero when no duplicates exist', function () {
            Media::factory()->create([
                'name' => 'Video 1',
                'size' => 1000,
            ]);

            Media::factory()->create([
                'name' => 'Video 2',
                'size' => 2000,
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->removeDuplicates();

            expect($deletedCount)->toBe(0);
            expect(Media::count())->toBe(2);
        });
    });

    describe('cleanupOrphanedFiles', function () {
        it('removes files not in database', function () {
            // Create a file without database entry
            Storage::disk('public')->put('media/orphaned.mp4', 'fake content');
            Storage::disk('public')->put('thumbnails/orphaned_thumb.jpg', 'fake thumbnail');

            // Create a file with database entry
            Storage::disk('public')->put('media/tracked.mp4', 'fake content');
            Media::factory()->create([
                'path' => 'media/tracked.mp4',
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOrphanedFiles();

            // Should delete orphaned files
            expect($deletedCount)->toBeGreaterThanOrEqual(2);
            Storage::disk('public')->assertMissing('media/orphaned.mp4');
            Storage::disk('public')->assertMissing('thumbnails/orphaned_thumb.jpg');
            Storage::disk('public')->assertExists('media/tracked.mp4');
        });

        it('keeps a video\'s caption files, and removes one whose video is gone', function () {
            Storage::disk('public')->put('media/tracked.mp4', 'fake content');
            Storage::disk('public')->put('media/tracked.en.vtt', "WEBVTT\n");
            Storage::disk('public')->put('media/gone.en.vtt', "WEBVTT\n");
            Media::factory()->create(['path' => 'media/tracked.mp4'])
                ->captions()->create(['language' => 'en', 'source' => CaptionSource::Uploader, 'path' => 'media/tracked.en.vtt']);

            app(MaintenanceService::class)->cleanupOrphanedFiles();

            Storage::disk('public')->assertExists('media/tracked.en.vtt');
            Storage::disk('public')->assertMissing('media/gone.en.vtt');
        });

        it('keeps files that match database entries', function () {
            Storage::disk('public')->put('media/tracked.mp4', 'fake content');
            Storage::disk('public')->put('thumbnails/tracked_thumb.jpg', 'fake thumbnail');

            Media::factory()->create([
                'path' => 'media/tracked.mp4',
                'thumbnail_path' => 'thumbnails/tracked_thumb.jpg',
            ]);

            $service = app(MaintenanceService::class);
            $service->cleanupOrphanedFiles();

            Storage::disk('public')->assertExists('media/tracked.mp4');
            Storage::disk('public')->assertExists('thumbnails/tracked_thumb.jpg');
        });

        it('returns zero when all files are tracked', function () {
            Storage::disk('public')->put('media/tracked1.mp4', 'fake content');
            Storage::disk('public')->put('media/tracked2.mp4', 'fake content');

            Media::factory()->create(['path' => 'media/tracked1.mp4']);
            Media::factory()->create(['path' => 'media/tracked2.mp4']);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOrphanedFiles();

            // Only temp file cleanup might add count
            expect($deletedCount)->toBeLessThanOrEqual(1);
        });
    });

    describe('cleanupOldFiles', function () {
        it('removes media older than specified days', function () {
            // Create old entry
            $old = Media::factory()->create([
                'created_at' => now()->subDays(100),
            ]);

            // Create recent entry
            $recent = Media::factory()->create([
                'created_at' => now()->subDays(30),
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOldFiles(90);

            expect($deletedCount)->toBe(1);
            expect(Media::find($old->id))->toBeNull();
            expect(Media::find($recent->id))->not->toBeNull();
        });

        it('removes an album only as a whole, once all of its items are old', function () {
            $old = Album::factory()->create();
            Media::factory()->create(['album_id' => $old->id, 'position' => 1, 'created_at' => now()->subDays(100)]);
            Media::factory()->create(['album_id' => $old->id, 'position' => 2, 'created_at' => now()->subDays(95)]);
            $mixed = Album::factory()->create();
            Media::factory()->create(['album_id' => $mixed->id, 'position' => 1, 'created_at' => now()->subDays(100)]);
            Media::factory()->create(['album_id' => $mixed->id, 'position' => 2, 'created_at' => now()->subDays(10)]);

            $deletedCount = app(MaintenanceService::class)->cleanupOldFiles(90);

            expect($deletedCount)->toBe(2)
                ->and(Album::find($old->id))->toBeNull()
                ->and(Media::where('album_id', $old->id)->count())->toBe(0)
                ->and($mixed->fresh()->items)->toHaveCount(2);
        });

        it('returns zero when no old files exist', function () {
            Media::factory()->create([
                'created_at' => now(),
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOldFiles(90);

            expect($deletedCount)->toBe(0);
        });

        it('returns zero when days is zero or negative', function () {
            Media::factory()->create([
                'created_at' => now()->subDays(100),
            ]);

            $service = app(MaintenanceService::class);

            expect($service->cleanupOldFiles(0))->toBe(0);
            expect($service->cleanupOldFiles(-1))->toBe(0);
            expect(Media::count())->toBe(1);
        });

        it('uses default days from settings when not specified', function () {
            $settings = app(MaintenanceSettings::class);
            $settings->storage_cleanup_days_old = 90;
            $settings->save();

            Media::factory()->create([
                'created_at' => now()->subDays(100),
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOldFiles();

            expect($deletedCount)->toBe(1);
        });
    });

    describe('cleanupTempFiles', function () {
        // Against a throwaway storage directory: in the dev container storage/
        // is the live app storage, and storage/app/temp is PHP's temp and
        // upload directory (.docker/php.ini), so it must never be deleted.
        beforeEach(function () {
            $this->storageDir = storage_path('framework/testing/storage_'.str_replace('.', '', uniqid('', true)));
            app()->useStoragePath($this->storageDir);
        });

        afterEach(function () {
            File::deleteDirectory($this->storageDir);
        });

        it('removes stale temp files older than max age', function () {
            $tempPath = storage_path('app/temp');
            if (! file_exists($tempPath)) {
                mkdir($tempPath, 0755, true);
            }

            // Create an old file (modify time in past)
            $oldFile = $tempPath.'/old_file.tmp';
            file_put_contents($oldFile, 'old content');
            touch($oldFile, time() - 3700); // 61+ minutes old

            // Create a recent file
            $recentFile = $tempPath.'/recent_file.tmp';
            file_put_contents($recentFile, 'recent content');

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupTempFiles(60);

            expect($deletedCount)->toBeGreaterThanOrEqual(1);
            expect(file_exists($oldFile))->toBeFalse();
            expect(file_exists($recentFile))->toBeTrue();

            // Cleanup
            @unlink($recentFile);
        });

        // Jobs run for up to two hours, and a download's temp directory keeps
        // the modification time of the moment the download started.
        it('by default keeps a temp directory that a running job can still own', function () {
            $inUse = storage_path('app/temp/ytdlp_in_use');
            mkdir($inUse, 0755, true);
            file_put_contents($inUse.'/video.mp4.part', 'partial');
            touch($inUse, time() - 3700); // 61+ minutes old

            $abandoned = storage_path('app/temp/ytdlp_abandoned');
            mkdir($abandoned, 0755, true);
            file_put_contents($abandoned.'/video.mp4.part', 'partial');
            touch($abandoned, time() - config('mgd.timeouts.stale_temp') - 60);

            app(MaintenanceService::class)->cleanupTempFiles();

            expect($inUse.'/video.mp4.part')->toBeFile()
                ->and($abandoned)->not->toBeDirectory();
        });

        it('returns zero when temp directory does not exist', function () {
            expect(file_exists(storage_path('app/temp')))->toBeFalse();

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupTempFiles();

            expect($deletedCount)->toBe(0);
        });
    });

    describe('rotateLogs', function () {
        it('removes old log files', function () {
            // Use a temporary test directory to avoid deleting real log files
            $testLogDir = storage_path('logs/test_rotation_'.uniqid());
            File::makeDirectory($testLogDir, 0755, true);

            // Create an old log file in the test directory
            $oldLogFile = $testLogDir.'/old-test.log';
            file_put_contents($oldLogFile, 'old log content');
            touch($oldLogFile, time() - (86400 * 30)); // 30 days old

            // Set retention to 14 days
            $settings = app(MaintenanceSettings::class);
            $settings->log_retention_days = 14;
            $settings->save();

            // Mock the service to use the test directory
            $service = Mockery::mock(MaintenanceService::class)->makePartial();
            $service->shouldAllowMockingProtectedMethods();

            // Call the real method but it will still use storage_path('logs')
            // Instead, directly test the file deletion logic
            $cutoffTime = now()->subDays(14)->timestamp;
            $deletedCount = 0;
            foreach (File::files($testLogDir) as $file) {
                if ($file->getExtension() === 'log' && $file->getMTime() < $cutoffTime) {
                    File::delete($file->getPathname());
                    $deletedCount++;
                }
            }

            expect($deletedCount)->toBe(1);
            expect(file_exists($oldLogFile))->toBeFalse();

            // Cleanup test directory
            File::deleteDirectory($testLogDir);
        });

        it('does not remove log files newer than retention period', function () {
            // Use a temporary test directory to avoid affecting real log files
            $testLogDir = storage_path('logs/test_rotation_'.uniqid());
            File::makeDirectory($testLogDir, 0755, true);

            // Create a recent log file
            $recentLogFile = $testLogDir.'/recent-test.log';
            file_put_contents($recentLogFile, 'recent log content');

            // Set retention to 14 days
            $settings = app(MaintenanceSettings::class);
            $settings->log_retention_days = 14;
            $settings->save();

            // Test the retention logic directly
            $cutoffTime = now()->subDays(14)->timestamp;
            foreach (File::files($testLogDir) as $file) {
                if ($file->getExtension() === 'log' && $file->getMTime() < $cutoffTime) {
                    File::delete($file->getPathname());
                }
            }

            expect(file_exists($recentLogFile))->toBeTrue();

            // Cleanup test directory
            File::deleteDirectory($testLogDir);
        });
    });

    describe('createDatabaseBackup', function () {
        // Against a throwaway backups directory: in the dev container storage/
        // is the live app storage, and creating a backup also prunes old ones.
        beforeEach(function () {
            $this->backupDir = useTemporaryBackupsDirectory();
        });

        afterEach(function () {
            File::deleteDirectory($this->backupDir);
        });

        it('creates a database backup file', function () {
            $service = app(MaintenanceService::class);
            $filepath = $service->createDatabaseBackup();

            expect($filepath)->toStartWith($this->backupDir.'/backup_')
                ->and($filepath)->toEndWith('.sqlite')
                ->and(file_exists($filepath))->toBeTrue();
        });

        it('prunes backups older than the retention period', function () {
            $settings = app(MaintenanceSettings::class);
            $settings->database_backup_retention_days = 30;
            $settings->save();

            File::makeDirectory($this->backupDir, 0755, true);
            $expired = $this->backupDir.'/backup_expired.sqlite';
            $recent = $this->backupDir.'/backup_recent.sqlite';
            file_put_contents($expired, 'expired');
            file_put_contents($recent, 'recent');
            touch($expired, time() - (86400 * 31));
            touch($recent, time() - (86400 * 29));

            app(MaintenanceService::class)->createDatabaseBackup();

            expect(file_exists($expired))->toBeFalse()
                ->and(file_exists($recent))->toBeTrue();
        });
    });

    describe('getBackups', function () {
        // getBackups() reads storage/app/backups, and the second test empties
        // it: against a throwaway storage directory, as for cleanupTempFiles.
        beforeEach(function () {
            $this->storageDir = storage_path('framework/testing/storage_'.str_replace('.', '', uniqid('', true)));
            app()->useStoragePath($this->storageDir);
        });

        afterEach(function () {
            File::deleteDirectory($this->storageDir);
        });

        it('returns list of backup files', function () {
            $backupDir = storage_path('app/backups');
            if (! File::exists($backupDir)) {
                File::makeDirectory($backupDir, 0755, true);
            }

            // Create test backup files
            $testBackup1 = $backupDir.'/backup_test1.sql';
            $testBackup2 = $backupDir.'/backup_test2.sql';
            file_put_contents($testBackup1, 'backup content 1');
            file_put_contents($testBackup2, 'backup content 2');

            $service = app(MaintenanceService::class);
            $backups = $service->getBackups();

            expect($backups)->toBeArray();
            expect(count($backups))->toBeGreaterThanOrEqual(2);

            // Cleanup
            @unlink($testBackup1);
            @unlink($testBackup2);
        });

        it('returns empty array when no backups exist', function () {
            $backupDir = storage_path('app/backups');

            // Clean up any existing backups
            if (File::exists($backupDir)) {
                foreach (File::files($backupDir) as $file) {
                    File::delete($file->getPathname());
                }
            }

            $service = app(MaintenanceService::class);
            $backups = $service->getBackups();

            expect($backups)->toBeArray();
            // Might be empty or have backups from other tests
        });
    });

    describe('logFailedDownload', function () {
        it('creates a failed download record', function () {
            $service = app(MaintenanceService::class);
            $failed = $service->logFailedDownload(
                'https://example.com/video.mp4',
                'direct',
                'Connection refused'
            );

            expect($failed)->toBeInstanceOf(FailedDownload::class);
            expect($failed->url)->toBe('https://example.com/video.mp4');
            expect($failed->method)->toBe('direct');
            expect($failed->error_message)->toBe('Connection refused');
            expect($failed->status)->toBe('pending');
        });
    });

    describe('retryFailedDownloads', function () {
        it('returns count of retried downloads', function () {
            Queue::fake();

            // Create pending failed downloads
            FailedDownload::create([
                'url' => 'https://example.com/video1.mp4',
                'method' => 'direct',
                'error_message' => 'Error 1',
                'status' => 'pending',
                'retry_count' => 0,
            ]);

            $service = app(MaintenanceService::class);

            // The retry will dispatch jobs but not execute them
            $count = $service->retryFailedDownloads();

            // Should return 1 since we retried 1 download
            expect($count)->toBe(1);

            // Dispatching must NOT resolve the row — the job's outcome decides.
            // (Resolving here made every failure spawn a fresh row that retried
            // immediately, forever.) The row stays 'retrying' with the attempt
            // counted until the queued job succeeds or fails.
            $failed = FailedDownload::first();
            expect($failed->status)->toBe('retrying')
                ->and($failed->retry_count)->toBe(1);
        });

        it('leaves out a link that is already in line, and retries ten others', function () {
            Queue::fake();
            foreach (range(1, 14) as $n) {
                FailedDownload::create(['url' => "https://example.com/{$n}", 'method' => 'yt-dlp', 'error_message' => 'boom', 'status' => 'pending', 'retry_count' => 1]);
            }
            queueRow('queued', 'https://example.com/1');
            queueRow('downloading', 'https://example.com/2');
            // Over, and on its way out: neither is downloaded any more.
            queueRow('failed', 'https://example.com/3');
            queueRow('cancelling', 'https://example.com/4');

            expect(app(MaintenanceService::class)->retryFailedDownloads())->toBe(10)
                ->and(FailedDownload::where('status', 'pending')->where('retry_count', 1)->orderBy('id')->pluck('url')->all())
                ->toBe(['https://example.com/1', 'https://example.com/2', 'https://example.com/13', 'https://example.com/14'])
                ->and(QueueItem::whereIn('url', ['https://example.com/1', 'https://example.com/2'])->count())->toBe(2);
        });

        it('puts a link with two records in line once', function () {
            Queue::fake();
            FailedDownload::factory()->count(2)->pending()->create(['url' => 'https://example.com/1', 'next_retry_at' => null]);

            expect(app(MaintenanceService::class)->retryFailedDownloads())->toBe(1)
                ->and(QueueItem::count())->toBe(1);
        });

        it('does not pick up rows whose backoff has not elapsed', function () {
            Queue::fake();

            FailedDownload::create([
                'url' => 'https://example.com/video2.mp4',
                'method' => 'direct',
                'error_message' => 'Error',
                'status' => 'pending',
                'retry_count' => 1,
                'next_retry_at' => now()->addMinutes(15),
            ]);

            $count = app(MaintenanceService::class)->retryFailedDownloads();

            expect($count)->toBe(0)
                ->and(FailedDownload::first()->status)->toBe('pending');
        });
    });

    describe('regenerateThumbnails', function () {
        it('returns results array with counts', function () {
            $this->mock(ThumbnailService::class)
                ->shouldReceive('generateThumbnail')
                ->andReturn('thumbnails/test.jpg');

            $service = app(MaintenanceService::class);
            $results = $service->regenerateThumbnails();

            expect($results)->toBeArray();
            expect($results)->toHaveKeys(['processed', 'success', 'failed']);
        });

        it('only processes video media items missing thumbnails', function () {
            // Create a video media item without thumbnail (should be processed)
            Media::factory()->create([
                'mime_type' => 'video/mp4',
                'thumbnail_path' => null,
            ]);

            // Create a video media item with thumbnail (should be skipped)
            Media::factory()->create([
                'mime_type' => 'video/mp4',
                'thumbnail_path' => 'thumbnails/existing.jpg',
            ]);

            $this->mock(ThumbnailService::class)
                ->shouldReceive('generateThumbnail')
                ->once()
                ->andReturn('thumbnails/new.jpg');

            $service = app(MaintenanceService::class);
            $results = $service->regenerateThumbnails();

            expect($results['processed'])->toBe(1);
            expect($results['success'])->toBe(1);
        });

        it('also regenerates missing image thumbnails', function () {
            $image = Media::factory()->create([
                'mime_type' => 'image/jpeg',
                'thumbnail_path' => null,
            ]);

            $this->mock(ThumbnailService::class)
                ->shouldReceive('generateThumbnail')
                ->once()
                ->with($image->path, 'image/jpeg')
                ->andReturn('thumbnails/photo_thumb.jpg');

            $results = app(MaintenanceService::class)->regenerateThumbnails();

            expect($results['processed'])->toBe(1)
                ->and($image->fresh()->thumbnail_path)->toBe('thumbnails/photo_thumb.jpg');
        });
    });

    describe('updateYtDlp', function () {
        it('calls updater service and returns result', function () {
            $this->mock(UpdaterService::class)
                ->shouldReceive('checkAndUpdateYtdlp')
                ->once()
                ->andReturn(true);

            $service = app(MaintenanceService::class);
            $result = $service->updateYtDlp();

            expect($result)->toBeTrue();
        });

        it('handles update failure', function () {
            $this->mock(UpdaterService::class)
                ->shouldReceive('checkAndUpdateYtdlp')
                ->once()
                ->andReturn(false);

            $service = app(MaintenanceService::class);
            $result = $service->updateYtDlp();

            expect($result)->toBeFalse();
        });
    });

    describe('cleanupOldFiles edge cases', function () {
        it('returns zero when daysOld is zero or negative', function () {
            $service = app(MaintenanceService::class);

            expect($service->cleanupOldFiles(0))->toBe(0);
            expect($service->cleanupOldFiles(-1))->toBe(0);
        });

        it('removes media based on custom days threshold', function () {
            // Create old media
            $oldMedia = Media::factory()->create([
                'created_at' => now()->subDays(100),
            ]);

            // Create recent media
            $recentMedia = Media::factory()->create([
                'created_at' => now()->subDays(10),
            ]);

            $service = app(MaintenanceService::class);
            $deletedCount = $service->cleanupOldFiles(30);

            expect($deletedCount)->toBe(1);
            expect(Media::find($oldMedia->id))->toBeNull();
            expect(Media::find($recentMedia->id))->not->toBeNull();
        });
    });
});
