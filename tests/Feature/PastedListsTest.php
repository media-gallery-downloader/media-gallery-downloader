<?php

use App\Filament\Pages\Home;
use App\Filament\Pages\Queue;
use App\Jobs\ProcessDownloadJob;
use App\Livewire\QueueNavIcon;
use App\Models\Album;
use App\Models\DownloadGroup;
use App\Models\FailedDownload;
use App\Models\Media;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\Download\GalleryPlan;
use App\Services\Download\GalleryPlanKind;
use App\Services\Download\GalleryPlanner;
use App\Services\Download\PastedLinks;
use App\Services\Download\PlaylistFoundException;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\Line\Outcome;
use App\Services\MaintenanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue as JobQueue;
use Laravel\Horizon\Tags;
use Livewire\Livewire;
use Spatie\Tags\Tag;

uses(RefreshDatabase::class);

beforeEach(function () {
    JobQueue::fake();
    $this->freezeTime();
    makeSite('Example', ['example.com'], ['simultaneous_downloads' => 1, 'wait_min' => 0, 'wait_max' => 0]);
});

function pasted(string ...$lines): string
{
    return implode("\n", $lines);
}

/** yt-dlp saves each URL as a video, unless $results has an exception for it. */
function ytDlpResults(array $results = []): void
{
    app()->instance(GalleryPlanner::class, new class extends GalleryPlanner
    {
        public function __construct() {}

        public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
        {
            return new GalleryPlan(GalleryPlanKind::YtDlp);
        }
    });
    app()->bind(YtDlpDownloadHandler::class, fn () => new class($results) extends YtDlpDownloadHandler
    {
        public function __construct(private array $results)
        {
            parent::__construct();
        }

        public function download(string $url, string $downloadId, ?callable $progressCallback = null): Media
        {
            if (isset($this->results[$url])) {
                throw $this->results[$url];
            }

            return Media::factory()->create(['source' => $url]);
        }
    });
}

/** Run every job handed to a worker, and those that follow. Returns the URLs in order. */
function runDownloads(): array
{
    $urls = [];
    while (($job = JobQueue::pushed(ProcessDownloadJob::class)->get(count($urls))) !== null) {
        $urls[] = $job->url;
        $job->handle();
    }

    return $urls;
}

function titlesSent(): array
{
    return array_column(session('filament.notifications', []), 'title');
}

describe('The URL field', function () {
    it('counts the links of a list and names what it leaves out', function () {
        Media::factory()->create(['source' => 'https://youtu.be/dQw4w9WgXcQ']);
        app(DownloadLine::class)->add('waiting', 'https://example.com/waiting', DownloadOptions::none());

        Livewire::test(Home::class)
            ->set('data.url', pasted(
                'https://example.com/1',
                'A title <b>only</b>',
                '',
                '  https://example.com/2  ',
                'https://example.com/1#again',
                'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10',
                'https://example.com/waiting',
                'https://other.test/3',
            ))
            ->call('checkLinks')
            ->assertSee('3 links')
            ->assertSee('2 from Example, 1 from other.test')
            ->assertSee('Skipping 1 already in your library, 1 already in the queue and 1 repeated link')
            ->assertSee('Left out, not a link')
            ->assertSee('A title <b>only</b>')
            ->assertSee('Download 3 links');
    });

    it('queues a list as one group, with the one-off arguments, behind single links', function () {
        fakeYtDlpArgumentHelper(['changed' => ['impersonate']]);

        Livewire::test(Home::class)
            ->set('data.extra_args', '--impersonate firefox')
            ->set('data.url', pasted('https://example.com/1', 'https://example.com/2', 'https://example.com/3'))
            ->call('startDownload')
            ->assertSet('data.url', null)
            ->assertNotified('Added to download queue');
        app(DownloadService::class)->downloadFromUrl('https://example.com/single', 'single');
        ytDlpResults();

        expect(DownloadGroup::sole()->name)->toBe('List of 3 links')
            ->and(QueueItem::whereNotNull('download_group_id')->get()->pluck('meta.extra_args')->unique()->all())->toBe(['--impersonate firefox'])
            ->and(runDownloads())->toBe(['https://example.com/1', 'https://example.com/single', 'https://example.com/2', 'https://example.com/3']);
    });

    it('asks before it downloads a link again', function () {
        Media::factory()->create(['source' => 'https://example.com/1']);

        $page = Livewire::test(Home::class)
            ->set('data.url', 'https://example.com/1')
            ->call('checkLinks')
            ->assertSee('already in your library')
            ->assertSee('Download again')
            ->call('startDownload')
            ->assertSet('data.url', null);

        expect(QueueItem::sole()->url)->toBe('https://example.com/1');

        // A press before the answer came starts nothing yet.
        QueueItem::query()->delete();
        $page->set('data', ['url' => 'https://example.com/1', 'extra_args' => '', 'combine_args' => true])
            ->call('startDownload')
            ->assertNotified('Already in your library')
            ->assertSee('Download again');
        expect(QueueItem::count())->toBe(0);
    });

    it('does not queue a link that is in the queue', function () {
        app(DownloadLine::class)->add('waiting', 'https://example.com/1', DownloadOptions::none());

        Livewire::test(Home::class)
            ->set('data.url', 'https://www.example.com/1/')
            ->call('startDownload')
            ->assertNotified('Already in the queue');

        expect(QueueItem::count())->toBe(1);
    });

    it('downloads an album again that lacks items', function () {
        $album = Album::factory()->create(['source' => 'https://example.com/post', 'expected_count' => 2]);
        Media::factory()->create(['album_id' => $album->id, 'source' => 'https://img.test/1.jpg']);

        Livewire::test(Home::class)->set('data.url', 'https://example.com/post')->call('startDownload');

        expect(QueueItem::count())->toBe(1);
    });

    it('checks a list with as many queries as a single link', function () {
        $sources = array_map(fn (int $n): string => "https://example.com/{$n}", range(1, 40));
        foreach ($sources as $source) {
            Media::factory()->create(['source' => $source]);
        }
        $queries = function (string $text): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            PastedLinks::check($text)->summary();

            return count(DB::getQueryLog());
        };

        expect($queries(pasted(...$sources)))->toBe($queries($sources[0]))->toBeLessThan(10)
            ->and($queries("only text\nand more"))->toBe(0);
    });

    it('refuses text without a link', function () {
        Livewire::test(Home::class)
            ->set('data.url', pasted('one title', 'javascript:alert(1)'))
            ->call('startDownload')
            ->assertNotified('Error');

        expect(QueueItem::count())->toBe(0);
    });
});

describe('A group', function () {
    it('keeps what failed, with a retry, and reports once when it ends', function () {
        app(DownloadService::class)->downloadList('List of 3 links', ['https://example.com/1', 'https://example.com/2', 'https://example.com/3']);
        ytDlpResults(['https://example.com/2' => new Exception('Gone "for" good')]);

        Livewire::test(QueueNavIcon::class);
        expect(titlesSent())->toBe([]);

        // The direct download it falls back to fails, too.
        Http::fake(['*' => Http::response('', 404)]);
        runDownloads();

        Livewire::test(QueueNavIcon::class);
        Livewire::test(QueueNavIcon::class);
        expect(titlesSent())->toBe(['List of 3 links finished']);

        $page = Livewire::test(Queue::class)->assertSee('2 of 3 done')->assertSee('1 failed')->assertSee('Gone "for" good')->assertSee('Retry');

        ytDlpResults();
        $page->call('retryDownload', 'https://example.com/2')->assertNotified('Back in the queue');
        expect(FailedDownload::sole()->status)->toBe('retrying');
        runDownloads();

        expect(FailedDownload::sole()->status)->toBe('resolved')
            ->and(Media::count())->toBe(3);
        Livewire::test(QueueNavIcon::class);
        expect(DownloadGroup::count())->toBe(0)->and(QueueItem::count())->toBe(0);
    });

    it('retries a failed download in its group when the retry comes by itself', function () {
        app(DownloadLine::class)->addGroup('List', ['https://example.com/1', 'https://example.com/2'], DownloadOptions::none(), ['Tag']);
        app(DownloadLine::class)->start();
        app(DownloadLine::class)->finish(QueueItem::first()->queue_id, QueueItem::first()->run_token, Outcome::Failed, 'No');
        FailedDownload::record('https://example.com/1', 'yt-dlp', 'No', DownloadOptions::none(), tags: ['Tag']);
        $this->travel(11)->minutes();

        app(MaintenanceService::class)->retryFailedDownloads();

        expect(QueueItem::where('url', 'https://example.com/1')->sole())
            ->status->toBe('queued')
            ->download_group_id->toBe(DownloadGroup::sole()->id)
            ->meta->toMatchArray(['tags' => ['Tag']]);
    });

    it('lets go of a failure once the link was downloaded elsewhere', function () {
        $line = app(DownloadLine::class);
        $line->addGroup('List', ['https://example.com/1'], DownloadOptions::none());
        QueueItem::query()->update(['status' => 'failed']);
        app(DownloadService::class)->downloadFromUrl('https://example.com/1', 'again');

        // While it runs, a retry adds nothing.
        expect($line->retryInGroup('https://example.com/1'))->toBeTrue()
            ->and(QueueItem::count())->toBe(1);

        $line->addGroup('Other', ['https://example.com/2'], DownloadOptions::none());
        QueueItem::where('url', 'https://example.com/2')->update(['url' => 'https://example.com/1', 'status' => 'failed']);
        ytDlpResults();
        runDownloads();

        expect(QueueItem::count())->toBe(0)
            ->and(Media::count())->toBe(1)
            ->and(DownloadGroup::where('name', 'Other')->sole()->skipped)->toBe(1);
    });

    it('is not tried again by itself after it was cancelled', function () {
        app(DownloadLine::class)->addGroup('List', ['https://example.com/1'], DownloadOptions::none());
        QueueItem::query()->update(['status' => 'failed']);
        FailedDownload::record('https://example.com/1', 'yt-dlp', 'No', DownloadOptions::none());

        app(DownloadLine::class)->cancelGroup(DownloadGroup::sole()->id);

        expect(FailedDownload::sole())->status->toBe('failed')->next_retry_at->toBeNull();
    });

    it('sends its name and messages as text in notifications', function () {
        app(DownloadLine::class)->addGroup('<a href="https://evil.test">Sign in</a>', ['https://example.com/1'], DownloadOptions::none());
        app(DownloadLine::class)->add('one', 'https://example.com/2', DownloadOptions::none());
        QueueItem::query()->update(['status' => 'failed', 'meta' => ['error' => '<img src="https://evil.test">']]);

        Livewire::test(QueueNavIcon::class);

        expect(json_encode(session('filament.notifications'), JSON_UNESCAPED_SLASHES))
            ->toContain('Sign in')
            ->not->toContain('<a href')
            ->not->toContain('<img');
    });

    it('is cancelled by itself, without a summary', function () {
        app(DownloadService::class)->downloadList('First', ['https://example.com/1', 'https://example.com/2']);
        app(DownloadService::class)->downloadList('Second', ['https://example.com/3', 'https://example.com/4']);
        $job = JobQueue::pushed(ProcessDownloadJob::class)->first();
        app(DownloadLine::class)->claim($job->downloadId, $job->runToken);

        Livewire::test(Queue::class)->call('cancelGroup', DownloadGroup::first()->id)->assertNotified('Cancelling the downloads');

        expect(QueueItem::orderBy('id')->pluck('status', 'url')->all())->toBe([
            'https://example.com/1' => 'cancelling',
            'https://example.com/3' => 'queued',
            'https://example.com/4' => 'queued',
        ]);

        app(DownloadLine::class)->finish($job->downloadId, $job->runToken, Outcome::Cancelled);
        session()->forget('filament.notifications');
        Livewire::test(QueueNavIcon::class);
        expect(titlesSent())->toBe([])->and(DownloadGroup::pluck('name')->all())->toBe(['Second']);
    });

    it('shows names and messages as text', function () {
        app(DownloadLine::class)->addGroup('Playlist "<script>alert(1)</script>"', ["https://example.com/');alert(1)//", 'https://example.com/2'], DownloadOptions::none());
        QueueItem::query()->update(['status' => 'failed', 'meta' => ['error' => '<img src=x>']]);

        expect(Livewire::test(Queue::class)->html())
            ->not->toContain('<script>alert(1)')
            ->not->toContain('<img src=x>')
            ->not->toContain("example.com/');alert");
    });
});

describe('A playlist', function () {
    it('becomes a group of videos tagged with its name', function () {
        $owned = Media::factory()->create(['source' => 'https://youtu.be/ooooooooooo']);
        app(DownloadService::class)->downloadFromUrl('https://www.youtube.com/watch?v=wwwwwwwwwww', 'elsewhere', tags: ['Mine']);
        app(DownloadLine::class)->finish('none', 'none', Outcome::Done);
        app(DownloadService::class)->downloadFromUrl('https://www.youtube.com/playlist?list=PL1', 'list');
        ytDlpResults(['https://www.youtube.com/playlist?list=PL1' => new PlaylistFoundException('Songs', [
            'https://www.youtube.com/watch?v=aaaaaaaaaaa',
            'https://www.youtube.com/watch?v=ooooooooooo',
            'https://www.youtube.com/watch?v=bbbbbbbbbbb',
        ])]);
        makeSite('YouTube', ['youtube.com'], ['simultaneous_downloads' => 1, 'wait_min' => 0, 'wait_max' => 0]);

        runDownloads();

        expect(Media::where('source', 'like', '%aaaaaaaaaaa')->sole()->tags->pluck('name')->all())->toBe(['Songs'])
            ->and(Media::where('source', 'like', '%bbbbbbbbbbb')->sole()->tags->pluck('name')->all())->toBe(['Songs'])
            ->and(Media::where('source', 'like', '%wwwwwwwwwww')->sole()->tags->pluck('name')->all())->toBe(['Mine'])
            ->and($owned->refresh()->tags->pluck('name')->all())->toBe(['Songs'])
            ->and(Media::count())->toBe(4)
            ->and(DownloadGroup::sole())->name->toBe('Playlist "Songs"')->done->toBe(2);
    });

    it('tags a video that waits already, and adds nothing twice', function () {
        $line = app(DownloadLine::class);
        $line->add('waiting', 'https://youtu.be/aaaaaaaaaaa', DownloadOptions::none(), tags: ['Mine']);

        expect($line->addGroup('Playlist', ['https://www.youtube.com/watch?v=aaaaaaaaaaa'], DownloadOptions::none(), ['Songs']))->toBe(0)
            ->and(QueueItem::sole()->meta['tags'])->toBe(['Mine', 'Songs'])
            ->and(DownloadGroup::count())->toBe(0);
    });

    it('hands Horizon a job it can read', function () {
        // Horizon calls some methods by name, such as tags(); the fake queue doesn't.
        $job = new ProcessDownloadJob('https://example.com/1', 'one');

        expect(Tags::for($job))->toBeArray()
            ->and(method_exists($job, 'tags'))->toBeFalse();
    });

    it('adds nothing when it is cancelled at the last moment', function () {
        app(DownloadService::class)->downloadFromUrl('https://www.youtube.com/playlist?list=PL1', 'list');
        ytDlpResults(['https://www.youtube.com/playlist?list=PL1' => new PlaylistFoundException('Songs', ['https://www.youtube.com/watch?v=ooooooooooo', 'https://www.youtube.com/watch?v=aaaaaaaaaaa'])]);
        $owned = Media::factory()->create(['source' => 'https://youtu.be/ooooooooooo']);
        // While the owned videos get their tag, after the last look.
        Tag::created(fn () => app(DownloadLine::class)->cancel('list'));

        runDownloads();

        expect(QueueItem::count())->toBe(0)->and(DownloadGroup::count())->toBe(0);
    });

    it('says so when the library holds all of it', function () {
        Media::factory()->create(['source' => 'https://youtu.be/ooooooooooo']);
        app(DownloadService::class)->downloadFromUrl('https://www.youtube.com/playlist?list=PL1', 'list');
        ytDlpResults(['https://www.youtube.com/playlist?list=PL1' => new PlaylistFoundException('Songs', ['https://www.youtube.com/watch?v=ooooooooooo'])]);

        runDownloads();

        expect(QueueItem::sole())->status->toBe('skipped')->and(DownloadGroup::count())->toBe(0);
    });

    it('keeps the tag when a video fails and is retried from the Logs page', function () {
        app(DownloadLine::class)->addGroup('Playlist "Songs"', ['https://www.youtube.com/watch?v=aaaaaaaaaaa'], DownloadOptions::none(), ['Songs']);
        app(DownloadLine::class)->start();
        ytDlpResults(['https://www.youtube.com/watch?v=aaaaaaaaaaa' => new Exception('No')]);
        runDownloads();
        app(DownloadLine::class)->dismissGroup(DownloadGroup::sole()->id);

        ytDlpResults();
        $this->travel(1)->hours();
        app(DownloadService::class)->retryFailed(FailedDownload::sole());
        JobQueue::pushed(ProcessDownloadJob::class)->last()->handle();

        expect(Media::sole()->tags->pluck('name')->all())->toBe(['Songs']);
    });

    it('refuses a channel once, without a retry', function () {
        app(DownloadService::class)->downloadFromUrl('https://www.youtube.com/@someone', 'channel');
        ytDlpResults();

        runDownloads();

        expect(QueueItem::sole()->meta['error'])->toContain('YouTube channel')
            ->and(FailedDownload::sole()->status)->toBe('failed');
    });
});
