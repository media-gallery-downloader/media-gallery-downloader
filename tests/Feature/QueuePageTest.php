<?php

use App\Filament\Pages\Queue;
use App\Livewire\QueueNavIcon;
use App\Models\FailedDownload;
use App\Models\LaneState;
use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\Line\DownloadLine;
use App\Services\MaintenanceService;
use App\Services\UploadService;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue as JobQueue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @return array<string, string> each download's status by its id
 */
function queueStatuses(): array
{
    return QueueItem::query()->where('type', 'download')->orderBy('id')->pluck('status', 'queue_id')->all();
}

/** Have $method of the download line throw $error. */
function breakLine(string $method, Throwable $error): void
{
    test()->partialMock(DownloadLine::class, fn ($line) => $line->shouldReceive($method)->once()->andThrow($error));
}

/** What the open page asks the server for every 2 seconds. */
function poll(Testable $page): Testable
{
    expect(preg_match('/ wire:poll\.2s(?:="(\w+)")?/', $page->html(), $matches))->toBe(1);

    return $page->call($matches[1] ?? '$refresh');
}

/**
 * @return list<string> the titles of the notifications sent
 */
function notificationTitles(): array
{
    return array_column(session('filament.notifications', []), 'title');
}

function queryError(string $message): QueryException
{
    return new QueryException('sqlite', 'update "queue_items"', [], new PDOException($message));
}

describe('Queue Page', function () {
    it('says so when the maximum for all sites holds a download back', function () {
        JobQueue::fake();
        $add = function (string $site): void {
            app(DownloadLine::class)->add($site, "https://{$site}.test/1", DownloadOptions::none());
            app(DownloadLine::class)->start();
        };
        array_map($add, ['a', 'b', 'c', 'd']);
        Livewire::test(Queue::class)->assertDontSee('the most the settings allow');

        $add('e');
        Livewire::test(Queue::class)->assertSee('4 downloads at once is the most the settings allow');
    });

    beforeEach(function () {
        // Cancelling and resuming start what is due.
        JobQueue::fake();
        $this->freezeSecond();
    });

    it('can render the queue page', function () {
        $this->get(Queue::getUrl())
            ->assertSuccessful();
    });

    it('shows empty queue message when no downloads', function () {
        $this->get(Queue::getUrl())
            ->assertSuccessful()
            ->assertSee('Download queue is empty');
    });

    it('shows each busy site with what is running and waiting', function () {
        makeSite('Clips', ['clips.example'], ['simultaneous_downloads' => 2]);
        queueRow('downloading', 'https://clips.example/1');
        queueRow('cancelling', 'https://clips.example/2');
        queueRow('queued', 'https://clips.example/3');
        queueRow('queued', 'https://other.example/1');
        LaneState::create(['key' => 'host:other.example', 'cooldowns' => [now()->timestamp + 30]]);

        Livewire::test(Queue::class)
            ->assertSeeInOrder(['Clips', '2 running, 1 waiting', 'other.example', '0 running, 1 waiting', 'next in 30 s'])
            ->assertDontSee('Download queue is empty');
    });

    it('says when the next link starts only while there is a wait', function (array $cooldowns, bool $shown) {
        queueRow('queued');
        LaneState::create(['key' => 'host:example.com', 'cooldowns' => array_map(fn (int $seconds): int => now()->timestamp + $seconds, $cooldowns)]);

        $page = Livewire::test(Queue::class)->assertSee('0 running, 1 waiting');

        $shown ? $page->assertSee('next in 1 s') : $page->assertDontSee('next in');
    })->with([
        'a wait' => [[1], true],
        'a wait that is over' => [[0], false],
        'none' => [[], false],
    ]);

    it('shows when a site is paused and resumes it', function () {
        queueRow('queued', 'https://clips.example/1', 'waiting');
        $until = now()->addMinutes(40);
        LaneState::create(['key' => 'host:clips.example', 'cooldowns' => [now()->timestamp + 30], 'paused_until' => $until]);

        Livewire::test(Queue::class)
            // The browser writes the time, in its own time zone.
            ->assertSeeHtmlInOrder(['Paused until <time', $until->toISOString(), '</time>, too many requests', 'Resume'])
            ->assertDontSee('next in')
            ->call('resume', 'host:clips.example')
            ->assertDontSee('too many requests')
            ->assertDontSee('Resume')
            ->assertSee('1 running, 0 waiting');

        expect(queueStatuses())->toBe(['waiting' => 'starting']);
    });

    it('leaves a site alone that is no longer paused when Resume is pressed', function (?int $pauseEnded) {
        queueRow('queued', 'https://clips.example/1', 'waiting');
        LaneState::create([
            'key' => 'host:clips.example',
            'cooldowns' => [now()->timestamp + 30],
            'paused_until' => $pauseEnded === null ? null : now()->subSeconds($pauseEnded),
        ]);

        Livewire::test(Queue::class)
            ->call('resume', 'host:clips.example')
            ->assertSuccessful()
            ->assertSee('next in 30 s');

        // The wait after its last download still counts.
        expect(queueStatuses())->toBe(['waiting' => 'queued']);
    })->with([
        'resumed in another tab' => [null],
        'its pause just ended' => [1],
    ]);

    it('takes Resume for a site that has no state any more', function () {
        Livewire::test(Queue::class)
            ->call('resume', 'host:gone.example')
            ->assertSuccessful();

        expect(LaneState::count())->toBe(0);
    });

    it('shows every running download, not only the first', function () {
        queueRow('downloading', 'https://a.example/1', attributes: ['meta' => ['progress' => 40.4]]);
        queueRow('downloading', 'https://b.example/1', attributes: ['meta' => ['progress' => 75]]);
        queueRow('downloading', 'https://c.example/1');

        Livewire::test(Queue::class)
            ->assertSeeHtmlInOrder([
                'https://a.example/1', 'Downloading', '40%', 'width: 40%',
                'https://b.example/1', 'Downloading', '75%', 'width: 75%',
                'https://c.example/1', 'Downloading',
            ])
            ->assertSeeHtml(['aria-valuenow="40"', 'aria-valuenow="75"']);
    });

    it('shows no bar for a download without a percentage', function () {
        queueRow('downloading');

        Livewire::test(Queue::class)
            ->assertSee('Downloading')
            ->assertDontSeeHtml('role="progressbar"');
    });

    it('labels each status, and offers a button for what it can do', function (string $status, string $label, ?string $button) {
        queueRow($status, 'https://clips.example/1', attributes: ['meta' => ['error' => 'The reason']]);

        $page = Livewire::test(Queue::class)->assertSee($label);

        foreach (['Cancel' => 'cancelDownload', 'Dismiss' => 'dismissDownload'] as $name => $method) {
            $name === $button
                ? $page->assertSee("{$name} https://clips.example/1")->assertSeeHtml("wire:click=\"{$method}(")
                : $page->assertDontSee("{$name} https://clips.example/1")->assertDontSeeHtml("wire:click=\"{$method}(");
        }
        in_array($status, ['failed', 'skipped'], true) ? $page->assertSee('The reason') : $page->assertDontSee('The reason');
    })->with([
        ['queued', 'Waiting', 'Cancel'],
        ['starting', 'Starting', 'Cancel'],
        ['downloading', 'Downloading', 'Cancel'],
        ['cancelling', 'Cancelling…', null],
        ['failed', 'Failed', 'Dismiss'],
        ['skipped', 'Skipped', 'Dismiss'],
    ]);

    it('lists running downloads, then ended ones, then the waiting ones in the order they start', function () {
        queueRow('queued', 'https://clips.example/background', attributes: ['priority' => DownloadLine::PRIORITY_BACKGROUND]);
        queueRow('queued', 'https://clips.example/first');
        queueRow('skipped', 'https://clips.example/skipped');
        queueRow('queued', 'https://clips.example/second');
        queueRow('failed', 'https://clips.example/failed');
        queueRow('cancelling', 'https://clips.example/cancelling');
        queueRow('downloading', 'https://clips.example/downloading');
        queueRow('starting', 'https://clips.example/starting');

        Livewire::test(Queue::class)->assertSeeInOrder(array_map(
            fn (string $name): string => "https://clips.example/{$name}",
            ['cancelling', 'downloading', 'starting', 'skipped', 'failed', 'first', 'second', 'background'],
        ));
    });

    it('lists 50 waiting downloads and counts the rest', function (int $waiting, ?string $rest) {
        queueRow('downloading', 'https://clips.example/running');
        foreach (range(1, $waiting) as $i) {
            queueRow('queued', "https://clips.example/waiting-{$i}.");
        }

        $page = Livewire::test(Queue::class)
            ->assertSee(['https://clips.example/running', 'https://clips.example/waiting-50.'])
            ->assertDontSee('https://clips.example/waiting-51.');

        $rest === null ? $page->assertDontSee('more waiting') : $page->assertSee($rest);
    })->with([
        [50, null],
        [53, 'and 3 more waiting'],
    ]);

    it('lists the 50 that start first, not the 50 oldest', function () {
        queueRow('queued', 'https://clips.example/background', attributes: ['priority' => DownloadLine::PRIORITY_BACKGROUND]);
        foreach (range(1, 50) as $i) {
            queueRow('queued', "https://clips.example/waiting-{$i}.");
        }

        Livewire::test(Queue::class)
            ->assertSee(['https://clips.example/waiting-50.', 'and 1 more waiting'])
            ->assertDontSee('https://clips.example/background');
    });

    it('shows album progress beside the method', function () {
        queueRow('downloading', 'https://imgur.com/a/abc123', attributes: ['meta' => ['method' => 'gallery-dl', 'album_progress' => '3 of 12']]);

        Livewire::test(Queue::class)
            ->assertSeeInOrder(['Method: gallery-dl', '3 of 12']);
    });

    it('shows an address without its scheme and www., and the whole of it as a title', function (string $url, string $shown) {
        queueRow('queued', $url);

        Livewire::test(Queue::class)->assertSeeHtml('title="'.e($url).'">'.e($shown).'</div>');
    })->with([
        ['https://www.youtube.com/watch?v=abcdefghijk&t=5', 'youtube.com/watch?v=abcdefghijk&t=5'],
        ['http://clips.example/1', 'clips.example/1'],
        ['HTTPS://WWW.clips.example/1', 'clips.example/1'],
        ['https://wwwhatever.example/?u=https://www.other.example/', 'wwwhatever.example/?u=https://www.other.example/'],
    ]);

    it('escapes an address with HTML in it', function () {
        $url = 'https://clips.example/"><script>alert(1)</script>';
        queueRow('failed', $url, attributes: ['meta' => ['error' => '<script>alert(2)</script>']]);

        Livewire::test(Queue::class)
            ->assertSee($url)
            ->assertSee('<script>alert(2)</script>')
            ->assertDontSeeHtml(['<script>alert(1)', '<script>alert(2)']);
    });

    it('escapes a host that would end the Resume button\'s argument', function () {
        $url = "https://x'),alert(1),('.example/1";
        queueRow('queued', $url);
        LaneState::create(['key' => 'host:'.parse_url($url, PHP_URL_HOST), 'paused_until' => now()->addHour()]);

        Livewire::test(Queue::class)
            ->assertSeeHtml('wire:click="resume(\'host:x\u0027),alert(1),(\u0027.example\')"');
    });

    it('tells Cancel which download it is for, and its address', function () {
        queueRow('downloading', "https://clips.example/?a=1&b='),alert(1),('", 'the-id');

        Livewire::test(Queue::class)
            ->assertSeeHtml('wire:click="'.e('cancelDownload(\'the-id\', \'https:\/\/clips.example\/?a=1\u0026b=\u0027),alert(1),(\u0027\')').'"');
    });

    it('follows the line at each poll', function () {
        $running = queueRow('downloading', 'https://clips.example/1', attributes: ['meta' => ['progress' => 40]]);

        $page = Livewire::test(Queue::class)->assertSee('40%');

        $running->update(['meta' => ['progress' => 85]]);
        queueRow('queued', 'https://clips.example/2');

        poll($page)
            ->assertSee(['85%', 'https://clips.example/2', '1 running, 1 waiting'])
            ->assertDontSee('40%');
    });

    it('asks for nothing twice at a poll', function (bool $dialog) {
        queueRow('downloading');
        queueRow('queued');
        $page = Livewire::test(Queue::class);
        if ($dialog) {
            $page->mountAction('cancelAll');
        }

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (str_contains($query->sql, 'queue_items')) {
                $queries[] = $query->toRawSql();
            }
        });
        poll($page);

        // The sites with their numbers, the listed downloads, the uploads and the imports.
        expect($queries)->toHaveCount(4)
            ->and($queries)->toBe(array_unique($queries));
    })->with(['the page' => false, 'with the Cancel all dialog open' => true]);

    it('builds only the rows it lists at a poll', function () {
        queueRow('downloading');
        queueRow('failed');
        foreach (range(1, 60) as $i) {
            queueRow('queued', "https://clips.example/{$i}");
        }
        $page = Livewire::test(Queue::class);

        $built = 0;
        QueueItem::retrieved(function () use (&$built) {
            $built++;
        });
        poll($page)->assertSee('0 running, 60 waiting');

        expect($built)->toBe(52);
    });

    it('can cancel a specific download', function (string $status, ?string $left, string $notification) {
        queueRow($status, 'https://clips.example/1', 'cancelled');
        queueRow('downloading', 'https://other.example/1', 'other');

        Livewire::test(Queue::class)
            ->call('cancelDownload', 'cancelled', 'https://clips.example/1')
            ->assertDontSee('Cancel https://clips.example/1');

        Notification::assertNotified($notification);
        expect(queueStatuses())->toBe(array_filter(['cancelled' => $left, 'other' => 'downloading']));
    })->with([
        'waiting' => ['queued', null, 'Download cancelled'],
        'no worker has begun it' => ['starting', null, 'Download cancelled'],
        'running' => ['downloading', 'cancelling', 'Cancelling the download'],
    ]);

    it('only dismisses the message of a download that ended', function (string $status) {
        queueRow($status, 'https://clips.example/1', 'ended');
        queueRow('downloading', 'https://other.example/1', 'other');
        $failure = FailedDownload::factory()->create(['url' => 'https://clips.example/1', 'status' => 'pending']);

        Livewire::test(Queue::class)
            ->call('dismissDownload', 'ended')
            ->assertDontSee('https://clips.example/1');

        expect(notificationTitles())->toBe([])
            ->and(queueStatuses())->toBe(['other' => 'downloading'])
            // Its retry goes on.
            ->and($failure->fresh()->status)->toBe('pending');
    })->with(['failed', 'skipped']);

    it('cancels a download that failed after the page was drawn, and its retry', function (Closure $fails) {
        $item = queueRow('downloading', 'https://clips.example/1', 'running');
        $page = Livewire::test(Queue::class)->assertSee('Cancel https://clips.example/1');

        $fails(function () use ($item) {
            $item->update(['status' => 'failed', 'meta' => ['error' => 'Video unavailable']]);
            FailedDownload::factory()->create(['url' => 'https://clips.example/1', 'status' => 'pending', 'next_retry_at' => null]);
        });
        $page->call('cancelDownload', 'running', 'https://clips.example/1')
            ->assertDontSee('https://clips.example/1');

        expect(notificationTitles())->toContain('Download cancelled')
            ->and(queueStatuses())->toBe([])
            ->and(app(MaintenanceService::class)->retryFailedDownloads())->toBe(0);
    })->with([
        'before the click' => [fn (Closure $fail) => $fail()],
        // By the time cancel() has the lock, the job has recorded the retry too.
        'while cancel() waits for the line' => [fn (Closure $fail) => Event::listen(TransactionBeginning::class, function () use ($fail) {
            static $failed = false;
            if (! $failed) {
                $failed = true;
                $fail();
            }
        })],
        'and its message was shown already' => [function (Closure $fail) {
            $fail();
            Livewire::test(QueueNavIcon::class);
            expect(queueStatuses())->toBe([]);
        }],
    ]);

    it('says nothing when the download is gone already', function () {
        Livewire::test(Queue::class)
            ->call('cancelDownload', 'gone', 'https://clips.example/1')
            ->assertSuccessful();

        expect(notificationTitles())->toBe([]);
    });

    it('asks before cancelling everything, with the numbers', function () {
        queueRow('downloading', 'https://clips.example/1', 'running');
        queueRow('queued', 'https://clips.example/2', 'waiting-1');
        queueRow('queued', 'https://clips.example/3', 'waiting-2');
        queueRow('failed', 'https://clips.example/4', 'failed');

        $page = Livewire::test(Queue::class)
            ->mountAction('cancelAll')
            ->assertSee('Cancel 1 running and 2 waiting downloads? Anything already saved stays in your library.');
        expect(queueStatuses())->toHaveCount(4)->not->toContain('cancelling');

        $page->callMountedAction()
            ->assertDontSee('Anything already saved')
            ->assertSee('1 running, 0 waiting');

        Notification::assertNotified('Cancelling the downloads');
        expect(queueStatuses())->toBe(['running' => 'cancelling', 'failed' => 'failed']);
    });

    it('says the downloads are cancelled when none was running', function () {
        queueRow('queued');

        Livewire::test(Queue::class)->callAction('cancelAll');

        Notification::assertNotified('Downloads cancelled');
        expect(queueStatuses())->toBe([]);
    });

    it('keeps the numbers of the moment the dialog opened', function () {
        queueRow('downloading');
        queueRow('queued');
        $page = Livewire::test(Queue::class);

        // Later than the page: the dialog doesn't go by what was drawn.
        queueRow('queued');
        $page->mountAction('cancelAll')
            ->assertSee('Cancel 1 running and 2 waiting downloads?');

        queueRow('queued');
        poll($page)
            ->assertSee('1 running, 3 waiting')
            ->assertSee('Cancel 1 running and 2 waiting downloads?');
    });

    it('offers Cancel all only while something runs or waits', function (string $status, bool $offered) {
        queueRow($status);

        $page = Livewire::test(Queue::class);

        $offered ? $page->assertSee('Cancel all') : $page->assertDontSee('Cancel all');
    })->with([
        ['queued', true],
        ['starting', true],
        ['downloading', true],
        ['cancelling', true],
        ['failed', false],
        ['skipped', false],
    ]);

    it('closes the Cancel all dialog when nothing is left to cancel', function () {
        $item = queueRow('downloading');

        $page = Livewire::test(Queue::class)
            ->mountAction('cancelAll')
            ->assertSee('Anything already saved');
        $item->delete();

        poll($page)
            ->assertDontSee('Anything already saved')
            ->assertSee('Download queue is empty');
    });

    it('warns when the line is busy, and changes nothing', function (Closure $press, string $method, Throwable $error) {
        queueRow('downloading', 'https://clips.example/1', 'running');
        queueRow('queued', 'https://clips.example/2', 'waiting');
        LaneState::create(['key' => 'host:clips.example', 'paused_until' => now()->addHour()]);
        breakLine($method, $error);

        $press(Livewire::test(Queue::class))
            ->assertSuccessful()
            ->assertSee(['https://clips.example/1', 'https://clips.example/2', 'too many requests']);

        Notification::assertNotified(Notification::make()->title('The queue is busy. Try again in a moment.')->warning());
        expect(queueStatuses())->toBe(['running' => 'downloading', 'waiting' => 'queued']);
    })->with([
        'cancel' => [fn ($page) => $page->call('cancelDownload', 'running', 'https://clips.example/1'), 'cancel'],
        'cancel all, whose dialog stays open' => [fn ($page) => $page->mountAction('cancelAll')->callMountedAction()->assertSee('Anything already saved'), 'cancelAll'],
        'dismiss' => [fn ($page) => $page->call('dismissDownload', 'running'), 'dismiss'],
        'resume' => [fn ($page) => $page->call('resume', 'host:clips.example'), 'resume'],
    ])->with([
        'another process holds it' => fn () => new LockTimeoutException,
        'SQLite stays locked' => fn () => queryError('SQLSTATE[HY000]: General error: 5 database is locked'),
    ]);

    it('hides no other error', function (Throwable $error) {
        queueRow('downloading', id: 'running');
        breakLine('cancel', $error);

        expect(fn () => Livewire::test(Queue::class)->call('cancelDownload', 'running', 'https://clips.example/1'))->toThrow($error::class, $error->getMessage());
    })->with([
        'the database' => fn () => queryError('SQLSTATE[HY000]: General error: 13 database or disk is full'),
        'anything else' => fn () => new RuntimeException('Broken'),
    ]);

    it('displays upload queue items', function () {
        $uploadService = app(UploadService::class);
        $uploadService->addToQueue('upload-id', 'video.mp4', 'video/mp4');

        $component = Livewire::test(Queue::class);

        expect($component->get('uploadQueue'))->toHaveCount(1);
        expect($component->get('uploadQueue')[0]['filename'])->toBe('video.mp4');
    });

    it('can clear the upload queue', function () {
        $uploadService = app(UploadService::class);
        $uploadService->addToQueue('upload-id-1', 'video1.mp4', 'video/mp4');
        $uploadService->addToQueue('upload-id-2', 'video2.mp4', 'video/mp4');

        $component = Livewire::test(Queue::class)
            ->call('clearUploadQueue');

        expect($uploadService->getQueue())->toBeEmpty();
        expect($component->get('uploadQueue'))->toBeEmpty();
    });

    it('follows the uploads at each poll', function () {
        $component = Livewire::test(Queue::class);
        expect($component->get('uploadQueue'))->toBeEmpty();

        app(UploadService::class)->addToQueue('upload-id', 'video.mp4', 'video/mp4');

        poll($component);
        expect($component->get('uploadQueue'))->toHaveCount(1);
    });

    it('tracks current uploading item', function () {
        $uploadService = app(UploadService::class);
        $uploadService->addToQueue('upload-id', 'video.mp4', 'video/mp4');
        $uploadService->updateStatus('upload-id', 'processing');

        $component = Livewire::test(Queue::class);

        expect($component->get('currentUploadId'))->toBe('upload-id');
    });

    it('can cancel a specific upload', function () {
        $uploadService = app(UploadService::class);
        $uploadService->addToQueue('upload-id-1', 'video1.mp4', 'video/mp4');
        $uploadService->addToQueue('upload-id-2', 'video2.mp4', 'video/mp4');

        $component = Livewire::test(Queue::class)
            ->call('cancelUpload', 'upload-id-1');

        $queue = $uploadService->getQueue();
        expect($queue)->toHaveCount(1);
        expect($queue[0]['id'])->toBe('upload-id-2');
        expect($component->get('uploadQueue'))->toHaveCount(1);
    });
});
