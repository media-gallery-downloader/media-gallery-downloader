<?php

use App\Services\Line\DownloadLine;
use App\Support\Cancellation;
use App\Support\DownloadCancelledException;
use App\Support\StoppableProcess;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** Make this a download that is cancelled $seconds from now. */
function cancelAfter(float $seconds): void
{
    app()->instance(DownloadLine::class, new class(hrtime(true) / 1e9 + $seconds) extends DownloadLine
    {
        public function __construct(private float $cancelledAt) {}

        public function isCancelled(string $id, string $token): bool
        {
            return hrtime(true) / 1e9 >= $this->cancelledAt;
        }
    });
    app()->instance(Cancellation::class, Cancellation::for('dl-1', 'token'));
}

/**
 * Run $script with sh until it is cancelled. Returns the process and how many
 * seconds that took.
 *
 * @return array{Process, float}
 */
function runUntilCancelled(string $script): array
{
    $process = new Process(['sh', '-c', $script]);
    $start = hrtime(true);

    expect(fn () => StoppableProcess::run($process))->toThrow(DownloadCancelledException::class);

    return [$process, (hrtime(true) - $start) / 1e9];
}

/**
 * The process ids $process printed, one per line.
 *
 * @return list<int>
 */
function printedPids(Process $process): array
{
    return array_map(intval(...), explode("\n", trim($process->getOutput())));
}

/**
 * Those of $pids that still run. A killed program takes a moment to end.
 *
 * @param  list<int>  $pids
 * @return array<int, int>
 */
function stillRunning(array $pids): array
{
    $giveUpAt = hrtime(true) + 1e9;
    while (($running = array_filter($pids, programRuns(...))) !== [] && hrtime(true) < $giveUpAt) {
        usleep(10_000);
    }

    return $running;
}

it('stops a running program and the ones it started', function () {
    cancelAfter(1);

    [$process, $seconds] = runUntilCancelled('sleep 60 & echo $$; echo $!; trap "kill $!; exit 7" INT; wait');

    expect($seconds)->toBeLessThan(8)
        // It ended by itself, as asked.
        ->and($process->getExitCode())->toBe(7)
        ->and(printedPids($process))->toHaveCount(2)
        ->and(stillRunning(printedPids($process)))->toBe([]);
});

it('kills a program that ignores the request to stop, and the ones it started', function () {
    cancelAfter(1);

    // The child starts one too: a program's own children are not all of them.
    [$process, $seconds] = runUntilCancelled('trap "" INT; echo $$; sh -c \'echo $$; sleep 60 & echo $!; wait\'; wait');

    $pids = printedPids($process);
    expect($seconds)->toBeGreaterThan(5)->toBeLessThan(10)
        ->and($pids)->toHaveCount(3)
        ->and(stillRunning($pids))->toBe([])
        // Nor listed as a zombie: each was collected by the one that started it.
        ->and(array_filter($pids, fn (int $pid) => file_exists("/proc/{$pid}")))->toBe([]);
});

it('ends what a program leaves running when it stops as asked', function () {
    cancelAfter(1);

    [$process, $seconds] = runUntilCancelled('sleep 60 & echo $$; echo $!; trap "exit 7" INT; wait');

    expect($seconds)->toBeLessThan(5)
        ->and($process->getExitCode())->toBe(7)
        ->and(printedPids($process))->toHaveCount(2)
        ->and(stillRunning(printedPids($process)))->toBe([]);
});

it('kills a program that starts another one whenever one ends', function () {
    cancelAfter(1);

    [$process] = runUntilCancelled('trap "" INT; echo $$; while :; do sleep 60 & echo $!; wait; done');

    $pids = printedPids($process);
    expect(count($pids))->toBeGreaterThan(2)
        ->and(stillRunning($pids))->toBe([]);
});

// Linux gives a process id out again, but no test can make it do so.
it('does not kill a program that has the process id of one that ended', function () {
    $call = fn (string $method, mixed $argument) => (new ReflectionMethod(StoppableProcess::class, $method))->invoke(null, $argument);
    $process = new Process(['sleep', '60']);
    $process->start();
    $pid = $process->getPid();
    $noted = $call('startedBy', getmypid())[$pid];

    $call('kill', [$pid => ['startTime' => (string) ($noted['startTime'] - 1)] + $noted]);
    usleep(100_000);
    expect(programRuns($pid))->toBeTrue();

    $call('kill', [$pid => $noted]);
    expect(stillRunning([$pid]))->toBe([]);
});

it('does not start a program for a download that is cancelled already', function () {
    cancelAfter(0);
    $process = new Process(['true']);

    expect(fn () => StoppableProcess::run($process))->toThrow(DownloadCancelledException::class)
        ->and($process->isStarted())->toBeFalse();
});

it('passes on the program\'s output while it runs', function () {
    // Prints the rest only once the first line has been passed on.
    $process = new Process(['sh', '-c', 'echo first; read answer; echo second; echo oops >&2; exit 3']);
    $process->setInput($input = new InputStream);
    $process->setTimeout(5);
    $output = [];

    StoppableProcess::run($process, function (string $type, string $buffer) use (&$output, $input) {
        if ($output === []) {
            $input->write("seen\n");
            $input->close();
        }
        $output[] = [$type, $buffer];
    });

    expect($output[0])->toBe([Process::OUT, "first\n"])
        ->and($output)->toContain([Process::OUT, "second\n"], [Process::ERR, "oops\n"])
        ->and($process->getOutput())->toBe("first\nsecond\n")
        ->and($process->getErrorOutput())->toBe("oops\n")
        ->and($process->getExitCode())->toBe(3);
});

it('reads a lot of output fast', function () {
    // 16 MB in small pieces with some work between them, like a real program.
    // The pipe holds 64 KB, and the program waits whenever it is full.
    $process = new Process([PHP_BINARY, '-r', 'for ($i = 0; $i < 2048; $i++) { echo str_repeat("x", 8192); hash("sha256", str_repeat("x", 20000)); }']);
    $readAt = [];

    StoppableProcess::run($process, function () use (&$readAt) {
        $readAt[] = hrtime(true) / 1e6;
    });

    $gaps = array_map(fn (float $from, float $to) => $to - $from, array_slice($readAt, 0, -1), array_slice($readAt, 1));
    sort($gaps);
    // In milliseconds. A busy machine makes many of them longer, but not all;
    // the pause for a quiet program, 20 ms, would.
    expect(strlen($process->getOutput()))->toBe(2048 * 8192)
        ->and($gaps[intdiv(count($gaps), 4)])->toBeLessThan(10);
});

it('still stops a program at its timeout, and the ones it started', function (string $onInterrupt, int $mostSeconds) {
    $process = new Process(['sh', '-c', "sleep 60 & echo \$\$; echo \$!; trap \"{$onInterrupt}\" INT; wait"]);
    $process->setTimeout(0.3);
    $start = hrtime(true);

    expect(fn () => StoppableProcess::run($process))->toThrow(ProcessTimedOutException::class, 'exceeded the timeout of 0.3 seconds.')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan($mostSeconds)
        ->and(printedPids($process))->toHaveCount(2)
        ->and(stillRunning(printedPids($process)))->toBe([]);
})->with([
    'stopping when asked' => ['kill $!; exit', 2],
    'ignoring the request' => ['', 7],
]);

it('stops the program, and the ones it started, when its output can\'t be passed on', function () {
    $process = new Process(['sh', '-c', 'sleep 60 & trap "kill $!; exit" INT; printf "%s\\n" $$ $!; wait']);

    expect(fn () => StoppableProcess::run($process, fn () => throw new RuntimeException('database is locked')))->toThrow(RuntimeException::class, 'database is locked')
        ->and(printedPids($process))->toHaveCount(2)
        ->and(stillRunning(printedPids($process)))->toBe([]);
});

it('stops the program also when its very first output can\'t be passed on', function () {
    // start() reads the output once. Make sure that there is some by then.
    $process = new class(['sh', '-c', 'echo $$; exec sleep 60']) extends Process
    {
        public function start(?callable $callback = null, array $env = []): void
        {
            parent::start($callback, $env);
            while ($this->getOutput() === '') {
                usleep(1000);
            }
        }
    };

    expect(fn () => StoppableProcess::run($process, fn () => throw new RuntimeException('database is locked')))->toThrow(RuntimeException::class, 'database is locked')
        ->and(stillRunning(printedPids($process)))->toBe([]);
});

it('passes on that a program could not be started', function () {
    // Linux takes no argument this long.
    $process = new Process(['true', str_repeat('x', 200_000)]);

    expect(fn () => StoppableProcess::run($process))->toThrow(ProcessStartFailedException::class);
});
