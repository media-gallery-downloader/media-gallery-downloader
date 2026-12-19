<?php

use App\Jobs\ProcessUploadJob;
use App\Models\FailedUpload;
use App\Models\Media;
use App\Services\UploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// An upload is stored under a new name before the queue picks it up. The
// extractor goes by that name, so it has to keep the whole ".tar.gz".

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    $this->dir = sys_get_temp_dir().'/mgd_tar_'.uniqid();
    mkdir($this->dir, 0755, true);
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('imports the videos in an uploaded tar archive', function (string $name, int $compression) {
    $tar = new PharData($this->dir.'/build.tar');
    $tar->addFromString('clip.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08moov");
    $packed = $compression === Phar::NONE
        ? $this->dir.'/build.tar'
        : $tar->compress($compression)->getPath();
    copy($packed, $this->dir.'/'.$name);

    (new UploadService)->enqueueUpload(new UploadedFile($this->dir.'/'.$name, $name, null, null, true));
    Queue::assertPushed(ProcessUploadJob::class);
    Queue::pushed(ProcessUploadJob::class)->first()->handle();

    expect(FailedUpload::pluck('error_message')->all())->toBe([])
        ->and(Media::pluck('name')->all())->toBe(['clip']);
})->with([
    '.tar' => ['videos.tar', Phar::NONE],
    '.tar.gz' => ['videos.tar.gz', Phar::GZ],
    '.TAR.GZ' => ['VIDEOS.TAR.GZ', Phar::GZ],
    '.tgz' => ['videos.tgz', Phar::GZ],
]);

it('imports the videos in an uploaded bzip2 tar archive', function (string $name) {
    $tar = new PharData($this->dir.'/build.tar');
    $tar->addFromString('clip.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08moov");
    copy($tar->compress(Phar::BZ2)->getPath(), $this->dir.'/'.$name);

    (new UploadService)->enqueueUpload(new UploadedFile($this->dir.'/'.$name, $name, null, null, true));
    Queue::pushed(ProcessUploadJob::class)->first()->handle();

    expect(FailedUpload::pluck('error_message')->all())->toBe([])
        ->and(Media::pluck('name')->all())->toBe(['clip']);
})->with(['videos.tar.bz2', 'videos.tbz2'])->skip(! extension_loaded('bz2'), 'ext-bz2 not available');
