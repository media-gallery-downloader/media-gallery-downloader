<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Models\QueueItem;
use App\Models\Site;
use App\Services\Download\DownloadOptions;
use App\Services\Download\YtDlpArguments;
use App\Services\Download\YtDlpDownloadHandler;
use App\Services\GalleryDl\GalleryDl;
use App\Services\Sites\SiteCookieCopy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

uses(TestCase::class)->in('Feature');
uses(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

function something()
{
    // ..
}

/**
 * Bind a YtDlpArguments whose yt-dlp option helper is faked: instead of
 * running python3 + yt-dlp, each check runs a PHP one-liner that prints the
 * given report (an array, merged over an "everything is fine" report) or raw
 * stdout (a string), writes $stderr and exits with $exitCode.
 *
 * Returns the list of commands the real helper would have been run with.
 *
 * @param  array<string, mixed>|string  $report
 * @return ArrayObject<int, list<string>>
 */
function fakeYtDlpArgumentHelper(array|string $report = [], int $exitCode = 0, string $stderr = ''): ArrayObject
{
    $stdout = is_array($report)
        ? (string) json_encode(array_merge([
            'ok' => true,
            'version' => 'test',
            'changed' => [],
            'positional' => [],
            'aliases' => [],
            'used' => [],
        ], $report))
        : $report;

    $commands = new ArrayObject;

    app()->instance(YtDlpArguments::class, new YtDlpArguments(
        function (array $command) use ($commands, $stdout, $stderr, $exitCode): Process {
            $commands[] = $command;

            return new Process(
                [PHP_BINARY, '-r', 'fwrite(STDOUT, (string) getenv("FAKE_STDOUT")); fwrite(STDERR, (string) getenv("FAKE_STDERR")); exit((int) getenv("FAKE_EXIT"));'],
                null,
                ['FAKE_STDOUT' => $stdout, 'FAKE_STDERR' => $stderr, 'FAKE_EXIT' => (string) $exitCode],
            );
        }
    ));

    return $commands;
}

/**
 * Point per-site cookie files at a throwaway directory for this test, so
 * tests never touch the app's real storage/app/cookies (in the dev container
 * that is the live, bind-mounted storage). Returns the directory; remove it
 * with File::deleteDirectory() in afterEach.
 */
function useTemporaryCookiesDirectory(): string
{
    $dir = storage_path('framework/testing/cookies_'.str_replace('.', '', uniqid('', true)));
    config(['mgd.cookies_path' => $dir]);

    return $dir;
}

/**
 * Point database backups at a throwaway directory for this test, so tests
 * never create, list or prune backups in the app's real
 * storage/app/data/backups (in the dev container that is the live,
 * bind-mounted storage). Returns the directory, which is not created yet;
 * remove it with File::deleteDirectory() in afterEach.
 */
function useTemporaryBackupsDirectory(): string
{
    $dir = storage_path('framework/testing/backups_'.str_replace('.', '', uniqid('', true)));
    config(['mgd.backups_path' => $dir]);

    return $dir;
}

/**
 * @param  list<string>  $domains
 * @param  array<string, mixed>  $attributes
 */
function makeSite(string $name, array $domains, array $attributes = []): Site
{
    return Site::create(['name' => $name, 'domains' => $domains, ...$attributes]);
}

/**
 * A download's row in the line, with a run token when it runs.
 *
 * @param  array<string, mixed>  $attributes  of the row
 */
function queueRow(string $status, string $url = 'https://example.com/video.mp4', ?string $id = null, array $attributes = []): QueueItem
{
    return QueueItem::create([
        'queue_id' => $id ?? (string) Str::uuid(),
        'type' => 'download',
        'url' => $url,
        'method' => 'auto',
        'status' => $status,
        'run_token' => in_array($status, ['starting', 'downloading', 'cancelling'], true) ? Str::random(32) : null,
        ...$attributes,
    ]);
}

/**
 * A download the line has handed to a worker: its queue row, and the job.
 *
 * @param  array<string, mixed>  $attributes  of the row
 */
function startedDownload(string $url, string $id = 'dl-1', array $attributes = []): ProcessDownloadJob
{
    $item = queueRow('starting', $url, $id, $attributes);
    $options = DownloadOptions::fromArray($item->meta);

    return new ProcessDownloadJob($url, $id, $options->extraArgs, $options->combineArgs, $item->run_token);
}

/** Whether the program still runs. One that ended can stay listed as a zombie. */
function programRuns(int $pid): bool
{
    $status = @file_get_contents("/proc/{$pid}/status");

    return $status !== false && ! preg_match('/^State:\s+[ZX]/m', $status);
}

/**
 * The restores in line: those waiting, and those handed to a worker (with
 * the queue faked, so none has run).
 */
function restoresInLine(): int
{
    return QueueItem::where('status', 'queued')->count() + Queue::pushed(ProcessRestoreDownloadJob::class)->count();
}

/**
 * A handler whose yt-dlp runs are the PHP code $code, run in the run's temp
 * directory. With $title the metadata run is skipped and reports that title.
 */
function ytDlpHandlerRunning(string $code, ?string $title = null): YtDlpDownloadHandler
{
    return new class($code, $title) extends YtDlpDownloadHandler
    {
        public function __construct(private string $code, private ?string $title)
        {
            parent::__construct();
        }

        protected function fetchMetadata(string $url, ?string $workingDirectory = null, ?SiteCookieCopy $cookies = null): array
        {
            return $this->title === null
                ? parent::fetchMetadata($url, $workingDirectory, $cookies)
                : ['title' => $this->title];
        }

        protected function process(array $command, ?string $workingDirectory): Process
        {
            return new Process([PHP_BINARY, '-r', $this->code], $workingDirectory);
        }
    };
}

/**
 * yt-dlp's warning, word for word, when a site no longer accepts the login
 * cookies it was given (yt_dlp/extractor/youtube/_base.py and
 * yt_dlp/extractor/instagram.py).
 */
function ytDlpExpiredCookiesWarning(string $platform = 'YouTube'): string
{
    return $platform === 'YouTube'
        ? 'WARNING: [youtube] The provided YouTube account cookies are no longer valid. They have likely been rotated in the browser as a security measure. For tips on how to effectively export YouTube cookies, refer to  https://github.com/yt-dlp/yt-dlp/wiki/Extractors#exporting-youtube-cookies .'
        : 'WARNING: [instagram] The provided Instagram account cookies are no longer valid';
}

/**
 * PHP code for a faked yt-dlp run (see ytDlpHandlerRunning() and
 * restoreJobRunning()): yt-dlp saved Clip.mp4 with the uploader's English
 * captions, and printed what it knew about them (see YtDlpCaptions).
 */
function ytDlpRunWritingCaptions(): string
{
    $metadata = json_encode([
        'subtitles' => ['en' => [['ext' => 'json3', 'name' => 'English']]],
        'requested_subtitles' => ['en' => ['ext' => 'vtt']],
    ])."\n";

    return 'file_put_contents("Clip.mp4", "video"); file_put_contents("Clip.en.vtt", "WEBVTT\n"); file_put_contents("mgd-captions.json", '.var_export($metadata, true).');';
}

/**
 * PHP code for a faked yt-dlp run (see ytDlpHandlerRunning() and
 * restoreJobRunning()): yt-dlp warned the cookies have expired, then failed.
 */
function ytDlpRunFailingAfterExpiredCookies(): string
{
    $stderr = ytDlpExpiredCookiesWarning()."\nERROR: [youtube] abc: Sign in to confirm you're not a bot\n";

    return 'fwrite(STDERR, '.var_export($stderr, true).'); exit(1);';
}

/**
 * A text SQL dump from tests/Fixtures/backups: real mysqldump and sqlite3
 * .dump output of the same rows (see SqlDumpTest).
 */
function backupFixture(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/backups/{$name}"));
}

/**
 * A gallery-dl JSON dump from tests/Fixtures/gallery-dl.
 */
function galleryDlFixture(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/gallery-dl/{$name}.json"));
}

/**
 * Bind a GalleryDl whose processes are faked: each run prints the next entry
 * of $runs (['stdout' => ..., 'stderr' => ..., 'exit' => ...], all optional;
 * the last entry repeats) through a PHP one-liner instead of gallery-dl.
 *
 * Returns the commands gallery-dl would have been run with; $runConfigs, when
 * given, collects the decoded config each run was handed last.
 *
 * @param  list<array{stdout?: string, stderr?: string, exit?: int}>  $runs
 * @param  ArrayObject<int, mixed>|null  $runConfigs
 * @return ArrayObject<int, list<string>>
 */
function fakeGalleryDlProcesses(array $runs, ?ArrayObject $runConfigs = null): ArrayObject
{
    $commands = new ArrayObject;

    app()->instance(GalleryDl::class, new GalleryDl(
        function (array $command) use ($commands, $runs, $runConfigs): Process {
            $run = $runs[min(count($commands), count($runs) - 1)];
            $commands[] = $command;

            // A download's per-run config is deleted once gallery-dl exits, so
            // keep a decoded copy of the last --config file as it was handed over.
            if ($runConfigs !== null) {
                $configs = array_keys($command, '--config', true);
                $runConfigs[] = json_decode((string) file_get_contents($command[end($configs) + 1]), true);
            }

            return new Process(
                [PHP_BINARY, '-r', 'fwrite(STDOUT, (string) getenv("FAKE_STDOUT")); fwrite(STDERR, (string) getenv("FAKE_STDERR")); exit((int) getenv("FAKE_EXIT"));'],
                null,
                [
                    'FAKE_STDOUT' => $run['stdout'] ?? '',
                    'FAKE_STDERR' => $run['stderr'] ?? '',
                    'FAKE_EXIT' => (string) ($run['exit'] ?? 0),
                ],
            );
        }
    ));

    return $commands;
}

/**
 * Bind a GalleryDl whose runs are the PHP code $listing and, for a download,
 * $download, run in the run's directory.
 *
 * @param  (Closure(): void)|null  $onStart  called right before each run
 */
function fakeGalleryDlRuns(string $listing, string $download = '', ?Closure $onStart = null): void
{
    app()->instance(GalleryDl::class, new GalleryDl(function (array $command) use ($listing, $download, $onStart): Process {
        if ($onStart !== null) {
            $onStart();
        }

        return new Process([PHP_BINARY, '-r', in_array('--dump-json', $command, true) ? $listing : $download]);
    }));
}

/**
 * Put an ffmpeg in $directory, and first in the PATH, that writes a part of
 * its output and then takes $seconds, like one working on a large file. Its
 * process id goes to the file "pid" beside it. Put the PATH back afterwards.
 */
function useSlowFfmpeg(string $directory, int $seconds): void
{
    file_put_contents($directory.'/ffmpeg', <<<SH
        #!/bin/sh
        echo $$ > {$directory}/pid
        for output; do :; done
        echo partial > "\$output"
        exec sleep {$seconds}
        SH);
    chmod($directory.'/ffmpeg', 0755);
    putenv("PATH={$directory}:".getenv('PATH'));
}

/**
 * Make $file, a one-second MP4 with a text caption track for each of
 * $tracks: [language tag, name, caption text], named the way yt-dlp names
 * them (MP4 keeps no stream title).
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $tracks
 */
function videoWithCaptions(string $file, array $tracks): void
{
    $command = ['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=duration=1:size=64x48:rate=5'];
    $options = [];

    $srts = [];

    foreach ($tracks as $i => [$language, $name, $text]) {
        $srts[] = $srt = $file.".track{$i}.srt";
        file_put_contents($srt, "1\n00:00:00,000 --> 00:00:00,900\n{$text}\n");
        $command = [...$command, '-i', $srt];
        $options = [...$options, '-map', (string) ($i + 1), "-metadata:s:s:{$i}", "language={$language}", "-metadata:s:s:{$i}", "handler_name={$name}"];
    }

    try {
        (new Process([...$command, '-map', '0', ...$options, '-c:v', 'mpeg4', '-c:s', 'mov_text', $file]))->mustRun();
    } finally {
        array_map('unlink', $srts);
    }
}
