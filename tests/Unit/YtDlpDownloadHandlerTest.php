<?php

use App\Models\CaptionSource;
use App\Services\Download\DownloadedCaption;
use App\Services\Download\DownloadOptions;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\Download\YtDlpCaptions;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\Sites\SiteCookieCopy;
use App\Settings\MaintenanceSettings;
use App\Support\Deadline;
use App\Support\MediaFilename;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

function callYtDlpHandler(string $method, mixed ...$args): mixed
{
    return callYtDlpHandlerOn(new YtDlpDownloadHandler, $method, ...$args);
}

function callYtDlpHandlerOn(YtDlpDownloadHandler $handler, string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod($handler, $method))->invoke($handler, ...$args);
}

function parseYtDlpError(string $output): string
{
    return callYtDlpHandler('parseError', $output);
}

describe('YtDlpDownloadHandler commands', function () {
    beforeEach(function () {
        $this->cookiesDir = useTemporaryCookiesDirectory();
        $this->runDir = storage_path('framework/testing/run_'.str_replace('.', '', uniqid('', true)));
        File::ensureDirectoryExists($this->runDir);
        $this->site = makeSite('Example', ['example.com']);
        $this->site->storeCookies(".example.com\tTRUE\t/\tTRUE\t9999999999\tsession\tx\n");
        $this->copy = SiteCookieCopy::create($this->site, $this->runDir);

        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = "--impersonate firefox\n--add-headers \"Referer: https://example.com\"";
        $settings->save();
    });

    afterEach(function () {
        File::deleteDirectory($this->cookiesDir);
        File::deleteDirectory($this->runDir);
    });

    it('gives the metadata command the run\'s copy of the site cookies and the extra arguments', function () {
        $helper = fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        expect(callYtDlpHandler('buildMetadataCommand', 'https://example.com/watch?v=1', $this->copy))->toBe([
            'yt-dlp', '--no-playlist', '--dump-json', '--flat-playlist',
            '--cookies', $this->copy->path,
            '--impersonate', 'firefox', '--add-headers', 'Referer: https://example.com',
            '--', 'https://example.com/watch?v=1',
        ])->and($helper)->toHaveCount(1);
    });

    it('gives the download command the extra arguments right before the URL', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        $command = callYtDlpHandler('buildDownloadCommand', 'https://example.com/watch?v=1', '/tmp/x/%(title)s.%(ext)s', $this->copy);

        expect($command)->toContain('--cookies', $this->copy->path)
            ->and(array_slice($command, -6))->toBe([
                '--impersonate', 'firefox', '--add-headers', 'Referer: https://example.com',
                '--', 'https://example.com/watch?v=1',
            ]);
    });

    it('sends no cookies when the run has none', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        expect(callYtDlpHandler('buildMetadataCommand', 'https://other.example.net/v', null))->not->toContain('--cookies');
    });

    it('runs yt-dlp on a private copy of the site cookies and keeps what it refreshed, even when the run fails', function () {
        $handler = new class extends YtDlpDownloadHandler
        {
            public ?string $cookieFileUsed = null;

            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                $this->cookieFileUsed = $cookies?->path;
                // What yt-dlp does on exit: rewrite its cookie file in place.
                file_put_contents((string) $cookies?->path, ".example.com\tTRUE\t/\tTRUE\t9999999999\tsession\tREFRESHED\n");

                throw new RuntimeException('stop before the download');
            }
        };

        expect(fn () => $handler->download('https://www.example.com/v', 'dl-1'))->toThrow(RuntimeException::class, 'stop before the download');

        expect($handler->cookieFileUsed)->not->toBeNull()->not->toBe($this->site->cookiesPath())
            ->and(file_exists((string) $handler->cookieFileUsed))->toBeFalse()
            ->and(file_get_contents($this->site->cookiesPath()))->toContain('REFRESHED');
    });

    it('gives yt-dlp no more time than the download has left', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        app()->instance(Deadline::class, Deadline::in(50));
        $handler = new class extends YtDlpDownloadHandler
        {
            public ?Process $last = null;

            protected function process(array $command, ?string $workingDirectory): Process
            {
                return $this->last = new Process([PHP_BINARY, '-r', 'exit(1);'], $workingDirectory);
            }
        };

        try {
            $handler->fetch('https://example.com/watch?v=1', $this->runDir);
        } catch (Exception) {
        }

        expect($handler->last?->getTimeout())->toBeLessThanOrEqual(50.0);
    });

    it('keeps a proxy password out of a yt-dlp run that timed out', function () {
        // The timeout message quotes the whole command line.
        fakeYtDlpArgumentHelper(['changed' => ['proxy']]);
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = '--proxy socks5://me:hunter22@proxy.example:1080';
        $settings->save();
        config(['mgd.timeouts.metadata' => 0.3]);
        $handler = new class extends YtDlpDownloadHandler
        {
            protected function process(array $command, ?string $workingDirectory): Process
            {
                return new Process([PHP_BINARY, '-r', 'sleep(5);', '--', ...$command], $workingDirectory);
            }
        };

        expect(fn () => $handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toThrow(function (Exception $e) {
                expect($e->getMessage())->toContain('exceeded the timeout')
                    ->toContain('socks5://me:***@proxy.example:1080')
                    ->not->toContain('hunter22')
                    ->and($e->getPrevious())->toBeNull();
            });
    });

    it('keeps a proxy password out of yt-dlp\'s error output', function () {
        fakeYtDlpArgumentHelper(['changed' => ['proxy']]);
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = '--proxy socks5://me:hunter22@proxy.example:1080';
        $settings->save();
        $handler = new class extends YtDlpDownloadHandler
        {
            protected function process(array $command, ?string $workingDirectory): Process
            {
                return new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "ERROR: Unable to connect to proxy socks5://me:hunter22@proxy.example:1080"); exit(1);'], $workingDirectory);
            }
        };

        expect(fn () => $handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())->toContain('Unable to connect to proxy')->not->toContain('hunter22'));
    });

    it('gives the download command the caption arguments, before the extra arguments so a site can override them', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        $command = callYtDlpHandler('buildDownloadCommand', 'https://example.com/watch?v=1', '/tmp/x/%(title)s.%(ext)s', $this->copy);
        $at = array_search('--ignore-errors', $command, true);

        expect($at)->toBeInt()
            ->and(array_slice($command, (int) $at, count(YtDlpCaptions::arguments('/tmp/x'))))->toBe(YtDlpCaptions::arguments('/tmp/x'))
            ->and($at)->toBeLessThan(array_search('--impersonate', $command, true));
    });

    it('keeps the video when yt-dlp could not download a caption, and logs the caption', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        Log::spy();
        $handler = new class extends YtDlpDownloadHandler
        {
            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                return ['title' => 'Clip'];
            }

            protected function process(array $command, ?string $workingDirectory): Process
            {
                return new Process([PHP_BINARY, '-r', 'file_put_contents("Clip.mp4", "video"); fwrite(STDERR, "WARNING: Unable to download video subtitles for \'en\': HTTP Error 429: Too Many Requests\n");'], $workingDirectory);
            }
        };

        expect($handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toBe(['file' => $this->runDir.'/Clip.mp4', 'title' => 'Clip', 'captions' => []]);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context === [
                'url' => 'https://example.com/watch?v=1',
                'error' => "Unable to download video subtitles for 'en': HTTP Error 429: Too Many Requests",
            ]
        );
    });

    it('keeps yt-dlp\'s warnings out of the message of a failed download', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $handler = new class extends YtDlpDownloadHandler
        {
            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                return ['title' => 'Clip'];
            }

            protected function process(array $command, ?string $workingDirectory): Process
            {
                return new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "WARNING: [youtube] Falling back to generic n function search\nERROR: [youtube] abc: Video unavailable\n"); exit(1);'], $workingDirectory);
            }
        };

        expect(fn () => $handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())
                ->toContain('yt-dlp error: ERROR: [youtube] abc: Video unavailable')
                ->not->toContain('WARNING'));
    });

    it('says the site\'s cookies have expired when yt-dlp warned so and the metadata run failed', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $handler = ytDlpHandlerRunning(ytDlpRunFailingAfterExpiredCookies());

        expect(fn () => $handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())
                ->toStartWith('The Example site\'s cookies have expired. Paste fresh cookies from a logged-in browser into the Example site in Settings → Sites.')
                ->toContain('yt-dlp error: ERROR: [youtube] abc: Sign in to confirm you\'re not a bot')
                ->not->toContain('WARNING'));
    });

    it('says the site\'s cookies have expired when yt-dlp warned so and the download failed', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $handler = ytDlpHandlerRunning(ytDlpRunFailingAfterExpiredCookies(), title: 'Clip');

        expect(fn () => $handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toThrow(fn (Exception $e) => expect($e->getMessage())
                ->toStartWith('The Example site\'s cookies have expired.')
                ->toContain('yt-dlp error: ERROR: [youtube] abc: Sign in to confirm you\'re not a bot')
                ->not->toContain('WARNING'));
    });

    it('keeps the video when yt-dlp warned the cookies have expired but the download worked', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $warning = var_export(ytDlpExpiredCookiesWarning()."\n", true);
        $handler = ytDlpHandlerRunning('file_put_contents("Clip.mp4", "video"); fwrite(STDERR, '.$warning.');', title: 'Clip');

        expect($handler->fetch('https://example.com/watch?v=1', $this->runDir))
            ->toBe(['file' => $this->runDir.'/Clip.mp4', 'title' => 'Clip', 'captions' => []]);
    });

    it('returns the captions yt-dlp wrote with the video', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        $fetched = ytDlpHandlerRunning(ytDlpRunWritingCaptions(), title: 'Clip')->fetch('https://example.com/watch?v=1', $this->runDir);

        expect($fetched['captions'])->toEqual([
            new DownloadedCaption($this->runDir.'/Clip.en.vtt', 'en', 'English', CaptionSource::Uploader),
        ]);
    });

    it('keeps the captions of the video it stores', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        Storage::fake('public');
        Queue::fake();

        $media = ytDlpHandlerRunning(ytDlpRunWritingCaptions(), title: 'Clip')->download('https://example.com/watch?v=1', 'dl-1');

        $caption = $media->captions()->sole();
        expect($caption->language)->toBe('en')
            ->and($caption->source)->toBe(CaptionSource::Uploader)
            ->and($caption->path)->toBe(dirname($media->path).'/'.MediaFilename::captionName($media->file_name, 'en'))
            ->and(Storage::disk('public')->get($caption->path))->toBe("WEBVTT\n");
    });

    it('asks for the caption tracks it chose from the video\'s metadata', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $commands = new ArrayObject;
        $handler = new class($commands) extends YtDlpDownloadHandler
        {
            public function __construct(private ArrayObject $commands)
            {
                parent::__construct();
            }

            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                return ['title' => 'Clip', 'language' => 'de', 'subtitles' => [], 'automatic_captions' => ['de-orig' => [], 'en' => []]];
            }

            protected function process(array $command, ?string $workingDirectory): Process
            {
                $this->commands[] = $command;

                return new Process([PHP_BINARY, '-r', 'file_put_contents("Clip.mp4", "video");'], $workingDirectory);
            }
        };

        $handler->fetch('https://example.com/watch?v=1', $this->runDir);

        $command = $commands[0];
        expect($command[array_search('--sub-langs', $command, true) + 1])->toBe('en,de-orig');
    });

    it('resolves cookies and arguments from the site URL when given', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $handler = new class extends YtDlpDownloadHandler
        {
            public array $command = [];

            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                $this->command = $this->buildMetadataCommand($url, $cookies);

                throw new RuntimeException('stop before the download');
            }
        };

        expect(fn () => $handler->fetch('https://v.redd.it/abc/DASHPlaylist.mpd', $this->runDir, null, 'https://www.example.com/post/1'))
            ->toThrow(RuntimeException::class, 'stop before the download');

        expect($handler->command)->toContain('--cookies')
            ->and($handler->command)->toContain('--impersonate')
            ->and(array_slice($handler->command, -2))->toBe(['--', 'https://v.redd.it/abc/DASHPlaylist.mpd']);
    });

    it('uses the file URL\'s own site without a site URL', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);
        $handler = new class extends YtDlpDownloadHandler
        {
            public array $command = [];

            protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
            {
                $this->command = $this->buildMetadataCommand($url, $cookies);

                throw new RuntimeException('stop before the download');
            }
        };

        expect(fn () => $handler->fetch('https://v.redd.it/abc/DASHPlaylist.mpd', $this->runDir))->toThrow(RuntimeException::class);

        expect($handler->command)->not->toContain('--cookies');
    });

    it('adds the download\'s one-off arguments last, right before the URL', function () {
        fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate', 'concurrent_fragment_downloads']]);
        $handler = (new YtDlpDownloadHandler)->withOptions(new DownloadOptions('-N 4', true));

        expect(array_slice(callYtDlpHandlerOn($handler, 'buildMetadataCommand', 'https://example.com/v', $this->copy), -4))
            ->toBe(['-N', '4', '--', 'https://example.com/v'])
            ->and(array_slice(callYtDlpHandlerOn($handler, 'buildDownloadCommand', 'https://example.com/v', '/tmp/x/%(title)s.%(ext)s', $this->copy), -4))
            ->toBe(['-N', '4', '--', 'https://example.com/v']);
    });

    it('validates the extra arguments again before each command', function () {
        $helper = fakeYtDlpArgumentHelper(['changed' => ['headers', 'impersonate']]);

        callYtDlpHandler('buildMetadataCommand', 'https://example.com/v');
        callYtDlpHandler('buildDownloadCommand', 'https://example.com/v', '/tmp/x/%(title)s.%(ext)s');

        expect($helper)->toHaveCount(2);
    });

    it('fails before running yt-dlp when the extra arguments are rejected', function () {
        fakeYtDlpArgumentHelper([
            'changed' => ['exec_cmd'],
            'used' => [['token' => '--exec', 'option' => '--exec', 'dest' => 'exec_cmd']],
        ]);

        expect(fn () => callYtDlpHandler('buildMetadataCommand', 'https://example.com/v'))
            ->toThrow(InvalidYtDlpArgumentsException::class, '--exec is not allowed');
    });
});

describe('YtDlpDownloadHandler error parsing', function () {
    it('maps the Reddit "IP address" refusal to impersonation, then cookie and update advice', function () {
        $message = parseYtDlpError('ERROR: [Reddit] 1txiqwi: Your IP address is unable to access the Reddit API');

        expect($message)
            ->toContain('Reddit refused the request even with the Reddit site\'s cookies')
            ->toContain('--impersonate firefox')
            ->toContain('fresh Reddit cookies')
            ->toContain('Settings → Sites')
            ->toContain('yt-dlp update')
            ->not->toContain('IP address')
            ->not->toMatch('/\b20\d\d\b/') // no dates
            ->and(strpos($message, '--impersonate firefox'))->toBeLessThan(strpos($message, 'fresh Reddit cookies'));
    });

    it('tells Reddit users without a logged-in session they need cookies and impersonation', function () {
        $raw = 'ERROR: [Reddit] 1txiqwi: Account authentication is required. Use --cookies, ...';

        expect(parseYtDlpError($raw))
            ->toContain('logged-in Reddit account')
            ->toContain('--impersonate firefox')
            ->toContain('Settings → Sites');
    });

    it('puts an error that is not about access before the expired login', function () {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('YouTube', ['youtube.com'])->storeCookies(".youtube.com\tTRUE\t/\tTRUE\t1796688000\tLOGIN_INFO\tx\n");

        try {
            expect(callYtDlpHandler('parseError', "ERROR: [youtube] abc: Video unavailable. This video has been removed by the uploader\n", '', 'https://www.youtube.com/watch?v=abc'))
                ->toBe('yt-dlp error: ERROR: [youtube] abc: Video unavailable. This video has been removed by the uploader. The YouTube site\'s login expired on December 8, 2026. Paste fresh cookies from a logged-in browser into the YouTube site in Settings → Sites.');
        } finally {
            File::deleteDirectory($cookiesDir);
        }
    });

    it('says first that the site\'s login has expired when yt-dlp was refused', function (string $domain, string $login, string $error, string $hint) {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Example', [$domain])->storeCookies(".{$domain}\tTRUE\t/\tTRUE\t1796688000\t{$login}\tx\n");

        try {
            expect(callYtDlpHandler('parseError', $error, '', "https://www.{$domain}/post/1"))
                ->toStartWith("The Example site's login {$hint} on December 8, 2026. Paste fresh cookies")
                ->toEndWith("yt-dlp error: {$error}");
        } finally {
            File::deleteDirectory($cookiesDir);
        }
    })->with([
        ['reddit.com', 'reddit_session', 'ERROR: [Reddit] 1txiqwi: Account authentication is required. Use --cookies, ...', 'expired'],
        ['site.example', 'sessionid', 'ERROR: [generic] Unable to download webpage: HTTP Error 403: Forbidden', 'seems to have expired'],
        ['youtube.com', 'LOGIN_INFO', 'ERROR: [youtube] abc: Sign in to confirm your age. This video may be inappropriate for some users.', 'expired'],
        ['site.example', 'sessionid', 'ERROR: [example] 1: This video is only available for registered users. Use --cookies-from-browser or --cookies for the authentication.', 'seems to have expired'],
    ]);

    it('maps "authentication is required" to a hint about the site\'s cookies', function () {
        $raw = 'ERROR: [instagram] C1x2y3: Account authentication is required. Use --cookies, ...';

        expect(parseYtDlpError($raw))
            ->toContain('requires you to be logged in')
            ->toContain('Settings → Sites')
            ->not->toContain('impersonate');
    });

    it('names the platform yt-dlp reported when no site covers the URL of a run whose cookies expired', function () {
        $output = ytDlpExpiredCookiesWarning('Instagram')."\nERROR: [instagram] abc: Requested content is not available\n";

        expect(callYtDlpHandler('parseError', $output, '', 'https://www.instagram.com/p/abc/'))
            ->toStartWith('The Instagram cookies have expired. Paste fresh cookies from a logged-in browser into the site for this URL in Settings → Sites.')
            ->toContain('yt-dlp error: ERROR: [instagram] abc: Requested content is not available');
    });

    it('does not take an error that mentions rotation for expired cookies', function () {
        expect(parseYtDlpError('ERROR: [generic] abc: the video could not be rotated'))
            ->toBe('yt-dlp error: ERROR: [generic] abc: the video could not be rotated');
    });

    it('maps age-restriction errors to a cookies hint', function () {
        expect(parseYtDlpError('ERROR: [youtube] x: Sign in to confirm your age'))
            ->toContain('age-restricted')
            ->toContain('Settings → Sites');
    });

    it('falls back to the raw yt-dlp error otherwise', function () {
        expect(parseYtDlpError('Some unexpected failure'))
            ->toBe('yt-dlp error: Some unexpected failure');
    });
});

describe('yt-dlp error output with cookie lines', function () {
    it('never repeats a cookie line yt-dlp echoes back', function () {
        $stderr = "WARNING: skipping cookie file entry due to invalid length 8: '.reddit.com\\tTRUE\\t/\\tTRUE\\t0\\treddit_session\\tSECRET-VALUE\\textra\\n'\n"
            ."ERROR: invalid Netscape format cookies file '/tmp/x/cookies.txt': 'www.example.com\\tTRUE\\t/\\tTRUE\\t0\\tsid\\tOTHER-SECRET\\n'\n"
            ."ERROR: [generic] x: Unable to download webpage: HTTP Error 404: Not Found\n";

        expect(parseYtDlpError($stderr))
            ->not->toContain('SECRET-VALUE')
            ->not->toContain('OTHER-SECRET')
            ->toContain('HTTP Error 404');
    });
});

describe('login errors from a run without cookies', function () {
    beforeEach(function () {
        $this->cookiesDir = useTemporaryCookiesDirectory();
    });

    afterEach(function () {
        File::deleteDirectory($this->cookiesDir);
    });

    it('names the host when no site covers it', function () {
        $hint = callYtDlpHandler('noCookiesHint', 'https://youtu.be/x', null);

        expect(callYtDlpHandler('parseError', 'ERROR: [youtube] x: Sign in to confirm your age', $hint))
            ->toContain('No site in Settings → Sites covers youtu.be');
    });

    it('names the site when it has no cookies yet', function () {
        makeSite('YouTube', ['youtube.com']);

        expect(callYtDlpHandler('noCookiesHint', 'https://www.youtube.com/watch?v=x', null))
            ->toContain('The YouTube site in Settings → Sites has no cookies yet')
            ->not->toContain('covers');
    });

    it('adds nothing when the run used the site\'s cookies', function () {
        $site = makeSite('YouTube', ['youtube.com']);
        $site->storeCookies(".youtube.com\tTRUE\t/\tTRUE\t9999999999\tSID\tx\n");
        $runDir = storage_path('framework/testing/run_'.str_replace('.', '', uniqid('', true)));
        File::ensureDirectoryExists($runDir);

        try {
            expect(callYtDlpHandler('noCookiesHint', 'https://www.youtube.com/watch?v=x', SiteCookieCopy::create($site, $runDir)))
                ->toBe('');
        } finally {
            File::deleteDirectory($runDir);
        }
    });
});
