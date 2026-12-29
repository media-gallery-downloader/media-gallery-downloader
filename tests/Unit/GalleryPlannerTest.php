<?php

use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryRefusedException;
use App\Settings\MaintenanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->workDir = storage_path('framework/testing/plan_'.str_replace('.', '', uniqid('', true)));
    File::ensureDirectoryExists($this->workDir);
});

afterEach(function () {
    File::deleteDirectory($this->workDir);
});

function planFor(string $url, string $workDir, ?DownloadOptions $options = null)
{
    return app(GalleryPlanner::class)->plan($url, $options ?? DownloadOptions::none(), $workDir);
}

describe('GalleryPlanner', function () {
    it('sends unsupported URLs to yt-dlp', function () {
        fakeGalleryDlProcesses([['exit' => 64]]);

        expect(planFor('https://www.youtube.com/watch?v=x', $this->workDir)->kind)->toBe(GalleryPlanKind::YtDlp);
    });

    it('sends a post whose links gallery-dl does not support to yt-dlp', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('link-only')], ['exit' => 64]]);

        expect(planFor('https://www.reddit.com/r/videos/comments/lnk0001/x/', $this->workDir)->kind)->toBe(GalleryPlanKind::YtDlp);
    });

    it('sends a single video to yt-dlp', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('imgur-single-video')]]);

        expect(planFor('https://imgur.com/gallery/well-if-you-put-that-way-MbJZv2N', $this->workDir)->kind)->toBe(GalleryPlanKind::YtDlp);
    });

    it('plans a single image', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('imgur-single-image')]]);

        $plan = planFor('https://imgur.com/Ab3dE7g', $this->workDir);

        expect($plan->kind)->toBe(GalleryPlanKind::SingleImage)
            ->and($plan->post?->items)->toHaveCount(1);
    });

    it('plans an album for two or more items', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('reddit-gallery')]]);

        $plan = planFor('https://www.reddit.com/r/OldSchoolCool/comments/1yijy9d/shakira_in_the_1990s/', $this->workDir);

        expect($plan->kind)->toBe(GalleryPlanKind::Album)
            ->and($plan->post?->siteKey())->toBe('reddit:1yijy9d');
    });

    it('refuses a collection', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('collection')]]);

        expect(fn () => planFor('https://www.reddit.com/r/OldSchoolCool/', $this->workDir))
            ->toThrow(GalleryRefusedException::class, 'This is a Reddit subreddit page; mgd downloads single posts.');
    });

    it('adds the media of the posts a post links to, each listed with its own site\'s settings', function () {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Imgur', ['imgur.com'])->storeCookies(".imgur.com\tTRUE\t/\tTRUE\t9999999999\tsid\tx\n");
        $commands = fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('reddit-with-links')],
            ['stdout' => galleryDlFixture('imgur-album')],
            ['stdout' => galleryDlFixture('imgur-album')],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);

        $plan = planFor('https://www.reddit.com/r/x/comments/lnk0002/y/', $this->workDir);

        expect($plan->kind)->toBe(GalleryPlanKind::Album)
            ->and(array_map(fn ($item) => $item->sourceUrl, $plan->post->items))->toBe([
                'https://www.reddit.com/r/x/comments/lnk0002/y/',
                'https://imgur.com/a/AbC1234', 'https://imgur.com/a/AbC1234', 'https://imgur.com/a/AbC1234',
                'https://imgur.com/Ab3dE7g',
            ])
            ->and($plan->post->siteKey())->toBe('reddit:lnk0002')
            ->and($plan->post->failedLinks)->toBe([])
            ->and(end($commands[1]))->toBe('https://imgur.com/a/AbC1234')
            ->and(end($commands[3]))->toBe('https://imgur.com/Ab3dE7g')
            ->and($commands[0])->not->toContain('--cookies')
            ->and($commands[1])->toContain('--cookies');

        File::deleteDirectory($cookiesDir);
    });

    it('keeps the post\'s own media when a post it links to cannot be read', function () {
        fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('reddit-with-links')],
            ['stdout' => galleryDlFixture('aborted')],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);

        $plan = planFor('https://www.reddit.com/r/x/comments/lnk0002/y/', $this->workDir);

        expect($plan->kind)->toBe(GalleryPlanKind::Album)
            ->and($plan->post->items)->toHaveCount(2)
            ->and($plan->post->failedLinks)->toHaveCount(1)
            ->and($plan->post->failedLinks[0])->toStartWith('Linked post https://imgur.com/a/AbC1234 could not be read: ')
            ->and($plan->post->failedLinks[0])->toContain('blocked by network security');
    });

    it('fails with the linked post\'s reason when that post was all there was', function () {
        fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('reddit-one-link')],
            ['stdout' => galleryDlFixture('aborted')],
        ]);

        expect(fn () => planFor('https://www.reddit.com/r/x/comments/lnk0003/y/', $this->workDir))
            ->toThrow(GalleryDlException::class, 'Linked post https://imgur.com/a/AbC1234 could not be read: ');
    });

    it('lists no further linked posts once one is throttled, and names that one first', function () {
        $links = array_map(fn (int $n) => [6, "https://imgur.com/link{$n}", ['category' => 'reddit']], range(1, 3));
        $commands = fakeGalleryDlProcesses([
            ['stdout' => json_encode([
                [2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'thr0001', 'title' => 'Throttled links']],
                [3, 'https://i.redd.it/own0001.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
                [3, 'https://i.redd.it/own0002.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
                ...$links,
            ])],
            ['stdout' => galleryDlFixture('aborted')],
            ['stdout' => json_encode([[-1, ['error' => 'HttpError', 'message' => "'429 Too Many Requests' for 'https://imgur.com/link2'"]]])],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);

        $plan = planFor('https://www.reddit.com/r/x/comments/thr0001/y/', $this->workDir);

        expect($commands)->toHaveCount(3)
            ->and($plan->post->items)->toHaveCount(2)
            ->and($plan->post->failedLinks)->toHaveCount(2)
            ->and($plan->post->failedLinks[0])->toStartWith('Linked post https://imgur.com/link2 could not be read: ')->toContain('429 Too Many Requests')
            ->and($plan->post->failedLinks[1])->toStartWith('Linked post https://imgur.com/link1 could not be read: ');
    });

    it('keeps the linked posts read before a throttled one', function () {
        $commands = fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('reddit-with-links')],
            ['stdout' => galleryDlFixture('imgur-single-image')],
            ['stdout' => json_encode([[-1, ['error' => 'HttpError', 'message' => "'429 Too Many Requests'"]]])],
        ]);

        $plan = planFor('https://www.reddit.com/r/x/comments/lnk0002/y/', $this->workDir);

        expect($commands)->toHaveCount(3)
            ->and($plan->post->items)->toHaveCount(2)
            ->and($plan->post->failedLinks)->toHaveCount(1);
    });

    it('fails with the throttled link\'s reason when the post has nothing of its own', function () {
        $commands = fakeGalleryDlProcesses([
            ['stdout' => json_encode([
                [2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'thr0002', 'title' => 'Only links']],
                ...array_map(fn (int $n) => [6, "https://imgur.com/link{$n}", ['category' => 'reddit']], range(1, 3)),
            ])],
            ['stdout' => galleryDlFixture('aborted')],
            ['stdout' => json_encode([[-1, ['error' => 'HttpError', 'message' => "'429 Too Many Requests'"]]])],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);

        expect(fn () => planFor('https://www.reddit.com/r/x/comments/thr0002/y/', $this->workDir))
            ->toThrow(GalleryDlException::class, 'Linked post https://imgur.com/link2 could not be read: ')
            ->and($commands)->toHaveCount(3);
    });

    it('fails with the throttled link\'s reason rather than save a single item', function (bool $ownImage) {
        $link = fn (int $n) => [6, "https://imgur.com/link{$n}", ['category' => 'reddit']];
        $commands = fakeGalleryDlProcesses([
            ['stdout' => json_encode([
                [2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'thr0003', 'title' => 'One item so far']],
                ...($ownImage
                    ? [[3, 'https://i.redd.it/own0001.jpg', ['category' => 'reddit', 'extension' => 'jpg']], $link(2), $link(3)]
                    : [$link(1), $link(2)]),
            ])],
            ...($ownImage ? [] : [['stdout' => galleryDlFixture('imgur-single-image')]]),
            ['stdout' => json_encode([[-1, ['error' => 'HttpError', 'message' => "'429 Too Many Requests'"]]])],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);

        expect(fn () => planFor('https://www.reddit.com/r/x/comments/thr0003/y/', $this->workDir))
            ->toThrow(GalleryDlException::class, 'Linked post https://imgur.com/link2 could not be read: ')
            ->and($commands)->toHaveCount($ownImage ? 2 : 3);
    })->with(['one image of its own' => true, 'one image from a link' => false]);

    it('downloads a single item when a linked post could not be read for another reason', function () {
        fakeGalleryDlProcesses([
            ['stdout' => json_encode([
                [2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'one0001', 'title' => 'One image']],
                [3, 'https://i.redd.it/own0001.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
                [6, 'https://imgur.com/a/AbC1234', ['category' => 'reddit']],
            ])],
            ['stdout' => galleryDlFixture('aborted')],
        ]);

        $plan = planFor('https://www.reddit.com/r/x/comments/one0001/y/', $this->workDir);

        expect($plan->kind)->toBe(GalleryPlanKind::SingleImage)
            ->and($plan->post->failedLinks)->toHaveCount(1);
    });

    it('leaves out a link to a collection page', function () {
        fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('reddit-with-links')],
            ['stdout' => galleryDlFixture('collection')],
            ['stdout' => galleryDlFixture('imgur-single-image')],
        ]);
        Log::spy();

        $plan = planFor('https://www.reddit.com/r/x/comments/lnk0002/y/', $this->workDir);

        expect($plan->post->items)->toHaveCount(2)
            ->and($plan->post->failedLinks)->toBe([]);
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => str_contains($context['links']['https://imgur.com/a/AbC1234'] ?? '', 'mgd downloads single posts'));
    });

    it('follows at most 20 of a post\'s links and says it left some out', function () {
        $messages = [[2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'many001', 'title' => 'Many links']]];
        foreach (range(1, 21) as $n) {
            $messages[] = [6, "https://imgur.com/link{$n}", ['category' => 'reddit']];
        }
        $commands = fakeGalleryDlProcesses([['stdout' => json_encode($messages)], ['stdout' => galleryDlFixture('imgur-single-image')]]);
        Log::spy();

        planFor('https://www.reddit.com/r/x/comments/many001/y/', $this->workDir);

        expect($commands)->toHaveCount(21)
            ->and(array_map(fn (array $command) => end($command), array_slice($commands->getArrayCopy(), 1)))->not->toContain('https://imgur.com/link21');
        Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains($message, 'more than 20'));
    });

    it('refuses a page of nothing but links to posts', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('link-collection')]]);

        expect(fn () => planFor('https://imgur.com/user/someone/posts', $this->workDir))
            ->toThrow(GalleryRefusedException::class, 'This is an Imgur user page; mgd downloads single posts.');
    });

    it('lets a gallery-dl failure through instead of falling back', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('aborted')]]);

        expect(fn () => planFor('https://www.reddit.com/r/a/comments/1/b/', $this->workDir))
            ->toThrow(GalleryDlException::class, 'blocked by network security');
    });

    it('says when the site has no cookies yet', function () {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Reddit', ['reddit.com']);
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('aborted')]]);

        expect(fn () => planFor('https://www.reddit.com/r/a/comments/1/b/', $this->workDir))
            ->toThrow(GalleryDlException::class, "You've been blocked by network security. The Reddit site in Settings → Sites has no cookies yet: if the site needs a login, add cookies from a logged-in browser there.");

        File::deleteDirectory($cookiesDir);
    });

    it('says when no site covers the URL', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('aborted')]]);

        expect(fn () => planFor('https://www.reddit.com/r/a/comments/1/b/', $this->workDir))
            ->toThrow(GalleryDlException::class, "You've been blocked by network security. No site in Settings → Sites covers www.reddit.com yet: if the site needs a login, add one with cookies from a logged-in browser.");
    });

    it('says that the login may have ended when the site refuses one that has not expired', function (string $error) {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Reddit', ['reddit.com'])->storeCookies(".reddit.com\tTRUE\t/\tTRUE\t9999999999\treddit_session\tx\n");
        fakeGalleryDlProcesses([['stdout' => json_encode([[-1, ['error' => 'AbortExtraction', 'message' => $error]]])]]);

        try {
            expect(fn () => planFor('https://www.reddit.com/r/a/comments/1/b/', $this->workDir))
                ->toThrow(GalleryDlException::class, "The Reddit site's login may have ended, although its cookies haven't expired. Paste fresh cookies from a logged-in browser into the Reddit site in Settings → Sites.");
        } finally {
            File::deleteDirectory($cookiesDir);
        }
    })->with([
        "\"You've been blocked by network security.\"",
        "'403 Forbidden' for 'https://www.reddit.com/comments/1/.json'",
        "'401 Unauthorized' for 'https://www.reddit.com/comments/1/.json'",
        'Insufficient privileges to access this resource',
        'Account credentials required',
        "'authenticated cookies' needed to access this post",
        'Login required',
    ]);

    it('does not blame a login that has not expired for other failures', function (string $error) {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Reddit', ['reddit.com'])->storeCookies(".reddit.com\tTRUE\t/\tTRUE\t9999999999\treddit_session\tx\n");
        fakeGalleryDlProcesses([['stdout' => json_encode([[-1, ['error' => 'AbortExtraction', 'message' => $error]]])]]);

        try {
            planFor('https://www.reddit.com/r/a/comments/1/b/', $this->workDir);
            $this->fail('No exception thrown');
        } catch (GalleryDlException $e) {
            expect($e->getMessage())->toContain(trim($error, "'"))
                ->not->toContain('Settings → Sites');
        } finally {
            File::deleteDirectory($cookiesDir);
        }
    })->with([
        'gone' => 'Requested submission could not be found',
        'server trouble' => "'503 Service Unavailable' for 'https://www.reddit.com/comments/1/login_403/.json'",
        'bot check' => "Cloudflare challenge (403 Forbidden) for 'https://www.reddit.com/comments/1/.json'",
    ]);

    it('says when the site\'s login has expired', function (string $domain, string $login, string $hint) {
        $cookiesDir = useTemporaryCookiesDirectory();
        makeSite('Example', [$domain])->storeCookies(".{$domain}\tTRUE\t/\tTRUE\t1796688000\t{$login}\tx\n");
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('aborted')]]);

        try {
            expect(fn () => planFor("https://www.{$domain}/post/1", $this->workDir))
                ->toThrow(GalleryDlException::class, "You've been blocked by network security. The Example site's login {$hint} on December 8, 2026. Paste fresh cookies");
        } finally {
            File::deleteDirectory($cookiesDir);
        }
    })->with([['reddit.com', 'reddit_session', 'expired'], ['site.example', 'sessionid', 'seems to have expired']]);

    it('passes the yt-dlp proxy to gallery-dl', function () {
        $settings = app(MaintenanceSettings::class);
        $settings->ytdlp_extra_args = '--proxy http://p:3128';
        $settings->save();
        fakeYtDlpArgumentHelper([
            'changed' => ['proxy'],
            'network' => ['proxy' => 'http://p:3128', 'source_address' => null, 'ratelimit' => null],
        ]);
        $commands = fakeGalleryDlProcesses([['stdout' => galleryDlFixture('reddit-gallery')]]);

        planFor('https://www.reddit.com/r/a/comments/1yijy9d/b/', $this->workDir);

        $proxy = array_search('--proxy', $commands[0], true);
        expect($proxy)->not->toBeFalse()
            ->and($commands[0][$proxy + 1])->toBe('http://p:3128');
    });

    it('hands gallery-dl the matching site\'s cookies', function () {
        $cookiesDir = useTemporaryCookiesDirectory();
        $site = makeSite('Reddit', ['reddit.com']);
        $site->storeCookies(".reddit.com\tTRUE\t/\tTRUE\t9999999999\treddit_session\tx\n");
        $commands = fakeGalleryDlProcesses([['stdout' => galleryDlFixture('reddit-gallery')]]);

        planFor('https://www.reddit.com/r/a/comments/1yijy9d/b/', $this->workDir);

        $cookies = array_search('--cookies', $commands[0], true);
        expect($cookies)->not->toBeFalse()
            ->and(str_starts_with($commands[0][$cookies + 1], $this->workDir))->toBeTrue();

        File::deleteDirectory($cookiesDir);
    });
});
