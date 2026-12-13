<?php

use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\Album;
use App\Models\Media;
use App\Services\Maintenance\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
});

dataset('dumps', [
    'mysqldump' => ['mysqldump.sql'],
    'sqlite3 .dump' => ['sqlite3-dump.sql'],
]);

it('restores media and albums from a SQL dump by column name', function (string $fixture) {
    $result = app(BackupService::class)->restoreFromBackup(backupFixture($fixture));

    expect($result['imported'])->toBe(4)
        ->and($result['no_source'])->toBe(['An upload with no source'])
        ->and($result['duplicates'])->toBe([]);
    expect(Media::where('source', 'https://example.com/watch?v=1&t=2')->sole())
        ->name->toBe('C:\clips\ back; slash, and comma')
        ->file_name->toBe('f22.mp4')
        ->mime_type->toBe('video/mp4')
        ->path->toBe('media/f22.mp4')
        ->size->toBe(5000)
        ->album_id->toBeNull();
    $album = Album::where('site_key', 'imgur:AbC1234')->sole();
    expect($album->title)->toBe('Trip to O\'Hare "2026"')
        ->and($album->source)->toBe('https://imgur.com/a/AbC1234')
        ->and($album->expected_count)->toBe(3)
        ->and($album->items->pluck('name')->all())->toBe(['Trip to O\'Hare "2026" (1)', 'Trip to O\'Hare "2026" (2)'])
        ->and($album->items->pluck('position')->all())->toBe([1, 2])
        ->and($album->tags->pluck('name')->all())->toBe(['travel'])
        ->and(Media::where('name', 'Café ✨ (lights)')->sole()->tags->pluck('name')->all())->toBe(['night "lights"']);
    // No files came with the dump, so each restored item is fetched again.
    Queue::assertPushed(ProcessRestoreDownloadJob::class, 4);
})->with('dumps');

it('adds nothing when the same dump is restored again', function (string $fixture) {
    app(BackupService::class)->restoreFromBackup(backupFixture($fixture));

    $again = app(BackupService::class)->restoreFromBackup(backupFixture($fixture));

    expect($again['imported'])->toBe(0)
        ->and($again['skipped'])->toBe(4)
        ->and(Media::count())->toBe(4)
        ->and(Album::count())->toBe(1);
})->with('dumps');

it('refuses a file that is neither a SQLite backup nor a dump with media', function () {
    app(BackupService::class)->restoreFromBackup("CREATE TABLE notes (id integer);\nINSERT INTO notes VALUES (1);");
})->throws(RuntimeException::class, 'neither an mgd SQLite backup nor a SQL dump with a media table');
