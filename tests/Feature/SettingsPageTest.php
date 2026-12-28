<?php

use App\Filament\Pages\Settings;
use App\Models\Media;
use App\Services\MaintenanceService;
use App\Services\ThumbnailService;
use App\Services\UpdaterService;
use App\Settings\MaintenanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('Settings Page', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('can render the settings page', function () {
        $this->get(Settings::getUrl())
            ->assertSuccessful();
    });

    it('displays settings form', function () {
        $component = Livewire::test(Settings::class);

        $component->assertSuccessful();
    });

    it('loads settings on mount', function () {
        // Set some values in settings
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_schedule_time = '03:00';
        $settings->save();

        $component = Livewire::test(Settings::class);

        $component->assertSet('data.ytdlp_schedule_time', '03:00');
    });

    it('can save ytdlp schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.ytdlp_schedule_time', '02:30')
            ->set('data.ytdlp_day_Mon', true)
            ->set('data.ytdlp_day_Fri', true)
            ->call('saveYtdlpSchedule');

        $component->assertSuccessful();

        $settings = app(MaintenanceSettings::class);
        expect($settings->ytdlp_schedule_time)->toBe('02:30');
        expect($settings->ytdlp_schedule_days)->toContain('Mon');
        expect($settings->ytdlp_schedule_days)->toContain('Fri');
    });

    it('can save duplicates schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.duplicates_schedule_time', '01:00')
            ->set('data.duplicates_day_Sun', true)
            ->call('saveDuplicatesSchedule');

        $component->assertSuccessful();

        $settings = app(MaintenanceSettings::class);
        expect($settings->duplicates_schedule_time)->toBe('01:00');
    });

    it('can save storage schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.storage_cleanup_schedule_time', '05:00')
            ->set('data.storage_cleanup_days_old', 60)
            ->call('saveStorageSchedule');

        $component->assertSuccessful();
    });

    it('can save backup schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.database_backup_schedule_time', '06:00')
            ->set('data.database_backup_retention_days', 14)
            ->call('saveBackupSchedule');

        $component->assertSuccessful();
    });

    it('can save log rotation schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.log_rotation_schedule_time', '07:00')
            ->set('data.log_retention_days', 7)
            ->call('saveLogRotationSchedule');

        $component->assertSuccessful();
    });

    it('can save thumbnail schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.thumbnail_regen_schedule_time', '08:00')
            ->call('saveThumbnailSchedule');

        $component->assertSuccessful();
    });

    it('can save notification settings', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.notifications_enabled', true)
            ->set('data.notification_email', 'test@example.com')
            ->set('data.notify_on_success', true)
            ->set('data.notify_on_failure', true)
            ->call('saveNotificationSettings');

        $component->assertSuccessful();
    });

    it('loads all day checkboxes for all schedules', function () {
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_schedule_days = ['Mon', 'Wed', 'Fri'];
        $settings->duplicates_schedule_days = ['Sun'];
        $settings->storage_cleanup_schedule_days = ['Sat'];
        $settings->save();

        $component = Livewire::test(Settings::class);

        $component->assertSet('data.ytdlp_day_Mon', true);
        $component->assertSet('data.ytdlp_day_Wed', true);
        $component->assertSet('data.ytdlp_day_Fri', true);
        $component->assertSet('data.ytdlp_day_Sun', false);
        $component->assertSet('data.duplicates_day_Sun', true);
        $component->assertSet('data.storage_day_Sat', true);
    });

    // Note: The global save() method is a legacy method that requires all form fields
    // Individual schedule save methods (saveYtdlpSchedule, saveDuplicatesSchedule, etc.)
    // provide better coverage and are the recommended way to save settings
});

describe('Settings Page - Run Actions', function () {
    beforeEach(function () {
        Storage::fake('public');

        // Running a backup writes a file and prunes old ones for real: keep it
        // in a throwaway directory, away from the dev app's live backups.
        $this->backupDir = useTemporaryBackupsDirectory();
    });

    afterEach(function () {
        File::deleteDirectory($this->backupDir);
    });

    it('can run duplicate removal', function () {
        // Create some duplicates
        Media::factory()->create(['name' => 'duplicate.mp4', 'size' => 1000]);
        Media::factory()->create(['name' => 'duplicate.mp4', 'size' => 1000]);

        $component = Livewire::test(Settings::class)
            ->call('runDuplicateRemoval');

        $component->assertSuccessful();
        expect(Media::count())->toBe(1);
    });

    it('can run storage cleanup', function () {
        // Create orphaned file
        Storage::disk('public')->put('media/orphaned.mp4', 'content');

        $component = Livewire::test(Settings::class)
            ->call('runStorageCleanup');

        $component->assertSuccessful();
        Storage::disk('public')->assertMissing('media/orphaned.mp4');
    });

    it('can run log rotation', function () {
        // Mock the MaintenanceService to avoid deleting real log files
        $this->mock(MaintenanceService::class)
            ->shouldReceive('rotateLogs')
            ->once()
            ->andReturn(1);

        $component = Livewire::test(Settings::class)
            ->call('runLogRotation');

        $component->assertSuccessful();
    });

    it('saves the gallery-dl update schedule', function () {
        Livewire::test(Settings::class)
            ->set('data.gallerydl_schedule_time', '04:15')
            ->set('data.gallerydl_day_Tue', true)
            ->set('data.gallerydl_day_Sat', true)
            ->call('saveGalleryDlSchedule')
            ->assertNotified('gallery-dl schedule saved');

        $settings = app(MaintenanceSettings::class);
        expect($settings->gallerydl_schedule_time)->toBe('04:15')
            ->and($settings->gallerydl_schedule_days)->toBe(['Tue', 'Sat']);

        Livewire::test(Settings::class)
            ->assertSet('data.gallerydl_schedule_time', '04:15')
            ->assertSet('data.gallerydl_day_Tue', true)
            ->assertSet('data.gallerydl_day_Mon', false)
            ->assertSeeHtml('wire:click="saveGalleryDlSchedule"')
            ->assertSeeHtml('wire:click="runGalleryDlUpdate"');
    });

    it('can run a gallery-dl update', function () {
        $this->mock(UpdaterService::class)
            ->shouldReceive('checkAndUpdateGalleryDl')
            ->once()
            ->andReturn(true);

        Livewire::test(Settings::class)
            ->call('runGalleryDlUpdate')
            ->assertNotified('gallery-dl is up to date');

        expect(Cache::get('last_gallerydl_update'))->not->toBeNull();
    });

    it('can run ytdlp update', function () {
        // Mock the updater service
        $this->mock(UpdaterService::class)
            ->shouldReceive('checkAndUpdateYtdlp')
            ->once()
            ->andReturn(true);

        $component = Livewire::test(Settings::class)
            ->call('runYtdlpUpdate');

        $component->assertSuccessful();
    });

    it('handles ytdlp update failure', function () {
        // Mock the updater service to return false
        $this->mock(UpdaterService::class)
            ->shouldReceive('checkAndUpdateYtdlp')
            ->once()
            ->andReturn(false);

        $component = Livewire::test(Settings::class)
            ->call('runYtdlpUpdate');

        $component->assertSuccessful();
    });

    it('can run database backup', function () {
        Livewire::test(Settings::class)
            ->call('runBackup')
            ->assertSuccessful()
            ->assertNotified('Backup created successfully');

        $backups = File::glob($this->backupDir.'/backup_*.sqlite');

        expect($backups)->toHaveCount(1)
            ->and(file_get_contents($backups[0], length: 15))->toBe('SQLite format 3');
    });

    it('can run thumbnail regeneration', function () {
        // Mock the thumbnail service
        $this->mock(ThumbnailService::class)
            ->shouldReceive('generateThumbnail')
            ->andReturn('thumbnails/test.jpg');

        $component = Livewire::test(Settings::class)
            ->call('runThumbnailRegeneration');

        $component->assertSuccessful();
    });
});

describe('Settings Page - Schedule Day Configurations', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('saves multiple days for ytdlp schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.ytdlp_schedule_time', '03:00')
            ->set('data.ytdlp_day_Mon', true)
            ->set('data.ytdlp_day_Wed', true)
            ->set('data.ytdlp_day_Fri', true)
            ->call('saveYtdlpSchedule');

        $settings = app(MaintenanceSettings::class);
        expect($settings->ytdlp_schedule_days)->toHaveCount(3);
        expect($settings->ytdlp_schedule_days)->toContain('Mon');
        expect($settings->ytdlp_schedule_days)->toContain('Wed');
        expect($settings->ytdlp_schedule_days)->toContain('Fri');
    });

    it('saves multiple days for storage cleanup schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.storage_cleanup_schedule_time', '04:00')
            ->set('data.storage_day_Sat', true)
            ->set('data.storage_day_Sun', true)
            ->call('saveStorageSchedule');

        $settings = app(MaintenanceSettings::class);
        expect($settings->storage_cleanup_schedule_days)->toContain('Sat');
        expect($settings->storage_cleanup_schedule_days)->toContain('Sun');
    });

    it('saves multiple days for backup schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.database_backup_schedule_time', '02:00')
            ->set('data.backup_day_Mon', true)
            ->set('data.backup_day_Thu', true)
            ->call('saveBackupSchedule');

        $settings = app(MaintenanceSettings::class);
        expect($settings->database_backup_schedule_days)->toContain('Mon');
        expect($settings->database_backup_schedule_days)->toContain('Thu');
    });

    it('saves multiple days for log rotation schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.log_rotation_schedule_time', '01:00')
            ->set('data.log_day_Sun', true)
            ->call('saveLogRotationSchedule');

        $settings = app(MaintenanceSettings::class);
        expect($settings->log_rotation_schedule_days)->toContain('Sun');
    });

    it('saves multiple days for thumbnail regeneration schedule', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.thumbnail_regen_schedule_time', '05:00')
            ->set('data.thumbnail_day_Sat', true)
            ->call('saveThumbnailSchedule');

        $settings = app(MaintenanceSettings::class);
        expect($settings->thumbnail_regen_schedule_days)->toContain('Sat');
    });
});

describe('Settings Page - Notification Settings', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('can save webhook url', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.notifications_enabled', true)
            ->set('data.notification_webhook_url', 'https://hooks.example.com/webhook')
            ->call('saveNotificationSettings');

        $component->assertSuccessful();

        $settings = app(MaintenanceSettings::class);
        expect($settings->notification_webhook_url)->toBe('https://hooks.example.com/webhook');
    });

    it('can disable notifications', function () {
        $settings = app(MaintenanceSettings::class);
        $settings->notifications_enabled = true;
        $settings->save();

        $component = Livewire::test(Settings::class)
            ->set('data.notifications_enabled', false)
            ->call('saveNotificationSettings');

        $settings = app(MaintenanceSettings::class);
        expect($settings->notifications_enabled)->toBeFalse();
    });

    it('can configure notify on success only', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.notify_on_success', true)
            ->set('data.notify_on_failure', false)
            ->call('saveNotificationSettings');

        $settings = app(MaintenanceSettings::class);
        expect($settings->notify_on_success)->toBeTrue();
        expect($settings->notify_on_failure)->toBeFalse();
    });
});

describe('Settings Page - Error Handling', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('handles ytdlp update failure gracefully', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('updateYtDlp')->once()->andReturn(false);
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runYtdlpUpdate');

        $component->assertSuccessful();
    });

    it('handles ytdlp update exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('updateYtDlp')->once()->andThrow(new Exception('Update failed'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runYtdlpUpdate');

        $component->assertSuccessful();
    });

    it('handles duplicate removal exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('removeDuplicates')->once()->andThrow(new Exception('Database error'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runDuplicateRemoval');

        $component->assertSuccessful();
    });

    it('handles storage cleanup exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('cleanupOrphanedFiles')->once()->andThrow(new Exception('Disk error'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runStorageCleanup');

        $component->assertSuccessful();
    });

    it('handles backup exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('createDatabaseBackup')->once()->andThrow(new Exception('Backup failed'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runBackup');

        $component->assertSuccessful();
    });

    it('handles log rotation exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('rotateLogs')->once()->andThrow(new Exception('Log rotation failed'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runLogRotation');

        $component->assertSuccessful();
    });

    it('handles thumbnail regeneration exception', function () {
        $mock = Mockery::mock(MaintenanceService::class);
        $mock->shouldReceive('regenerateThumbnails')->once()->andThrow(new Exception('FFmpeg not found'));
        app()->instance(MaintenanceService::class, $mock);

        $component = Livewire::test(Settings::class)
            ->call('runThumbnailRegeneration');

        $component->assertSuccessful();
    });
});

describe('Settings Page - captions', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('shows the caption settings: on, in English, and in each video\'s own language', function () {
        Livewire::test(Settings::class)
            ->assertSet('data.captions_enabled', true)
            ->assertSet('data.caption_languages', ['en'])
            ->assertSet('data.captions_own_language', true)
            ->assertSee('Caption languages');
    });

    it('links to lists of the language and region codes to use', function () {
        Livewire::test(Settings::class)
            ->assertSeeHtml('href="https://en.wikipedia.org/wiki/List_of_ISO_639_language_codes"')
            ->assertSeeHtml('href="https://en.wikipedia.org/wiki/ISO_3166-1_alpha-2"');
    });

    it('saves the caption languages in their order, and both options', function () {
        Livewire::test(Settings::class)
            ->set('data.caption_languages', ['de', ' en ', 'pt-BR'])
            ->set('data.captions_own_language', false)
            ->set('data.captions_enabled', false)
            ->call('saveConfiguration')
            ->assertHasNoErrors();

        $settings = app(MaintenanceSettings::class);
        expect($settings->caption_languages)->toBe(['de', 'en', 'pt-BR'])
            ->and($settings->captions_own_language)->toBeFalse()
            ->and($settings->captions_enabled)->toBeFalse();
    });

    it('refuses a language that is not a language code', function () {
        $component = Livewire::test(Settings::class)
            ->set('data.caption_languages', ['en', 'en.*'])
            ->call('saveConfiguration')
            ->assertHasErrors(['data.caption_languages']);

        expect($component->errors()->first('data.caption_languages'))->toContain('"en.*" is not a language code')
            ->and(app(MaintenanceSettings::class)->caption_languages)->toBe(['en']);
    });

    it('needs a language while captions are on', function () {
        Livewire::test(Settings::class)
            ->set('data.caption_languages', [])
            ->call('saveConfiguration')
            ->assertHasErrors(['data.caption_languages']);
    });
});

describe('Settings Page - yt-dlp extra arguments', function () {
    beforeEach(function () {
        Storage::fake('public');
    });

    it('saves arguments yt-dlp accepts', function () {
        $helper = fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $text = "--impersonate firefox\n--add-headers \"Referer: https://example.com\"";

        Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', $text)
            ->call('saveConfiguration')
            ->assertHasNoErrors();

        expect(app(MaintenanceSettings::class)->ytdlp_extra_args)->toBe($text)
            ->and($helper)->toHaveCount(1);
    });

    it('refuses to save a denied argument and names it', function () {
        fakeYtDlpArgumentHelper([
            'changed' => ['exec_cmd'],
            'used' => [['token' => '--exec', 'option' => '--exec', 'dest' => 'exec_cmd']],
        ]);

        $component = Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', "--limit-rate 1M\n--exec 'touch /tmp/pwned'")
            ->call('saveConfiguration')
            ->assertHasErrors(['data.ytdlp_extra_args']);

        expect($component->errors()->first('data.ytdlp_extra_args'))->toContain('--exec is not allowed: it runs commands')
            ->and(app(MaintenanceSettings::class)->ytdlp_extra_args)->toBe('');
    });

    it('refuses to save text it cannot parse, without running the helper', function () {
        $helper = fakeYtDlpArgumentHelper();

        $component = Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', '--add-headers "Referer: https://example.com')
            ->call('saveConfiguration')
            ->assertHasErrors(['data.ytdlp_extra_args']);

        expect($component->errors()->first('data.ytdlp_extra_args'))->toContain('Line 1: missing closing double quote')
            ->and($helper)->toHaveCount(0)
            ->and(app(MaintenanceSettings::class)->ytdlp_extra_args)->toBe('');
    });

    it('refuses to save when the arguments cannot be checked', function () {
        fakeYtDlpArgumentHelper('', 1, 'python3: not found');

        $component = Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', '--limit-rate 1M')
            ->call('saveConfiguration')
            ->assertHasErrors(['data.ytdlp_extra_args']);

        expect($component->errors()->first('data.ytdlp_extra_args'))->toContain('Could not check these arguments with yt-dlp')
            ->and(app(MaintenanceSettings::class)->ytdlp_extra_args)->toBe('');
    });

    it('saves cleared arguments without running the helper', function () {
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = '--limit-rate 1M';
        $settings->save();
        $helper = fakeYtDlpArgumentHelper();

        Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', '')
            ->call('saveConfiguration')
            ->assertHasNoErrors();

        expect(app(MaintenanceSettings::class)->ytdlp_extra_args)->toBe('')
            ->and($helper)->toHaveCount(0);
    });
});

describe('Settings Page - Sites', function () {
    it('manages cookies per site instead of one shared cookies file', function () {
        $html = Livewire::test(Settings::class)->assertSuccessful()->html();

        expect($html)->toContain('Sites')
            ->and($html)->not->toContain('Authentication (Cookies)')
            ->and($html)->not->toContain('Upload Cookies File');
    });

    it('never nests forms, so the Sites table\'s modal forms submit themselves', function () {
        // Browsers drop a <form> inside another <form>: a surrounding settings
        // form would swallow the Add site / Edit modal submissions.
        preg_match_all('~<(/?)form\b~i', Livewire::test(Settings::class)->html(), $tags, PREG_SET_ORDER);

        $depth = 0;
        $deepest = 0;
        foreach ($tags as $tag) {
            $depth += $tag[1] === '/' ? -1 : 1;
            $deepest = max($deepest, $depth);
        }

        expect($tags)->not->toBeEmpty()
            ->and($deepest)->toBe(1);
    });
});

describe('Settings Page - download limits', function () {
    $saved = function (): array {
        app()->forgetInstance(MaintenanceSettings::class);
        $settings = app(MaintenanceSettings::class)->refresh();

        return [$settings->download_simultaneous, $settings->download_wait_min, $settings->download_wait_max];
    };

    $enter = fn (string $simultaneous, string $min, string $max) => Livewire::test(Settings::class)
        ->set('data.download_simultaneous', $simultaneous)
        ->set('data.download_wait_min', $min)
        ->set('data.download_wait_max', $max)
        ->call('saveDownloadLimits');

    it('shows the current defaults', function () {
        Livewire::test(Settings::class)
            ->assertSee('Default simultaneous downloads (per site)')
            ->assertSee('Default wait time')
            ->assertSet('data.download_simultaneous', 1)
            ->assertSet('data.download_wait_min', 10)
            ->assertSet('data.download_wait_max', 100);
    });

    it('saves the default limits', function () use ($saved, $enter) {
        $enter('10', '0', '3600')->assertHasNoErrors()->assertNotified('Download limits saved');

        expect($saved())->toBe([10, 0, 3600]);
    });

    it('saves how many downloads run in all, 1 to 10', function () {
        $page = Livewire::test(Settings::class)
            ->assertSee('Simultaneous downloads (all sites together)')
            ->assertSet('data.download_max_running', 4)
            ->set('data.download_max_running', '7')
            ->call('saveDownloadLimits')
            ->assertHasNoErrors();
        expect(app(MaintenanceSettings::class)->refresh()->download_max_running)->toBe(7);

        foreach (['0', '11', ''] as $wrong) {
            $page->set('data.download_max_running', $wrong)->call('saveDownloadLimits')->assertHasErrors('data.download_max_running');
        }
        expect(app(MaintenanceSettings::class)->refresh()->download_max_running)->toBe(7);
    });

    it('takes equal waits as a fixed wait', function () use ($saved, $enter) {
        $enter('1', '7', '7')->assertHasNoErrors();

        expect($saved())->toBe([1, 7, 7]);
    });

    it('refuses a longest wait below the shortest', function () use ($saved, $enter) {
        $enter('2', '30', '29')
            ->assertHasErrors('data.download_wait_max')
            ->assertSee('The longest wait can\'t be shorter than the shortest.');

        expect($saved())->toBe([1, 10, 100]);
    });

    it('refuses 0 or 11 simultaneous downloads', function (string $simultaneous) use ($saved, $enter) {
        $enter($simultaneous, '5', '6')->assertHasErrors('data.download_simultaneous');

        expect($saved())->toBe([1, 10, 100]);
    })->with(['0', '11', '1.5', '']);

    it('refuses waits that are not whole seconds up to an hour', function (string $min, string $max, string $field) use ($saved, $enter) {
        $enter('2', $min, $max)->assertHasErrors("data.{$field}");

        expect($saved())->toBe([1, 10, 100]);
    })->with([
        ['-1', '5', 'download_wait_min'],
        ['1.5', '5', 'download_wait_min'],
        ['', '5', 'download_wait_min'],
        ['5', '3601', 'download_wait_max'],
        ['5', '', 'download_wait_max'],
    ]);

    it('saves nothing else on the page', function () {
        Livewire::test(Settings::class)
            ->set('data.ytdlp_extra_args', '--limit-rate 1M')
            ->call('saveDownloadLimits')
            ->assertHasNoErrors();

        expect(app(MaintenanceSettings::class)->refresh()->ytdlp_extra_args)->toBe('');
    });

    it('is not saved by the other save buttons', function (string $button) use ($saved) {
        fakeYtDlpArgumentHelper();

        Livewire::test(Settings::class)
            ->set('data.download_simultaneous', '5')
            ->call($button)
            ->assertHasNoErrors();

        expect($saved())->toBe([1, 10, 100]);
    })->with(['saveConfiguration', 'saveNotificationSettings', 'saveYtdlpSchedule']);

    it('leaves the errors of other sections alone', function (string $max) {
        fakeYtDlpArgumentHelper();

        Livewire::test(Settings::class)
            ->set('data.caption_languages', ['not a code'])
            ->call('saveConfiguration')
            ->assertHasErrors('data.caption_languages')
            ->set('data.download_wait_max', $max)
            ->call('saveDownloadLimits')
            ->assertHasErrors('data.caption_languages');
    })->with(['saved' => '100', 'refused' => '3601']);

    it('clears its own errors once the values are right', function () use ($enter) {
        $enter('0', '30', '29')
            ->assertHasErrors(['data.download_simultaneous', 'data.download_wait_max'])
            ->set('data.download_simultaneous', '2')
            ->set('data.download_wait_max', '30')
            ->call('saveDownloadLimits')
            ->assertHasNoErrors();
    });

    it('tells the sites table that the defaults changed', function () use ($enter) {
        $enter('2', '5', '6')->assertDispatched('download-limits-saved');
        $enter('0', '5', '6')->assertNotDispatched('download-limits-saved');
    });

    it('groups the two wait fields under their label, each with its own name', function () {
        Livewire::test(Settings::class)
            ->assertSeeHtml('role="group"')
            ->assertSeeHtml('aria-label="Shortest wait"')
            ->assertSeeHtml('aria-label="Longest wait"');
    });
});
