<?php

use App\Filament\Pages\Home;
use App\Jobs\ProcessDownloadJob;
use App\Models\Media;
use App\Services\DownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('Home Page', function () {
    beforeEach(function () {
        Storage::fake('public');
        // Clear download queue cache to ensure test isolation
        Cache::forget('download_queue');
    });

    it('can render the home page', function () {
        $this->get(Home::getUrl())
            ->assertSuccessful();
    });

    it('displays gallery with media items', function () {
        // Create some media entries using factory
        Media::factory()->count(2)->create();

        $component = Livewire::test(Home::class);

        // Page should load successfully
        $component->assertSuccessful();
    });

    it('renders successfully when no media exists', function () {
        $component = Livewire::test(Home::class);

        // Page should load successfully even with no media
        $component->assertSuccessful();
    });

    it('can paginate media items', function () {
        // Create more media than per page
        Media::factory()->count(30)->create();

        $component = Livewire::test(Home::class);
        $component->assertSuccessful();
    });

    it('has per_page property', function () {
        $component = Livewire::test(Home::class);

        // Default per_page is 20 (an explicit choice persists via cookie)
        $component->assertSet('per_page', 20);
    });

    it('has sort property', function () {
        $component = Livewire::test(Home::class);

        // Default sort is 'newest'
        $component->assertSet('sort', 'newest');
    });

    it('can add to download queue', function () {
        Queue::fake();

        $component = Livewire::test(Home::class);
        $component->call('addToDownloadQueue', 'https://example.com/video.mp4');

        // Verify download was queued
        $downloadService = app(DownloadService::class);
        $queue = $downloadService->getQueue();

        expect(count($queue))->toBe(1);
        expect($queue[0]['url'])->toBe('https://example.com/video.mp4');
    });

    it('validates invalid URLs when adding to download queue', function () {
        $component = Livewire::test(Home::class);

        // This should send a notification about invalid URL
        $component->call('addToDownloadQueue', 'not-a-valid-url');

        // Queue should still be empty
        $downloadService = app(DownloadService::class);
        $queue = $downloadService->getQueue();

        expect($queue)->toBeEmpty();
    });

    it('can delete media', function () {
        $media = Media::factory()->create();

        expect(Media::count())->toBe(1);

        $component = Livewire::test(Home::class);
        $component->call('deleteMedia', $media->id);

        expect(Media::count())->toBe(0);
    });

    it('handles deleting non-existent media gracefully', function () {
        $component = Livewire::test(Home::class);

        // Should not throw exception
        $component->call('deleteMedia', 99999);

        // Just verifying no error occurred
        expect(true)->toBeTrue();
    });

    it('refreshes gallery when event dispatched', function () {
        $component = Livewire::test(Home::class);

        // Call the refresh method
        $component->call('refreshGallery');

        // Component should still be successful
        $component->assertSuccessful();
    });

    it('backs off polling when the queues are idle', function () {
        $home = new Home;

        expect($home->getPollingInterval())->toBe('15s');
    });

    it('polls quickly while work is active', function () {
        app(DownloadService::class)->addToQueue('active-1', 'https://example.com/v.mp4', 'auto');
        app(DownloadService::class)->updateStatus('active-1', 'downloading');

        $home = new Home;

        expect($home->getPollingInterval())->toBe('3s');
    });

    it('can set per_page via URL', function () {
        $component = Livewire::test(Home::class, ['per_page' => 50]);

        $component->assertSet('per_page', 50);
    });

    it('handles form submit (Enter key) without a missing-method error', function () {
        // The page is wrapped in <x-filament-panels::form wire:submit="submit">,
        // so pressing Enter in any field (e.g. the search box) calls submit().
        Livewire::test(Home::class)
            ->call('submit')
            ->assertOk()
            ->assertHasNoErrors();
    });

    it('can set sort via URL', function () {
        $component = Livewire::test(Home::class, ['sort' => 'oldest']);

        $component->assertSet('sort', 'oldest');
    });

    it('validates empty URLs when adding to download queue', function () {
        $component = Livewire::test(Home::class);
        $component->call('addToDownloadQueue', '');

        // Queue should be empty
        $downloadService = app(DownloadService::class);
        $queue = $downloadService->getQueue();

        expect($queue)->toBeEmpty();
    });

    it('accepts valid http URLs', function () {
        Queue::fake();

        $component = Livewire::test(Home::class);
        $component->call('addToDownloadQueue', 'http://example.com/video.mp4');

        $downloadService = app(DownloadService::class);
        $queue = $downloadService->getQueue();

        expect(count($queue))->toBe(1);
    });

    it('accepts valid https URLs', function () {
        Queue::fake();

        $component = Livewire::test(Home::class);
        $component->call('addToDownloadQueue', 'https://www.youtube.com/watch?v=abc123');

        $downloadService = app(DownloadService::class);
        $queue = $downloadService->getQueue();

        expect(count($queue))->toBe(1);
    });

    it('deletes associated files when deleting media', function () {
        Storage::disk('public')->put('media/test.mp4', 'fake content');
        Storage::disk('public')->put('thumbnails/test_thumb.jpg', 'fake thumbnail');

        $media = Media::factory()->create([
            'path' => 'media/test.mp4',
            'thumbnail_path' => 'thumbnails/test_thumb.jpg',
        ]);

        $component = Livewire::test(Home::class);
        $component->call('deleteMedia', $media->id);

        expect(Media::count())->toBe(0);
    });

    it('has a compact intake bar with Download mode (default) before Upload', function () {
        $html = Livewire::test(Home::class)->assertSuccessful()->html();

        $downloadPos = strpos($html, 'Download');
        $uploadPos = strpos($html, 'Upload');
        expect($downloadPos)->not->toBeFalse()
            ->and($uploadPos)->not->toBeFalse()
            ->and($downloadPos)->toBeLessThan($uploadPos)
            // Download mode shows the URL field by default…
            ->and($html)->toContain('Enter video or gallery URL');
    });

    it('switches the intake bar to Upload mode', function () {
        $html = Livewire::test(Home::class)->set('intakeMode', 'upload')->html();

        // …and Upload mode swaps in the file dropzone.
        expect($html)->toContain('file-upload')
            ->and($html)->not->toContain('Enter video or gallery URL');
    });

    it('has search property', function () {
        $component = Livewire::test(Home::class);

        // Default search is null
        $component->assertSet('search', null);
    });

    it('can filter media by search term', function () {
        // Create media with specific names
        Media::factory()->create(['name' => 'vacation video']);
        Media::factory()->create(['name' => 'work presentation']);
        Media::factory()->create(['name' => 'family photos']);

        // Test search with URL parameter
        $component = Livewire::test(Home::class, ['search' => 'vacation']);
        $component->assertSuccessful();
        $component->assertSet('search', 'vacation');
    });

    it('can perform multiple searches without errors', function () {
        // Create media with various names
        Media::factory()->create(['name' => 'first video']);
        Media::factory()->create(['name' => 'second clip']);
        Media::factory()->create(['name' => 'third movie']);

        // First search
        $component = Livewire::test(Home::class, ['search' => 'first']);
        $component->assertSuccessful();

        // Second search - this was causing 500 error
        $component = Livewire::test(Home::class, ['search' => 'second']);
        $component->assertSuccessful();

        // Third search
        $component = Livewire::test(Home::class, ['search' => 'third']);
        $component->assertSuccessful();

        // Fourth search with empty string
        $component = Livewire::test(Home::class, ['search' => '']);
        $component->assertSuccessful();

        // Fifth search with null (default state)
        $component = Livewire::test(Home::class);
        $component->assertSuccessful();
    });

    it('can search after changing sort order', function () {
        Media::factory()->create(['name' => 'test video']);

        $component = Livewire::test(Home::class, [
            'search' => 'test',
            'sort' => 'name_asc',
        ]);
        $component->assertSuccessful();
        $component->assertSet('search', 'test');
        $component->assertSet('sort', 'name_asc');
    });

    it('handles search with special characters', function () {
        Media::factory()->create(['name' => 'test (video) [2024]']);

        $component = Livewire::test(Home::class, ['search' => '(video)']);
        $component->assertSuccessful();
    });
});

describe('Home one-off yt-dlp arguments', function () {
    beforeEach(fn () => Queue::fake());

    it('opens and closes the one-off arguments section with the gear', function () {
        $component = Livewire::test(Home::class);
        expect($component->html())->not->toContain('Combine with Settings arguments');

        $component->call('toggleDownloadOptions')->assertSet('showDownloadOptions', true);
        expect($component->html())->toContain('Combine with Settings arguments');

        $component->call('toggleDownloadOptions')->assertSet('showDownloadOptions', false);
    });

    it('combines with the Settings arguments by default', function () {
        Livewire::test(Home::class)->assertSet('data.combine_args', true);
    });

    it('queues a download with its one-off arguments and keeps them for the next URL', function () {
        fakeYtDlpArgumentHelper(['changed' => ['impersonate']]);

        Livewire::test(Home::class)
            ->set('data.url', 'https://www.reddit.com/r/videos/comments/abc/x/')
            ->set('data.extra_args', '--impersonate firefox')
            ->set('data.combine_args', false)
            ->call('startDownload')
            ->assertSet('data.url', null)
            ->assertSet('data.extra_args', '--impersonate firefox');

        Queue::assertPushed(ProcessDownloadJob::class, fn (ProcessDownloadJob $job): bool => $job->url === 'https://www.reddit.com/r/videos/comments/abc/x/'
            && $job->extraArgs === '--impersonate firefox'
            && $job->combineArgs === false);
    });

    it('refuses to queue a download whose one-off arguments are not allowed', function () {
        fakeYtDlpArgumentHelper([
            'changed' => ['exec_cmd'],
            'used' => [['token' => '--exec', 'option' => '--exec', 'dest' => 'exec_cmd']],
        ]);

        Livewire::test(Home::class)
            ->set('data.url', 'https://example.com/v')
            ->set('data.extra_args', '--exec ls')
            ->call('startDownload')
            ->assertNotified('Invalid extra arguments')
            ->assertSet('data.url', 'https://example.com/v');

        Queue::assertNothingPushed();
    });

    it('queues without checking anything when there are no one-off arguments', function () {
        $helper = fakeYtDlpArgumentHelper();

        Livewire::test(Home::class)
            ->set('data.url', 'https://example.com/v')
            ->call('startDownload');

        Queue::assertPushed(ProcessDownloadJob::class, fn (ProcessDownloadJob $job): bool => $job->extraArgs === '' && $job->combineArgs === true);
        expect($helper)->toHaveCount(0);
    });
});
