<?php

use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\Album;
use App\Models\Caption;
use App\Models\Media;
use App\Services\Maintenance\BackupService;
use App\Services\ThumbnailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    $this->backupDir = storage_path('framework/testing/restore_'.str_replace('.', '', uniqid('', true)));
    File::ensureDirectoryExists($this->backupDir);
});

afterEach(function () {
    File::deleteDirectory($this->backupDir);
});

/**
 * Build a SQLite backup file and return its bytes. With $albums the media
 * table has the album columns; without it the backup predates albums.
 *
 * @param  list<array<string, mixed>>  $media
 * @param  list<array<string, mixed>>|null  $albums
 * @param  list<array{tag: string, type: string, id: int}>  $taggables
 * @param  list<array<string, mixed>>|null  $captions  without them the backup predates captions
 */
function sqliteBackup(string $dir, array $media, ?array $albums = null, array $taggables = [], ?array $captions = null): string
{
    $path = $dir.'/backup.sqlite';
    $db = new PDO('sqlite:'.$path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $albumColumns = $albums !== null ? ', album_id INTEGER NULL, position INTEGER NULL' : '';
    $db->exec("CREATE TABLE media (id INTEGER PRIMARY KEY, name TEXT, mime_type TEXT, size INTEGER, file_name TEXT, path TEXT, url TEXT, source TEXT, thumbnail_path TEXT, created_at TEXT, updated_at TEXT{$albumColumns})");
    foreach ($media as $row) {
        $columns = implode(', ', array_keys($row));
        $placeholders = implode(', ', array_fill(0, count($row), '?'));
        $db->prepare("INSERT INTO media ({$columns}) VALUES ({$placeholders})")->execute(array_values($row));
    }

    if ($albums !== null) {
        $db->exec('CREATE TABLE albums (id INTEGER PRIMARY KEY, title TEXT, source TEXT, site_key TEXT NULL, expected_count INTEGER, cover_media_id INTEGER NULL, created_at TEXT, updated_at TEXT)');
        foreach ($albums as $row) {
            $columns = implode(', ', array_keys($row));
            $placeholders = implode(', ', array_fill(0, count($row), '?'));
            $db->prepare("INSERT INTO albums ({$columns}) VALUES ({$placeholders})")->execute(array_values($row));
        }
    }

    if ($taggables !== []) {
        $db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, type TEXT NULL, order_column INTEGER NULL, created_at TEXT, updated_at TEXT)');
        $db->exec('CREATE TABLE taggables (tag_id INTEGER, taggable_type TEXT, taggable_id INTEGER)');
        foreach ($taggables as $i => $link) {
            $db->prepare('INSERT INTO tags (id, name, slug) VALUES (?, ?, ?)')
                ->execute([$i + 1, json_encode(['en' => $link['tag']]), json_encode(['en' => $link['tag']])]);
            $db->prepare('INSERT INTO taggables (tag_id, taggable_type, taggable_id) VALUES (?, ?, ?)')
                ->execute([$i + 1, $link['type'], $link['id']]);
        }
    }

    if ($captions !== null) {
        $db->exec('CREATE TABLE captions (id INTEGER PRIMARY KEY, media_id INTEGER, language TEXT, label TEXT NULL, source TEXT, path TEXT, created_at TEXT, updated_at TEXT)');
        foreach ($captions as $row) {
            $columns = implode(', ', array_keys($row));
            $placeholders = implode(', ', array_fill(0, count($row), '?'));
            $db->prepare("INSERT INTO captions ({$columns}) VALUES ({$placeholders})")->execute(array_values($row));
        }
    }

    $db = null;

    return (string) file_get_contents($path);
}

function backupMediaRow(int $id, string $name, string $mime, string $source, array $extra = []): array
{
    return [
        'id' => $id, 'name' => $name, 'mime_type' => $mime, 'size' => 100 + $id,
        'file_name' => "f{$id}", 'path' => "media/f{$id}", 'url' => "/storage/media/f{$id}",
        'source' => $source, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ...$extra,
    ];
}

it('restores albums and their item links from a SQLite backup', function () {
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(20, 'Trip (2)', 'image/jpeg', 'https://i.imgur.com/Bbbbbbb.jpg', ['album_id' => 7, 'position' => 2]),
        backupMediaRow(21, 'Trip (1)', 'image/jpeg', 'https://i.imgur.com/Aaaaaaa.jpg', ['album_id' => 7, 'position' => 1]),
        backupMediaRow(22, 'A video', 'video/mp4', 'https://example.com/v/1', ['album_id' => null, 'position' => null]),
    ], albums: [[
        'id' => 7, 'title' => 'Trip', 'source' => 'https://imgur.com/a/abc', 'site_key' => 'imgur:abc',
        'expected_count' => 3, 'cover_media_id' => null,
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
    ]], taggables: [
        ['tag' => 'travel', 'type' => Album::class, 'id' => 7],
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['imported'])->toBe(3);
    $album = Album::where('site_key', 'imgur:abc')->sole();
    expect($album->title)->toBe('Trip')
        ->and($album->source)->toBe('https://imgur.com/a/abc')
        ->and($album->expected_count)->toBe(3)
        ->and($album->items->pluck('name')->all())->toBe(['Trip (1)', 'Trip (2)'])
        ->and($album->items->pluck('position')->all())->toBe([1, 2])
        ->and($album->tags->pluck('name')->all())->toBe(['travel'])
        ->and(Media::where('name', 'A video')->sole()->album_id)->toBeNull();
    Queue::assertPushed(ProcessRestoreDownloadJob::class, 3);
});

it('adds restored items to an album that is already there', function () {
    $existing = Album::factory()->create(['title' => 'Trip here', 'site_key' => 'imgur:abc', 'expected_count' => 2]);
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(21, 'Trip (1)', 'image/jpeg', 'https://i.imgur.com/Aaaaaaa.jpg', ['album_id' => 7, 'position' => 1]),
    ], albums: [[
        'id' => 7, 'title' => 'Trip', 'source' => 'https://imgur.com/a/abc', 'site_key' => 'imgur:abc',
        'expected_count' => 3, 'cover_media_id' => null,
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
    ]]);

    app(BackupService::class)->restoreFromBackup($content);

    expect(Album::count())->toBe(1)
        ->and($existing->fresh()->title)->toBe('Trip here')
        ->and($existing->fresh()->expected_count)->toBe(3)
        ->and($existing->fresh()->items->pluck('name')->all())->toBe(['Trip (1)']);
});

it('finds an album without a site key again by its post URL', function () {
    $existing = Album::factory()->create(['title' => 'Trip here', 'site_key' => null, 'source' => 'https://example.com/post/9', 'expected_count' => 1]);
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(21, 'Trip (1)', 'image/jpeg', 'https://example.com/img/1.jpg', ['album_id' => 7, 'position' => 1]),
    ], albums: [[
        'id' => 7, 'title' => 'Trip', 'source' => 'https://example.com/post/9', 'site_key' => null,
        'expected_count' => 2, 'cover_media_id' => null,
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
    ]]);

    app(BackupService::class)->restoreFromBackup($content);

    expect(Album::count())->toBe(1)
        ->and($existing->fresh()->expected_count)->toBe(2)
        ->and($existing->fresh()->items->pluck('name')->all())->toBe(['Trip (1)']);
});

it('restores an old backup without albums as before', function () {
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(1, 'Old video', 'video/mp4', 'https://example.com/v/1'),
        backupMediaRow(2, 'Another', 'video/mp4', 'https://example.com/v/2'),
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['imported'])->toBe(2)
        ->and(Album::count())->toBe(0)
        ->and(Media::whereNotNull('album_id')->count())->toBe(0)
        ->and(Media::pluck('name')->sort()->values()->all())->toBe(['Another', 'Old video']);
});

it('restores the tags on single media', function () {
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(22, 'A video', 'video/mp4', 'https://example.com/v/1', ['album_id' => null, 'position' => null]),
        backupMediaRow(23, 'Untagged', 'video/mp4', 'https://example.com/v/2', ['album_id' => null, 'position' => null]),
    ], albums: [], taggables: [
        ['tag' => 'cats', 'type' => Media::class, 'id' => 22],
        ['tag' => 'funny', 'type' => Media::class, 'id' => 22],
    ]);

    app(BackupService::class)->restoreFromBackup($content);

    expect(Media::where('name', 'A video')->sole()->tags->pluck('name')->sort()->values()->all())->toBe(['cats', 'funny'])
        ->and(Media::where('name', 'Untagged')->sole()->tags)->toBeEmpty();
});

it('leaves the tags of media that is already here as they are', function () {
    $existing = Media::factory()->create(['name' => 'A video', 'size' => 122, 'source' => 'https://example.com/v/1']);
    $existing->attachTags(['mine']);
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(22, 'A video', 'video/mp4', 'https://example.com/v/1', ['album_id' => null, 'position' => null]),
    ], albums: [], taggables: [
        ['tag' => 'cats', 'type' => Media::class, 'id' => 22],
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['duplicates'])->toBe(['A video'])
        ->and($existing->fresh()->tags->pluck('name')->all())->toBe(['mine']);
});

it('skips an upload or import whose file is gone, with nothing to download it from', function () {
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(30, 'An upload', 'video/mp4', 'local'),
        backupMediaRow(31, 'An import', 'video/mp4', 'import'),
        backupMediaRow(32, 'No source at all', 'video/mp4', ''),
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['imported'])->toBe(0)
        ->and($result['queued'])->toBe(0)
        ->and($result['no_source'])->toBe(['An upload', 'An import', 'No source at all'])
        ->and(Media::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('restores an upload or a record without a source when its file is here', function () {
    $this->mock(ThumbnailService::class)->shouldReceive('generateThumbnail')->andReturn(null);
    Storage::disk('public')->put('media/f30', 'video bytes');
    Storage::disk('public')->put('media/f32', 'video bytes');
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(30, 'An upload', 'video/mp4', 'local'),
        backupMediaRow(32, 'No source at all', 'video/mp4', ''),
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['imported'])->toBe(2)
        ->and($result['no_source'])->toBe([])
        ->and(Media::where('name', 'An upload')->sole()->source)->toBe('local')
        ->and(Media::where('name', 'No source at all')->sole()->source)->toBe('local');
    Queue::assertNothingPushed();
});

it('does not take one upload for another because both are local', function () {
    $this->mock(ThumbnailService::class)->shouldReceive('generateThumbnail')->andReturn(null);
    Media::factory()->create(['name' => 'Another upload', 'size' => 999, 'source' => 'local']);
    Storage::disk('public')->put('media/f30', 'video bytes');
    $content = sqliteBackup($this->backupDir, [
        backupMediaRow(30, 'An upload', 'video/mp4', 'local'),
    ]);

    $result = app(BackupService::class)->restoreFromBackup($content);

    expect($result['imported'])->toBe(1)
        ->and($result['duplicates'])->toBe([]);
});

it('restores the captions of a video that is still here, when their files are too', function () {
    $this->mock(ThumbnailService::class)->shouldReceive('generateThumbnail')->andReturn(null);
    Storage::disk('public')->put('media/f1', 'video bytes');
    Storage::disk('public')->put('media/f1.en.vtt', "WEBVTT\n");
    $content = sqliteBackup($this->backupDir, [backupMediaRow(1, 'Clip', 'video/mp4', 'https://example.com/watch?v=1')], captions: [
        ['id' => 7, 'media_id' => 1, 'language' => 'en', 'label' => 'English', 'source' => 'uploader', 'path' => 'media/f1.en.vtt'],
        ['id' => 8, 'media_id' => 1, 'language' => 'de-orig', 'label' => null, 'source' => 'automatic', 'path' => 'media/f1.de-orig.vtt'],
    ]);

    app(BackupService::class)->restoreFromBackup($content);

    expect(Media::sole()->captions()->get(['language', 'label', 'source', 'path'])->toArray())->toBe([
        ['language' => 'en', 'label' => 'English', 'source' => 'uploader', 'path' => 'media/f1.en.vtt'],
    ]);
});

it('leaves the captions of a video it fetches again to that download', function () {
    $content = sqliteBackup($this->backupDir, [backupMediaRow(1, 'Clip', 'video/mp4', 'https://example.com/watch?v=1')], captions: [
        ['id' => 7, 'media_id' => 1, 'language' => 'en', 'label' => 'English', 'source' => 'uploader', 'path' => 'media/f1.en.vtt'],
    ]);

    app(BackupService::class)->restoreFromBackup($content);

    expect(Caption::count())->toBe(0);
    Queue::assertPushed(ProcessRestoreDownloadJob::class, 1);
});
