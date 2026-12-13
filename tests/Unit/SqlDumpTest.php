<?php

use App\Services\Maintenance\SqlDump;

/*
 * The fixtures hold the same rows, dumped from a migrated database by
 * mysqldump (as mgd runs it: backtick names, backslash escapes, many rows per
 * INSERT, no column lists) and by sqlite3's .dump (double-quoted names,
 * doubled quotes, one INSERT per row). Their values cover quotes of both
 * kinds, backslashes, a ";" and a "," inside a value, JSON, NULLs and
 * non-ASCII text.
 */
dataset('dumps', [
    'mysqldump' => ['mysqldump.sql'],
    'sqlite3 .dump' => ['sqlite3-dump.sql'],
]);

it('reads rows by the column names of the table they belong to', function (string $fixture) {
    $tables = SqlDump::read(backupFixture($fixture), ['media', 'albums', 'tags', 'taggables']);

    $media = collect($tables['media']['rows'])->keyBy('id');
    expect($media->keys()->all())->toBe([20, 21, 22, 23, 24])
        ->and($media[22])->toMatchArray([
            'name' => 'C:\clips\ back; slash, and comma',
            'file_name' => 'f22.mp4',
            'mime_type' => 'video/mp4',
            'path' => 'media/f22.mp4',
            'thumbnail_path' => 'thumbnails/f22.jpg',
            'url' => '/storage/media/f22.mp4',
            'source' => 'https://example.com/watch?v=1&t=2',
            'size' => 5000,
            'album_id' => null,
            'position' => null,
        ])
        ->and($media[20])->toMatchArray(['name' => 'Trip to O\'Hare "2026" (2)', 'album_id' => 7, 'position' => 2])
        ->and($media[21]['thumbnail_path'])->toBeNull()
        ->and($media[23]['name'])->toBe('Café ✨ (lights)')
        ->and($media[24]['source'])->toBe('');
    expect($tables['albums']['rows'])->toHaveCount(1)
        ->and($tables['albums']['rows'][0])->toMatchArray([
            'id' => 7, 'title' => 'Trip to O\'Hare "2026"', 'source' => 'https://imgur.com/a/AbC1234',
            'site_key' => 'imgur:AbC1234', 'expected_count' => 3, 'cover_media_id' => 21,
        ]);
    expect(array_column($tables['taggables']['rows'], 'taggable_type'))->toBe(['App\Models\Album', 'App\Models\Media'])
        ->and(json_decode($tables['tags']['rows'][1]['name'], true))->toBe(['en' => 'night "lights"']);
})->with('dumps');

it('gives each table its columns, even with no rows', function (string $fixture) {
    $tables = SqlDump::read(backupFixture($fixture), ['media', 'users']);

    expect($tables['media']['columns'])->toBe([
        'id', 'name', 'file_name', 'mime_type', 'path', 'thumbnail_path', 'url', 'source',
        'size', 'created_at', 'updated_at', 'album_id', 'position',
    ])
        ->and($tables['users']['rows'])->toBe([])
        ->and($tables['users']['columns'])->toContain('email');
})->with('dumps');

it('reads only the tables asked for', function (string $fixture) {
    expect(array_keys(SqlDump::read(backupFixture($fixture), ['albums', 'missing'])))->toBe(['albums']);
})->with('dumps');

it('names values from an INSERT that lists its columns', function () {
    $tables = SqlDump::read(
        "INSERT INTO \"media\" (\"source\", \"name\") VALUES ('https://example.com/a', 'A'), ('https://example.com/b', 'It''s B');",
        ['media'],
    );

    expect($tables['media']['columns'])->toBe(['source', 'name'])
        ->and($tables['media']['rows'])->toBe([
            ['source' => 'https://example.com/a', 'name' => 'A'],
            ['source' => 'https://example.com/b', 'name' => 'It\'s B'],
        ]);
});

it('refuses rows it cannot name', function () {
    SqlDump::read("INSERT INTO media VALUES (1, 'A video', 'video/mp4', 100);", ['media']);
})->throws(RuntimeException::class, 'The dump\'s media rows don\'t name their columns');

it('refuses a row with more or fewer values than the table has columns', function () {
    SqlDump::read(
        "CREATE TABLE `media` (`id` bigint, `name` varchar(255));\nINSERT INTO `media` VALUES (1,'A'),(2,'B','extra');",
        ['media'],
    );
})->throws(RuntimeException::class, 'A media row in the dump has 3 values for 2 columns');

it('refuses a value that is not a plain value', function () {
    SqlDump::read(
        "CREATE TABLE media (id integer, name varchar);\nINSERT INTO media VALUES(1,replace('a\\nb','\\n',char(10)));",
        ['media'],
    );
})->throws(RuntimeException::class, 'A media row in the dump holds an expression');

it('keeps reading after statements and comments it does not need', function () {
    $sql = <<<'SQL'
        /*!40101 SET NAMES utf8mb4 */;
        -- a comment with 'a quote
        # another; with a semicolon
        CREATE INDEX "media_name_index" on "media" ("name");
        CREATE TABLE `media` (
          `id` bigint NOT NULL,
          `name` varchar(255) NOT NULL DEFAULT 'it''s; (here)',
          `size` integer NOT NULL DEFAULT ('0'),
          PRIMARY KEY (`id`),
          KEY `media_size_index` (`size`),
          CONSTRAINT `media_album_id_foreign` FOREIGN KEY (`id`) REFERENCES `albums` (`id`)
        ) ENGINE=InnoDB;
        LOCK TABLES `media` WRITE;
        INSERT INTO `media` VALUES (1,'One;',-5),(2,'Two',1.5);
        UNLOCK TABLES;
        SQL;

    $tables = SqlDump::read($sql, ['media']);

    expect($tables['media']['columns'])->toBe(['id', 'name', 'size'])
        ->and($tables['media']['rows'])->toBe([
            ['id' => 1, 'name' => 'One;', 'size' => -5],
            ['id' => 2, 'name' => 'Two', 'size' => 1.5],
        ]);
});
