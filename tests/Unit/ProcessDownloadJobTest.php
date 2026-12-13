<?php

use App\Jobs\ProcessDownloadJob;
use App\Models\FailedDownload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

/**
 * A download temp directory that was created $ageInSeconds ago.
 */
function downloadTempDirectory(string $name, int $ageInSeconds): string
{
    $dir = storage_path('app/temp/'.$name);
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/video.mp4.part', 'partial');
    touch($dir, time() - $ageInSeconds);

    return $dir;
}

describe('ProcessDownloadJob', function () {
    it('can be instantiated with url and downloadId', function () {
        $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');

        expect($job->url)->toBe('https://example.com/video.mp4');
        expect($job->downloadId)->toBe('download-123');
    });

    it('has a 2 hour timeout', function () {
        $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');

        expect($job->timeout)->toBe(7200);
    });

    it('implements ShouldQueue interface', function () {
        $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');

        expect($job)->toBeInstanceOf(ShouldQueue::class);
    });

    it('uses expected traits', function () {
        $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');

        $uses = class_uses_recursive(get_class($job));

        expect($uses)->toContain(Queueable::class);
        expect($uses)->toContain(SerializesModels::class);
        expect($uses)->toContain(InteractsWithQueue::class);
        expect($uses)->toContain(Dispatchable::class);
    });

    it('reuses an existing unresolved failed-download row instead of duplicating', function () {
        $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');

        $record = new ReflectionMethod($job, 'recordFailure');
        $record->setAccessible(true);

        $record->invoke($job, 'first error');
        $record->invoke($job, 'second error');

        $rows = FailedDownload::where('url', 'https://example.com/video.mp4')->get();

        expect($rows)->toHaveCount(1)
            ->and($rows->first()->error_message)->toBe('second error');
    });

    describe('stale temp directory cleanup', function () {
        // Against a throwaway storage directory: in the dev container storage/
        // is the live app storage, and storage/app/temp holds the downloads
        // that are running.
        beforeEach(function () {
            $this->storageDir = storage_path('framework/testing/storage_'.str_replace('.', '', uniqid('', true)));
            app()->useStoragePath($this->storageDir);
            mkdir(storage_path('app/temp'), 0755, true);

            $job = new ProcessDownloadJob('https://example.com/video.mp4', 'download-123');
            $this->cleanup = fn () => (new ReflectionMethod($job, 'cleanupStaleTempDirectories'))->invoke($job);
        });

        afterEach(function () {
            File::deleteDirectory($this->storageDir);
        });

        // A failed job cleans up after every download, not only its own, so
        // it must not take another job's directory for abandoned while that
        // job can still be downloading into it.
        it('keeps the temp directory of a download that can still be running', function () {
            $ytDlp = downloadTempDirectory('ytdlp_running', 3600);
            $direct = downloadTempDirectory('direct_running', 3600);

            ($this->cleanup)();

            expect($ytDlp.'/video.mp4.part')->toBeFile()
                ->and($direct.'/video.mp4.part')->toBeFile();
        });

        it('cleans up stale gallery-dl temp directories', function () {
            $abandoned = downloadTempDirectory('gallerydl_abandoned', config('mgd.timeouts.stale_temp') + 60);
            mkdir($abandoned.'/ytdl_0004');
            file_put_contents($abandoned.'/ytdl_0004/video.mp4', 'x');
            file_put_contents($abandoned.'/.mgd-gallery-dl.json', '{}');
            touch($abandoned, time() - config('mgd.timeouts.stale_temp') - 60);
            $running = downloadTempDirectory('gallerydl_running', 3600);

            ($this->cleanup)();

            expect($abandoned)->not->toBeDirectory()
                ->and($running)->toBeDirectory();
        });

        it('removes a temp directory that no running job can still own', function () {
            $abandoned = downloadTempDirectory('ytdlp_abandoned', config('mgd.timeouts.stale_temp') + 60);

            ($this->cleanup)();

            expect($abandoned)->not->toBeDirectory();
        });
    });
});
