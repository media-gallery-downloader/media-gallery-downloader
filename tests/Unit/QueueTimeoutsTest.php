<?php

use App\Jobs\ProcessDownloadJob;
use App\Jobs\ProcessRestoreDownloadJob;
use App\Services\Line\DownloadLine;
use Illuminate\Contracts\Queue\ShouldQueue;

// Three time limits act on a running job, and they only work in this order:
//
//     job $timeout  <  Horizon supervisor timeout  <  queue retry_after
//
// Horizon's auto-balancer scales a pool down by terminating its oldest worker,
// which may be the one running a job. A terminating worker gets the supervisor
// timeout to finish and is then killed, whatever the job's own $timeout says.
// The queue hands a reserved job to another worker after retry_after, and with
// `tries = 1` that worker fails it as "has been attempted too many times".
// With a 60 second supervisor timeout and a 90 second retry_after, that is how
// downloads longer than about a minute ended.

/**
 * The $timeout each queued job class declares (null when it declares none).
 *
 * @return array<class-string, int|null>
 */
function queuedJobTimeouts(): array
{
    $timeouts = [];

    foreach (glob(app_path('Jobs/*.php')) as $file) {
        $class = 'App\\Jobs\\'.basename($file, '.php');

        if (is_subclass_of($class, ShouldQueue::class)) {
            $timeouts[$class] = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;
        }
    }

    return $timeouts;
}

/**
 * Every Horizon supervisor's timeout, per environment, as Horizon resolves it:
 * the environment's settings on top of the defaults.
 *
 * @return array<string, int>
 */
function horizonSupervisorTimeouts(): array
{
    $timeouts = [];

    foreach (config('horizon.environments') as $environment => $supervisors) {
        foreach ($supervisors as $name => $overrides) {
            $options = array_merge(config("horizon.defaults.{$name}", []), $overrides);
            $timeouts["{$environment}/{$name}"] = (int) $options['timeout'];
        }
    }

    return $timeouts;
}

it('finds the queued jobs', function () {
    expect(queuedJobTimeouts())->toHaveKey(ProcessDownloadJob::class);
});

// A job without its own $timeout runs with the supervisor's, which is sized
// for the longest job: hours, not the minute a small job should be held to.
it('gives every queued job its own timeout', function () {
    foreach (queuedJobTimeouts() as $class => $timeout) {
        expect($timeout)->toBeInt("{$class} declares no \$timeout");
    }
});

it('lets a Horizon worker finish its longest job before killing it', function () {
    $longestJob = max(queuedJobTimeouts());

    expect(horizonSupervisorTimeouts())->not->toBeEmpty();

    foreach (horizonSupervisorTimeouts() as $supervisor => $timeout) {
        expect($timeout)->toBeGreaterThan(
            $longestJob,
            "Horizon supervisor {$supervisor} would kill a job that is still within its own timeout"
        );
    }
});

it('keeps a running job reserved until every timeout has passed', function (string $connection) {
    $retryAfter = config("queue.connections.{$connection}.retry_after");
    $longestWait = max([...queuedJobTimeouts(), ...horizonSupervisorTimeouts()]);

    expect($retryAfter)->toBeGreaterThan(
        $longestWait,
        "The {$connection} queue would hand a running job to a second worker"
    );
})->with(['redis', 'database']);

// The line gives up on a download whose job never began after this long. By
// then the queue has handed that job out again, should its worker have died.
it('waits for the queue before it takes back a download that never began', function (string $connection) {
    $hours = (new ReflectionClassConstant(DownloadLine::class, 'STALE_STARTING_HOURS'))->getValue();

    expect($hours * 3600)->toBeGreaterThan(config("queue.connections.{$connection}.retry_after"));
})->with(['redis', 'database']);

// The yt-dlp runs inside a job have their own (process) timeouts. Those have
// to end first: they fail the download with a real error and clean up, where
// the job timeout can only kill the worker.
it('gives download jobs longer than the yt-dlp runs inside them', function () {
    $jobs = queuedJobTimeouts();
    $metadata = config('mgd.timeouts.metadata');
    $download = config('mgd.timeouts.download');

    expect($jobs[ProcessDownloadJob::class])->toBeGreaterThan($metadata + $download)
        ->and($jobs[ProcessRestoreDownloadJob::class])->toBeGreaterThan($download);
});

// A download job's own work ends WRAP_UP_SECONDS before its timeout (see
// App\Support\Deadline): every run inside it gets no more than the time left.
// The deadline still has to leave room for one whole yt-dlp download, or no
// slow download could ever finish.
it('ends a download job\'s own work before its timeout, with room for a whole download', function () {
    $jobs = queuedJobTimeouts();
    $wrapUp = ProcessDownloadJob::WRAP_UP_SECONDS;

    expect($wrapUp)->toBeGreaterThan(0)
        ->and($jobs[ProcessDownloadJob::class] - $wrapUp)->toBeGreaterThan(config('mgd.timeouts.metadata') + config('mgd.timeouts.download'))
        ->and($jobs[ProcessRestoreDownloadJob::class] - $wrapUp)->toBeGreaterThan(config('mgd.timeouts.download'));
});

// A throttled CDN serves around 100 KB/s: a few hundred MB takes most of an
// hour. Five minutes (the old limit) fits about 35 MB at that rate.
it('allows a single download at least an hour', function () {
    expect(config('mgd.timeouts.download'))->toBeGreaterThanOrEqual(3600);
});

// Temp cleanup deletes what is older than this, going by modification time,
// and a download's temp directory keeps the time the download started. Shorter
// than the longest job, and cleanup deletes a download that is still running.
it('treats temp files as abandoned only after the longest job has ended', function () {
    expect(config('mgd.timeouts.stale_temp'))->toBeGreaterThan(max(queuedJobTimeouts()));
});
