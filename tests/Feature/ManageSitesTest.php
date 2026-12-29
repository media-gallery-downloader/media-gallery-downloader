<?php

use App\Livewire\ManageSites;
use App\Models\Site;
use App\Services\Line\SiteLimits;
use App\Settings\MaintenanceSettings;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function redditCookies(string $value = 'SECRET-VALUE-123'): string
{
    return ".reddit.com\tTRUE\t/\tTRUE\t9999999999\treddit_session\t{$value}\n";
}

beforeEach(function () {
    $this->cookiesDir = useTemporaryCookiesDirectory();
    fakeYtDlpArgumentHelper(['changed' => ['impersonate']]);
});

afterEach(function () {
    File::deleteDirectory($this->cookiesDir);
});

describe('Settings → Sites', function () {
    it('adds a site with pasted cookies and its own arguments', function () {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: [
                'name' => 'Reddit',
                'domains' => ['reddit.com', 'redd.it'],
                'extra_args' => '--impersonate firefox',
                'combine_args' => false,
                'cookies_paste' => redditCookies(),
            ])
            ->assertHasNoTableActionErrors();

        $site = Site::sole();
        expect($site->name)->toBe('Reddit')
            ->and($site->domains)->toBe(['reddit.com', 'redd.it'])
            ->and($site->extra_args)->toBe('--impersonate firefox')
            ->and($site->combine_args)->toBeFalse()
            ->and(file_get_contents($site->cookiesPath()))->toContain('SECRET-VALUE-123');
    });

    it('accepts an uploaded cookies.txt', function () {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: [
                'name' => 'Reddit',
                'domains' => ['reddit.com'],
                'cookies_file' => UploadedFile::fake()->createWithContent('cookies.txt', redditCookies()),
            ])
            ->assertHasNoTableActionErrors();

        expect(file_get_contents(Site::sole()->cookiesPath()))->toContain('SECRET-VALUE-123');
    });

    it('fills in the name and domains from an attached cookies.txt', function () {
        $page = Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->setTableActionData(['cookies_file' => UploadedFile::fake()->createWithContent('cookies.txt',
                redditCookies()."www.reddit.com\tFALSE\t/\tTRUE\t9999999999\ttheme\tx\n")])
            ->assertTableActionDataSet(['name' => 'reddit.com', 'domains' => ['reddit.com', 'redd.it']]);

        expect($page->html())->not->toContain('SECRET-VALUE-123');

        $page->callMountedTableAction()->assertHasNoTableActionErrors();
        expect(Site::sole()->name)->toBe('reddit.com')
            ->and(Site::sole()->hasCookies())->toBeTrue();
    });

    it('keeps a name and domains that are already there when a cookies.txt is attached', function () {
        $file = fn () => UploadedFile::fake()->createWithContent('cookies.txt', redditCookies());

        Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->setTableActionData(['name' => 'My Reddit', 'domains' => ['old.reddit.com']])
            ->setTableActionData(['cookies_file' => $file()])
            ->assertTableActionDataSet(['name' => 'My Reddit', 'domains' => ['old.reddit.com']]);

        Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->setTableActionData(['name' => 'My Reddit'])
            ->setTableActionData(['cookies_file' => $file()])
            ->assertTableActionDataSet(['name' => 'My Reddit', 'domains' => ['reddit.com', 'redd.it']]);

        Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->setTableActionData(['domains' => ['old.reddit.com']])
            ->setTableActionData(['cookies_file' => $file()])
            ->assertTableActionDataSet(['name' => 'reddit.com', 'domains' => ['old.reddit.com']]);
    });

    it('does not guess a site from a cookies.txt with several, or with none', function (string $content) {
        Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->setTableActionData(['cookies_file' => UploadedFile::fake()->createWithContent('cookies.txt', $content)])
            ->assertTableActionDataSet(['name' => null, 'domains' => []]);
    })->with([
        'every site in the browser' => [redditCookies().".bank.example\tTRUE\t/\tTRUE\t9999999999\tsid\tx\n"],
        'not cookies' => ["just some text\n"],
    ]);

    it('deletes the uploaded file once its cookies are stored', function () {
        Storage::fake('local'); // Livewire's temporary-upload disk (config/livewire.php)

        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: [
                'name' => 'Reddit',
                'domains' => ['reddit.com'],
                'cookies_file' => UploadedFile::fake()->createWithContent('cookies.txt', redditCookies()),
            ])
            ->assertHasNoTableActionErrors();

        $leftovers = array_filter(
            Storage::disk('local')->allFiles('livewire-tmp'),
            fn (string $file): bool => str_contains((string) Storage::disk('local')->get($file), 'SECRET-VALUE-123'),
        );
        expect(Site::sole()->hasCookies())->toBeTrue()
            ->and($leftovers)->toBe([]);
    });

    it('refuses a domain another site already has', function () {
        makeSite('Reddit', ['reddit.com']);

        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: ['name' => 'Reddit again', 'domains' => ['Reddit.com']])
            ->assertHasTableActionErrors(['domains']);

        expect(Site::count())->toBe(1);
    });

    it('refuses entries that are not domains', function () {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: ['name' => 'Broken', 'domains' => ['not a domain']])
            ->assertHasTableActionErrors(['domains']);

        expect(Site::count())->toBe(0);
    });

    it('refuses arguments yt-dlp would not allow', function () {
        fakeYtDlpArgumentHelper([
            'changed' => ['exec_cmd'],
            'used' => [['token' => '--exec', 'option' => '--exec', 'dest' => 'exec_cmd']],
        ]);

        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: ['name' => 'Example', 'domains' => ['example.com'], 'extra_args' => '--exec ls'])
            ->assertHasTableActionErrors(['extra_args']);

        expect(Site::count())->toBe(0);
    });

    it('refuses cookies for another site and saves nothing', function () {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: [
                'name' => 'Reddit',
                'domains' => ['reddit.com'],
                'cookies_paste' => ".youtube.com\tTRUE\t/\tTRUE\t9999999999\tLOGIN_INFO\tx\n",
            ])
            ->assertHasTableActionErrors(['cookies_paste']);

        expect(Site::count())->toBe(0);
    });

    it('never shows stored cookie values, only a summary', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());

        $component = Livewire::test(ManageSites::class)->assertSee('1 cookie');
        expect($component->html())->not->toContain('SECRET-VALUE-123');

        $component->mountTableAction('edit', $site);
        expect($component->html())->not->toContain('SECRET-VALUE-123');
    });

    it('shows when the login in the stored cookies expires', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());

        Livewire::test(ManageSites::class)
            ->assertSee('Login expires on November 20, 2286 at the latest')
            ->mountTableAction('edit', $site)
            ->assertSeeInOrder(['Login expires on November 20, 2286 at the latest', 'Stored', 'Login expires on November 20, 2286 at the latest']);
    });

    it('marks a login that has expired', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(str_replace('9999999999', '1796688000', redditCookies()));

        Livewire::test(ManageSites::class)
            ->assertSeeHtml('<span class="text-danger-600 dark:text-danger-400">Login expired on December 8, 2026</span>');
    });

    it('shows no login for a site without cookies', function () {
        makeSite('Reddit', ['reddit.com']);

        Livewire::test(ManageSites::class)->assertSee('None')->assertDontSee('Login');
    });

    it('keeps the stored cookies when a site is edited without new ones', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());

        Livewire::test(ManageSites::class)
            ->callTableAction('edit', $site, data: ['name' => 'Reddit (alt)', 'domains' => ['reddit.com'], 'cookies_paste' => ''])
            ->assertHasNoTableActionErrors();

        expect($site->fresh()->name)->toBe('Reddit (alt)')
            ->and(file_get_contents($site->cookiesPath()))->toContain('SECRET-VALUE-123');
    });

    it('replaces the stored cookies when new ones are pasted', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());

        Livewire::test(ManageSites::class)
            ->callTableAction('edit', $site, data: ['name' => 'Reddit', 'domains' => ['reddit.com'], 'cookies_paste' => redditCookies('FRESH-VALUE-456')])
            ->assertHasNoTableActionErrors();

        expect(file_get_contents($site->cookiesPath()))->toContain('FRESH-VALUE-456')->not->toContain('SECRET-VALUE-123');
    });

    it('lets an edited site keep its own domains', function () {
        $site = makeSite('Reddit', ['reddit.com']);

        Livewire::test(ManageSites::class)
            ->callTableAction('edit', $site, data: ['name' => 'Reddit', 'domains' => ['reddit.com', 'redd.it']])
            ->assertHasNoTableActionErrors();

        expect($site->fresh()->domains)->toBe(['reddit.com', 'redd.it']);
    });

    it('clears a site\'s cookies', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());

        Livewire::test(ManageSites::class)->callTableAction('clearCookies', $site);

        expect($site->fresh()->hasCookies())->toBeFalse();
    });

    it('deletes a site together with its cookie file', function () {
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(redditCookies());
        $cookieFile = $site->cookiesPath();

        Livewire::test(ManageSites::class)->callTableAction('delete', $site);

        expect(Site::count())->toBe(0)
            ->and(file_exists($cookieFile))->toBeFalse();
    });

    it('deletes the selected sites and their cookies in one go', function () {
        $keep = makeSite('Reddit', ['reddit.com']);
        $keep->storeCookies(redditCookies());
        $shop = makeSite('Shop', ['shop.example']);
        $shop->storeCookies(".shop.example\tTRUE\t/\tTRUE\t9999999999\tsid\tshop-secret\n");
        $tracker = makeSite('Tracker', ['tracker.example']);

        Livewire::test(ManageSites::class)
            ->callTableBulkAction('delete', [$shop, $tracker]);

        expect(Site::pluck('name')->all())->toBe(['Reddit'])
            ->and(file_exists($shop->cookiesPath()))->toBeFalse()
            ->and($keep->fresh()->hasCookies())->toBeTrue();
    });
});

describe('Settings → Sites: download limits', function () {
    $site = ['name' => 'Reddit', 'domains' => ['reddit.com']];
    $limits = fn (mixed $simultaneous, mixed $min, mixed $max): array => [
        'simultaneous_downloads' => $simultaneous,
        'wait_min' => $min,
        'wait_max' => $max,
    ];

    it('saves a site\'s own limits', function () use ($site, $limits) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + $limits('3', '5', '30'))
            ->assertHasNoTableActionErrors();

        expect(SiteLimits::for(Site::sole()))->toEqual(new SiteLimits(3, 5, 30));
    });

    it('keeps a site on the defaults when they are empty', function () use ($site, $limits) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + $limits('', '', ''))
            ->assertHasNoTableActionErrors();

        expect(Site::sole()->only('simultaneous_downloads', 'wait_min', 'wait_max'))->toBe($limits(null, null, null));
    });

    it('takes the number of downloads and the wait each on its own', function (array $entered, array $saved) use ($site) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + $entered)
            ->assertHasNoTableActionErrors();

        expect(Site::sole()->only('simultaneous_downloads', 'wait_min', 'wait_max'))->toBe($saved);
    })->with([
        'only downloads at once' => [$limits('10', '', ''), $limits(10, null, null)],
        'only a wait' => [$limits('', '3600', '3600'), $limits(null, 3600, 3600)],
        'a typed 0 is no wait, not the default' => [$limits('', '0', '0'), $limits(null, 0, 0)],
    ]);

    it('refuses only one of a site\'s two wait times', function (string $min, string $max, string $empty) use ($site, $limits) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + $limits('', $min, $max))
            ->assertHasTableActionErrors([$empty])
            ->assertSee('Enter both wait times, or leave both empty.');

        expect(Site::count())->toBe(0);
    })->with([
        'no longest' => ['5', '', 'wait_max'],
        'no shortest' => ['', '5', 'wait_min'],
        'a 0 is filled in' => ['0', '', 'wait_max'],
    ]);

    it('refuses a site\'s longest wait below its shortest', function () use ($site, $limits) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + $limits('', '30', '29'))
            ->assertHasTableActionErrors(['wait_max'])
            ->assertSee('The longest wait can\'t be shorter than the shortest.');

        expect(Site::count())->toBe(0);
    });

    it('refuses limits outside their ranges', function (string $field, string $value) use ($site, $limits) {
        Livewire::test(ManageSites::class)
            ->callTableAction('create', data: $site + [$field => $value] + $limits('1', '0', '3600'))
            ->assertHasTableActionErrors([$field]);

        expect(Site::count())->toBe(0);
    })->with([
        ['simultaneous_downloads', '0'],
        ['simultaneous_downloads', '11'],
        ['simultaneous_downloads', '1.5'],
        ['wait_min', '-1'],
        ['wait_min', '1.5'],
        ['wait_max', '3601'],
    ]);

    it('fills in a site\'s limits and returns it to the defaults when they are cleared', function () use ($limits) {
        $reddit = makeSite('Reddit', ['reddit.com'], $limits(3, 0, 30));

        Livewire::test(ManageSites::class)
            ->mountTableAction('edit', $reddit)
            ->assertTableActionDataSet($limits(3, 0, 30))
            ->setTableActionData($limits('', '', ''))
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        expect($reddit->fresh()->only('simultaneous_downloads', 'wait_min', 'wait_max'))->toBe($limits(null, null, null));
    });

    it('shows the current defaults as placeholders', function () {
        $settings = app(MaintenanceSettings::class);
        $settings->download_simultaneous = 4;
        $settings->download_wait_min = 0;
        $settings->download_wait_max = 45;
        $settings->save();

        $page = Livewire::test(ManageSites::class)->mountTableAction('create');

        foreach (['simultaneous_downloads' => '4', 'wait_min' => '0', 'wait_max' => '45'] as $field => $default) {
            $page->assertFormFieldExists($field, 'mountedTableActionForm',
                fn (TextInput $input): bool => (string) $input->getPlaceholder() === $default);
        }
    });

    it('shows a site\'s limits in the list', function (?int $simultaneous, ?int $min, ?int $max, string $shown) use ($limits) {
        $reddit = makeSite('Reddit', ['reddit.com'], $limits($simultaneous, $min, $max));

        Livewire::test(ManageSites::class)->assertTableColumnStateSet('limits', $shown, $reddit);
    })->with([
        'both' => [2, 5, 10, '2 at once, 5 to 10 s'],
        'a fixed wait' => [2, 10, 10, '2 at once, 10 s'],
        'no wait' => [2, 0, 0, '2 at once, no wait'],
        'the default wait' => [2, null, null, '2 at once, 10 to 100 s'],
        'the default number' => [null, 5, 10, '1 at once, 5 to 10 s'],
        'neither' => [null, null, null, 'Default'],
        'a shortest wait past the default longest' => [null, 200, null, '1 at once, 200 s'],
        'a longest wait below the default shortest' => [null, null, 0, '1 at once, 10 s'],
    ]);

    it('shows the new defaults as soon as they are saved', function () {
        $reddit = makeSite('Reddit', ['reddit.com'], ['simultaneous_downloads' => 2]);
        $page = Livewire::test(ManageSites::class)->assertTableColumnStateSet('limits', '2 at once, 10 to 100 s', $reddit);

        $settings = app(MaintenanceSettings::class);
        $settings->download_wait_min = 20;
        $settings->download_wait_max = 30;
        $settings->save();

        $page->dispatch('download-limits-saved')->assertTableColumnStateSet('limits', '2 at once, 20 to 30 s', $reddit);
    });

    it('groups the two wait fields under their label, each with its own name', function () {
        Livewire::test(ManageSites::class)
            ->mountTableAction('create')
            ->assertSeeHtml('role="group"')
            ->assertSeeHtml('aria-label="Shortest wait"')
            ->assertSeeHtml('aria-label="Longest wait"')
            ->assertSeeInOrder(['Wait time', 'to', 'seconds', 'Leave empty to use the default.']);
    });
});
