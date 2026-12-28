<?php

use App\Filament\Pages\Home;
use App\Models\Album;
use App\Models\Media;
use App\Services\Maintenance\BackupService;
use App\Support\GalleryListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Tags\Tag;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
});

/** A tag on one media item, or on nothing. */
function rowTag(string $name, bool $favorite = false, bool $used = true): Tag
{
    if ($used) {
        Media::factory()->create()->attachTags([$name]);
    }
    $tag = Tag::findOrCreate($name);
    $tag->update(['is_favorite' => $favorite]);

    return $tag;
}

/**
 * The tag row as rendered: the names in the row itself, the names in the
 * expandable section, and the row's HTML.
 *
 * @param  list<string>  $tags  the names the gallery is filtered by
 * @return array{row: list<string>, more: list<string>, html: string}
 */
function tagRow(array $tags = []): array
{
    $html = Livewire::test(Home::class, ['tags' => $tags])->set('tags', $tags)->html();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
    $xpath = new DOMXPath($dom);
    $names = fn (string $query): array => array_map(
        fn (DOMNode $node) => trim((string) $node->textContent),
        iterator_to_array($xpath->query($query), false),
    );
    $row = $xpath->query('//*[@data-tag-row]')->item(0);

    return [
        'row' => $names('//*[@data-tag-row]//a[@data-tag][not(ancestor::*[@id="mgd-more-tags"])]'),
        'more' => $names('//*[@id="mgd-more-tags"]//a[@data-tag]'),
        'html' => $row === null ? '' : (string) $dom->saveHTML($row),
    ];
}

describe('the tag row', function () {
    it('shows favorites in the row and the other tags in the section', function () {
        rowTag('zebra', favorite: true);
        rowTag('Apple', favorite: true);
        rowTag('mango');

        $row = tagRow();

        expect($row['row'])->toBe(['Apple', 'zebra'])
            ->and($row['more'])->toBe(['mango'])
            ->and($row['html'])->toContain('Show all tags (3)')->toContain('Show fewer');
    });

    it('always shows a tag the gallery is filtered by', function () {
        rowTag('mango');
        rowTag('kiwi');
        rowTag('unused', used: false);

        expect(tagRow(['mango']))->row->toBe(['mango'])->more->toBe(['kiwi'])
            ->and(tagRow(['unused']))->row->toBe(['unused'])->more->toBe(['kiwi', 'mango']);
    });

    it('hides tags with no media and no album', function () {
        rowTag('unused', favorite: true, used: false);
        rowTag('mango', favorite: true);
        Album::factory()->create()->attachTags(['trip']);

        expect(tagRow())->row->toBe(['mango'])->more->toBe(['trip'])
            ->html->toContain('Show all tags (2)');
    });

    it('is not there without tags to show', function () {
        rowTag('unused', favorite: true, used: false);

        expect(tagRow()['html'])->toBe('');
    });

    it('keeps the button when every tag is a favorite', function () {
        rowTag('mango', favorite: true);

        expect(tagRow())->more->toBe([])->html->toContain('Show all tags (1)');
    });

    it('gives each tag a labelled star that says whether it is a favorite', function () {
        $favorite = rowTag('mango', favorite: true);
        $other = rowTag('kiwi');

        $html = tagRow()['html'];

        expect($html)
            ->toMatch('/<button[^>]*aria-label="Favorite tag: mango"[^>]*aria-pressed="true"/')
            ->toMatch('/<button[^>]*aria-label="Favorite tag: kiwi"[^>]*aria-pressed="false"/')
            ->toContain("setTagFavorite({$favorite->id}, false)")
            ->toContain("setTagFavorite({$other->id}, true)");
    });

    it('escapes tag names', function () {
        $name = '"><script>alert(\'x\')</script>{{ 1 }}';
        rowTag($name, favorite: true);

        Livewire::test(Home::class)
            ->assertDontSeeHtml('"><script>alert(')
            ->assertSeeHtml('aria-label="Favorite tag: '.e($name).'"');
        expect(tagRow()['row'])->toBe([$name]);
    });
});

describe('the star', function () {
    it('makes a tag a favorite and back', function () {
        $tag = rowTag('mango');
        $page = Livewire::test(Home::class);

        $page->call('setTagFavorite', $tag->id, true)
            ->assertSeeHtml("setTagFavorite({$tag->id}, false)");
        expect((bool) $tag->fresh()->is_favorite)->toBeTrue();

        $page->call('setTagFavorite', $tag->id, false)
            ->assertSeeHtml("setTagFavorite({$tag->id}, true)");
        expect((bool) $tag->fresh()->is_favorite)->toBeFalse();
    });

    it('ignores a tag that is gone', function () {
        $tag = rowTag('mango');

        Livewire::test(Home::class)->call('setTagFavorite', $tag->id + 1, true)->assertSuccessful();

        expect((bool) $tag->fresh()->is_favorite)->toBeFalse();
    });
});

describe('the favorite mark', function () {
    it('is set on tags from before it, and not on new ones', function () {
        $migration = require database_path('migrations/2026_12_28_000010_add_favorites_to_tags.php');
        $migration->down();
        expect(Schema::hasColumn('tags', 'is_favorite'))->toBeFalse();
        Tag::findOrCreate('old');

        $migration->up();
        Tag::findOrCreate('new');

        expect(GalleryListing::tags(['old', 'new'])->mapWithKeys(fn (Tag $tag) => [$tag->name => (bool) $tag->is_favorite])->all())
            ->toBe(['new' => false, 'old' => true]);
    });
});

/** A dump with a media item tagged "starred" and "plain"; without $marks it is from before favorites. */
function favoritesDump(bool $marks): string
{
    [$column, $yes, $no] = $marks ? [', is_favorite integer', ',1', ',0'] : ['', '', ''];
    $media = "'".Media::class."'";

    return <<<SQL
        CREATE TABLE media (id integer primary key, name varchar, mime_type varchar, size integer, file_name varchar, path varchar, url varchar, source varchar, thumbnail_path varchar, created_at datetime, updated_at datetime);
        INSERT INTO media VALUES(1,'Clip','video/mp4',11,'f1.mp4','media/f1.mp4','/storage/media/f1.mp4','https://example.com/watch?v=1',NULL,'2026-12-01 10:00:00','2026-12-01 10:00:00');
        CREATE TABLE tags (id integer primary key, name text, slug text, type varchar, order_column integer{$column});
        INSERT INTO tags VALUES(1,'{"en":"starred"}','{"en":"starred"}',NULL,1{$yes});
        INSERT INTO tags VALUES(2,'{"en":"plain"}','{"en":"plain"}',NULL,2{$no});
        INSERT INTO tags VALUES(3,'{"en":"on nothing"}','{"en":"on-nothing"}',NULL,3{$yes});
        CREATE TABLE taggables (tag_id integer, taggable_type varchar, taggable_id integer);
        INSERT INTO taggables VALUES(1,{$media},1);
        INSERT INTO taggables VALUES(2,{$media},1);
        SQL;
}

/** The same backup as a SQLite file. */
function favoritesSqlite(bool $marks): string
{
    $path = tempnam(sys_get_temp_dir(), 'tags');
    $db = new PDO('sqlite:'.$path);
    $db->exec(favoritesDump($marks));
    $db = null;
    $content = (string) file_get_contents($path);
    unlink($path);

    return $content;
}

/** @return array<string, bool> each tag here and whether it is a favorite */
function favoritesHere(): array
{
    return Tag::query()->orderBy('id')->get()
        ->mapWithKeys(fn (Tag $tag) => [$tag->name => (bool) $tag->is_favorite])->sortKeys()->all();
}

describe('a restore', function () {
    dataset('formats', ['a SQL dump' => ['favoritesDump'], 'a SQLite backup' => ['favoritesSqlite']]);

    it('brings the favorite marks back', function (string $backup) {
        app(BackupService::class)->restoreFromBackup($backup(true));

        expect(favoritesHere())->toBe(['plain' => false, 'starred' => true]);
    })->with('formats');

    it('makes the tags of a backup from before favorites favorites', function (string $backup) {
        app(BackupService::class)->restoreFromBackup($backup(false));

        expect(favoritesHere())->toBe(['plain' => true, 'starred' => true]);
    })->with('formats');

    it('stars a tag already here when the backup has it as a favorite, and never takes a star away', function () {
        Tag::findOrCreate('starred');
        Tag::findOrCreate('plain')->update(['is_favorite' => true]);

        app(BackupService::class)->restoreFromBackup(favoritesDump(true));

        expect(favoritesHere())->toBe(['plain' => true, 'starred' => true]);
    });

    it('leaves the marks of tags already here alone when the backup has none', function () {
        Tag::findOrCreate('plain');

        app(BackupService::class)->restoreFromBackup(favoritesDump(false));

        expect(favoritesHere())->toBe(['plain' => false, 'starred' => true]);
    });
});
