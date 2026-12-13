<?php

use App\Filament\Pages\Settings;
use App\Jobs\ExtractCaptionsJob;
use App\Models\CaptionSource;
use App\Models\Media;
use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * A video record whose file is a real MP4 with caption tracks (see
 * videoWithCaptions()).
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $tracks
 */
function videoMediaWithCaptions(array $tracks, string $name = 'Clip-1749134400.mp4'): Media
{
    $file = Storage::disk('public')->path('media/'.$name);
    File::ensureDirectoryExists(dirname($file));
    videoWithCaptions($file, $tracks);

    return Media::factory()->create(['file_name' => $name, 'path' => 'media/'.$name, 'mime_type' => 'video/mp4']);
}

$ffmpeg = @is_executable(trim((string) shell_exec('command -v ffmpeg')));

describe('ExtractCaptionsJob', function () use ($ffmpeg) {
    beforeEach(fn () => Storage::fake('public'));

    it('keeps the captions embedded in a video as caption files beside it', function () {
        $media = videoMediaWithCaptions([['eng', 'English', 'Hello there'], ['deu', 'German (Original)', 'Guten Tag']]);

        (new ExtractCaptionsJob($media->id))->handle();

        $captions = $media->captions()->orderBy('id')->get();
        expect($captions)->toHaveCount(2)
            ->and($captions[0]->only('language', 'label', 'path'))->toBe(['language' => 'en', 'label' => 'English', 'path' => 'media/Clip-1749134400.en.vtt'])
            ->and($captions[0]->source)->toBe(CaptionSource::Embedded)
            ->and($captions[1]->path)->toBe('media/Clip-1749134400.de.vtt')
            ->and(Storage::disk('public')->get('media/Clip-1749134400.en.vtt'))->toStartWith('WEBVTT')->toContain('Hello there');
    })->skip(! $ffmpeg, 'ffmpeg not available');

    it('leaves no temporary files behind', function () {
        $media = videoMediaWithCaptions([['eng', 'English', 'Hello there']]);
        $before = File::isDirectory(storage_path('app/temp')) ? File::directories(storage_path('app/temp')) : [];

        (new ExtractCaptionsJob($media->id))->handle();

        expect(File::directories(storage_path('app/temp')))->toBe($before);
    })->skip(! $ffmpeg, 'ffmpeg not available');

    it('leaves a video that already has caption files alone', function () {
        $media = videoMediaWithCaptions([['eng', 'English', 'Hello there']]);
        $media->captions()->create(['language' => 'de', 'label' => null, 'source' => CaptionSource::Uploader, 'path' => 'media/Clip-1749134400.de.vtt']);

        (new ExtractCaptionsJob($media->id))->handle();

        expect($media->captions()->pluck('language')->all())->toBe(['de'])
            ->and(Storage::disk('public')->exists('media/Clip-1749134400.en.vtt'))->toBeFalse();
    })->skip(! $ffmpeg, 'ffmpeg not available');

    it('does nothing for a video whose file is gone, or a record that is gone', function () {
        $media = Media::factory()->create(['path' => 'media/gone.mp4', 'mime_type' => 'video/mp4']);

        (new ExtractCaptionsJob($media->id))->handle();
        (new ExtractCaptionsJob($media->id + 1))->handle();

        expect($media->captions()->count())->toBe(0);
    });
});

describe('caption extraction', function () {
    beforeEach(fn () => Queue::fake());

    it('queues each video without caption files', function () {
        $without = Media::factory()->create(['mime_type' => 'video/mp4']);
        $with = Media::factory()->create(['mime_type' => 'video/mp4']);
        $with->captions()->create(['language' => 'en', 'label' => null, 'source' => CaptionSource::Automatic, 'path' => 'media/x.en.vtt']);
        Media::factory()->create(['mime_type' => 'image/jpeg']);

        expect(app(MaintenanceService::class)->queueCaptionExtraction())->toBe(1);

        Queue::assertPushed(ExtractCaptionsJob::class, 1);
        Queue::assertPushed(ExtractCaptionsJob::class, fn (ExtractCaptionsJob $job) => $job->mediaId === $without->id);
    });

    it('queues a video once while its extraction is waiting', function () {
        Media::factory()->create(['mime_type' => 'video/mp4']);

        app(MaintenanceService::class)->queueCaptionExtraction();
        app(MaintenanceService::class)->queueCaptionExtraction();

        Queue::assertPushed(ExtractCaptionsJob::class, 1);
    });

    it('runs from the media:extract-captions command', function () {
        Media::factory()->count(2)->create(['mime_type' => 'video/mp4']);

        $this->artisan('media:extract-captions')
            ->expectsOutputToContain('Queued 2 videos')
            ->assertSuccessful();

        Queue::assertPushed(ExtractCaptionsJob::class, 2);
    });

    it('runs from Settings → Maintenance', function () {
        Storage::fake('public');
        Media::factory()->create(['mime_type' => 'video/mp4']);

        Livewire::test(Settings::class)
            ->call('runCaptionExtraction')
            ->assertNotified('Caption extraction queued');

        Queue::assertPushed(ExtractCaptionsJob::class, 1);
    });
});
