<?php

use App\Livewire\QueueNavIcon;
use App\Models\Album;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\UploadService;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** How often the last poll told the pages to refresh the gallery. */
function galleryRefreshes(Testable $icon): int
{
    $names = array_column($icon->effects['dispatches'] ?? [], 'name');

    // Two events each time: one for any page, and one for Home.
    return intdiv(count(array_keys($names, 'refresh-gallery', true)), 2);
}

describe('QueueNavIcon', function () {
    it('renders successfully', function () {
        Livewire::test(QueueNavIcon::class)
            ->assertSuccessful();
    });

    it('shows inactive state when no active downloads', function () {
        Livewire::test(QueueNavIcon::class)
            ->assertDontSeeHtml('animate-spin');
    });

    it('shows active state when downloads are processing', function () {
        queueRow('downloading');

        Livewire::test(QueueNavIcon::class)
            ->assertSeeHtml('animate-spin');
    });

    it('shows active state when uploads are processing', function () {
        $uploadService = app(UploadService::class);
        $uploadService->addToQueue('upload-id', 'video.mp4', 'video/mp4');
        $uploadService->updateStatus('upload-id', 'processing');

        Livewire::test(QueueNavIcon::class)
            ->assertSeeHtml('animate-spin');
    });

    it('stays active while a download starts, runs or is being cancelled', function (string $status) {
        $item = queueRow('downloading');
        $icon = Livewire::test(QueueNavIcon::class);

        $item->update(['status' => $status]);
        $icon->call('$refresh')->assertSeeHtml('animate-spin');

        $item->delete();
        $icon->call('$refresh')->assertDontSeeHtml('animate-spin');
    })->with(['starting', 'downloading', 'cancelling']);

    it('is not active while nothing runs', function (string $type, string $status) {
        queueRow($status, attributes: ['type' => $type]);

        Livewire::test(QueueNavIcon::class)->assertDontSeeHtml('animate-spin');
    })->with([
        ['download', 'queued'],
        ['upload', 'queued'],
        ['upload', 'failed'],
    ]);

    it('refreshes the gallery when a download ends while another goes on', function () {
        $ends = queueRow('downloading');
        queueRow('downloading');
        $icon = Livewire::test(QueueNavIcon::class);

        $ends->delete();

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1)
            ->and(galleryRefreshes($icon->call('$refresh')))->toBe(0);
        $icon->assertSeeHtml('animate-spin');
    });

    it('refreshes the gallery when a download ends and the next one starts between two polls', function () {
        $ends = queueRow('downloading');
        $next = queueRow('queued');
        $icon = Livewire::test(QueueNavIcon::class);

        $ends->delete();
        $next->update(['status' => 'starting']);

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1);
    });

    it('refreshes the gallery when the last one ends', function (string $type, string $status) {
        $item = queueRow($status, attributes: ['type' => $type]);
        $icon = Livewire::test(QueueNavIcon::class);

        $item->delete();

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1);
        $icon->assertDontSeeHtml('animate-spin');
    })->with([
        ['download', 'downloading'],
        ['upload', 'processing'],
    ]);

    it('refreshes the gallery once however many ended', function () {
        queueRow('downloading');
        queueRow('downloading');
        queueRow('processing', attributes: ['type' => 'upload']);
        $icon = Livewire::test(QueueNavIcon::class);

        QueueItem::query()->delete();

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1);
    });

    it('leaves the gallery alone while nothing has ended', function () {
        $running = queueRow('starting');
        $waiting = queueRow('queued');
        queueRow('processing', attributes: ['type' => 'upload']);
        $icon = Livewire::test(QueueNavIcon::class);
        expect(galleryRefreshes($icon))->toBe(0)
            ->and(galleryRefreshes($icon->call('$refresh')))->toBe(0);

        $running->update(['status' => 'downloading', 'meta' => ['progress' => 40]]);
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);

        $running->update(['status' => 'cancelling']);
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);

        // A waiting link starts.
        $waiting->update(['status' => 'starting']);
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);
    });

    it('refreshes the gallery for a file that no poll saw being downloaded', function () {
        Media::factory()->create();
        $icon = Livewire::test(QueueNavIcon::class);

        Media::factory()->create();

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1)
            ->and(galleryRefreshes($icon->call('$refresh')))->toBe(0);
    });

    it('refreshes the gallery for an album once it has something to show, and not again while it grows', function () {
        queueRow('downloading');
        Media::factory()->for(Album::factory())->create();
        $icon = Livewire::test(QueueNavIcon::class);

        $album = Album::factory()->create();
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);

        Media::factory()->for($album)->create();
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1);

        Media::factory()->for($album)->count(2)->create();
        expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);
    });

    it('refreshes the gallery once for a download that ended with a new file', function () {
        $item = queueRow('downloading');
        $icon = Livewire::test(QueueNavIcon::class);

        $item->delete();
        Media::factory()->create();
        Media::factory()->for(Album::factory())->create();

        expect(galleryRefreshes($icon->call('$refresh')))->toBe(1)
            ->and(galleryRefreshes($icon->call('$refresh')))->toBe(0);
    });

    it('leaves the gallery alone when something is deleted', function () {
        Storage::fake('public');
        [, $media] = Media::factory()->count(2)->create();
        [, $inAlbum] = Media::factory()->count(2)->for(Album::factory())->create();
        $newest = Media::factory()->for(Album::factory())->create();
        $icon = Livewire::test(QueueNavIcon::class);

        foreach ([$media, $inAlbum, $newest] as $gone) {
            $gone->delete();
            expect(galleryRefreshes($icon->call('$refresh')))->toBe(0);
        }
    });

    it('leaves the gallery alone when the page has just been opened', function () {
        queueRow('downloading');
        Media::factory()->create();
        Media::factory()->for(Album::factory())->create();

        expect(galleryRefreshes(Livewire::test(QueueNavIcon::class)))->toBe(0);
    });

    it('reads only the ids of what runs, and the newest ids of the gallery', function () {
        queueRow('downloading', attributes: ['meta' => ['error' => 'long text']]);
        queueRow('processing', attributes: ['type' => 'upload']);
        Media::factory()->create();
        Media::factory()->for(Album::factory())->create();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (str_starts_with($query->sql, 'select')) {
                $queries[] = $query;
            }
        });
        Livewire::test(QueueNavIcon::class)->call('$refresh');

        $columns = [];
        foreach ([...$queries] as $query) {
            foreach (DB::select($query->sql, $query->bindings) as $row) {
                $columns = [...$columns, ...array_keys((array) $row)];
            }
        }
        expect(array_values(array_unique($columns)))->toBe(['queue_id', 'aggregate']);
    });

    it('takes nothing it remembers from the browser', function (string $property, array $value) {
        $icon = Livewire::test(QueueNavIcon::class);

        expect(fn () => $icon->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([
        ['running', ['made-up']],
        ['newest', ['media' => 1, 'album' => 1]],
    ]);

    it('does not load waiting downloads for the nav icon', function () {
        foreach (range(1, 60) as $i) {
            queueRow('queued', "https://example.com/{$i}");
        }
        queueRow('downloading');
        queueRow('failed');

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (str_starts_with($query->sql, 'select')) {
                $queries[] = $query;
            }
        });
        Livewire::test(QueueNavIcon::class)->call('$refresh');

        // Each query again: only one can return a row for every download it finds.
        $returned = array_map(fn (QueryExecuted $query): int => count(DB::select($query->sql, $query->bindings)), $queries);
        expect($returned)->not->toBeEmpty()
            ->and(max($returned))->toBeLessThan(60);
    });

    it('removes failed downloads from queue on render', function () {
        queueRow('failed', attributes: ['meta' => ['error' => 'Test error']]);

        // Render the component - it should remove failed items
        Livewire::test(QueueNavIcon::class);

        Notification::assertNotified(Notification::make()->title('Download failed')->body('Test error')->danger());
        expect(QueueItem::count())->toBe(0);
    });

    it('tells the user an album was already downloaded and clears the row', function () {
        queueRow('skipped', 'https://imgur.com/a/abc123', attributes: ['meta' => ['error' => 'Already downloaded as album "Trip"']]);

        Livewire::test(QueueNavIcon::class);

        Notification::assertNotified('Already downloaded');
        expect(QueueItem::count())->toBe(0);
    });
});
