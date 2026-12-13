<?php

use App\Jobs\ProcessUploadJob;
use App\Models\FailedUpload;
use App\Models\Media;
use App\Services\Upload\ArchiveExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// An archive can carry symlinks, and some extractors keep them even when they
// point outside the extraction folder. Whatever an archive leaves there, the
// upload must stay inside that folder: when it looks for videos, and when it
// cleans the folder up afterwards.

/** An extractor that leaves the given symlinks in the extraction folder. */
function extractorLeavingLinks(array $links): ArchiveExtractor
{
    return new class($links) extends ArchiveExtractor
    {
        public function __construct(private array $links) {}

        public function extract(string $filePath, string $extractDir): void
        {
            foreach ($this->links as $name => $target) {
                symlink($target, $extractDir.'/'.$name);
            }
        }
    };
}

beforeEach(function () {
    Storage::fake('public');

    $this->workDir = sys_get_temp_dir().'/mgd_symlink_'.uniqid();
    $this->outside = $this->workDir.'/outside';
    mkdir($this->outside.'/sub', 0755, true);
    file_put_contents($this->outside.'/library.mp4', 'library file');
    file_put_contents($this->outside.'/sub/database.sqlite', 'database');
    file_put_contents($this->workDir.'/secret.env', 'APP_KEY=secret');

    $this->uploadId = 'symlink-'.uniqid();
    $this->upload = $this->workDir.'/upload.rar';
    file_put_contents($this->upload, 'archive');
    $this->extractDir = storage_path('app/temp/extract_'.$this->uploadId);
});

afterEach(function () {
    // Laravel's deleteDirectory() removes a symlink without following it.
    File::deleteDirectory($this->extractDir);
    File::deleteDirectory($this->workDir);
});

it('leaves a folder outside alone when the archive links to it', function () {
    app()->instance(ArchiveExtractor::class, extractorLeavingLinks(['folder' => $this->outside]));

    (new ProcessUploadJob($this->upload, 'upload.rar', 'application/x-rar', $this->uploadId))->handle();

    expect(file_get_contents($this->outside.'/library.mp4'))->toBe('library file')
        ->and(file_get_contents($this->outside.'/sub/database.sqlite'))->toBe('database')
        ->and(file_exists($this->extractDir))->toBeFalse();
});

it('does not import a file outside through a link named like a video', function () {
    app()->instance(ArchiveExtractor::class, extractorLeavingLinks(['stolen.mp4' => $this->workDir.'/secret.env']));

    (new ProcessUploadJob($this->upload, 'upload.rar', 'application/x-rar', $this->uploadId))->handle();

    expect(Media::count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(file_get_contents($this->workDir.'/secret.env'))->toBe('APP_KEY=secret')
        ->and(FailedUpload::where('error_message', 'No video files found in the archive')->exists())->toBeTrue();
});
