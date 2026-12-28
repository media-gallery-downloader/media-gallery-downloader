<?php

namespace App\Support;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs gallery-dl, yt-dlp or ffmpeg the way Process::run() does, and stops it
 * when the download it works for is cancelled (see Cancellation). However a
 * run ends early, the programs it started end too: Process::run() leaves the
 * ffmpeg of a yt-dlp that timed out running.
 */
final class StoppableProcess
{
    /** How long a program gets to stop by itself. */
    private const STOP_SECONDS = 5;

    /** How long it then gets to collect the programs it started, once they are killed. */
    private const COLLECT_SECONDS = 1;

    private const PAUSE_MICROSECONDS = 20_000;

    /**
     * The pause while the program is printing: it waits once the pipe is full
     * (64 KB), and gallery-dl can print megabytes.
     */
    private const SHORT_PAUSE_MICROSECONDS = 1_000;

    /**
     * @param  (callable(string, string): void)|null  $callback  gets the output as it comes (see Process::run())
     *
     * @throws DownloadCancelledException when the download was cancelled
     * @throws ProcessTimedOutException up to STOP_SECONDS and COLLECT_SECONDS after the process's timeout
     */
    public static function run(Process $process, ?callable $callback = null): void
    {
        $cancellation = app(Cancellation::class);
        $cancellation->check();

        try {
            // Inside the try: start() can already pass on some output.
            $process->start(function (string $type, string $buffer) use (&$callback): void {
                if ($callback !== null) {
                    $callback($type, $buffer);
                }
            });

            // isRunning() also reads the output.
            while ($process->isRunning()) {
                self::checkTimeout($process);
                $cancellation->check();

                $printing = microtime(true) - $process->getLastOutputTime() < 0.1;
                usleep($printing ? self::SHORT_PAUSE_MICROSECONDS : self::PAUSE_MICROSECONDS);
            }
        } catch (Throwable $e) {
            // What it still prints is read, but no longer passed on.
            $callback = null;
            self::stop($process);

            throw $e;
        }

        $process->wait();
    }

    /**
     * In place of Process::checkTimeout(), which kills the program by itself,
     * and only that one. No caller sets an idle timeout, so this has none.
     */
    private static function checkTimeout(Process $process): void
    {
        $timeout = $process->getTimeout();

        if ($timeout !== null && microtime(true) - $process->getStartTime() > $timeout) {
            throw new ProcessTimedOutException($process, ProcessTimedOutException::TYPE_GENERAL);
        }
    }

    private static function stop(Process $process): void
    {
        $pid = $process->getPid();
        if ($pid === null) {
            return;
        }

        // Noted now: once the program has ended, nothing tells what it started.
        $started = self::startedBy($pid);

        // Not SIGTERM: yt-dlp stops the ffmpeg it started on SIGINT only.
        posix_kill($pid, SIGINT);

        // Not microtime(): the wall clock can be set back.
        $giveUpAt = hrtime(true) + self::STOP_SECONDS * 1e9;
        while ($process->isRunning() && hrtime(true) < $giveUpAt) {
            usleep(self::PAUSE_MICROSECONDS);
        }

        // yt-dlp waits for that ffmpeg to end, which it doesn't while a server
        // sends nothing. So what the program started is killed before it, and
        // the last ones first: only the program that started one can collect
        // it. In the container nothing else does, and it would stay listed as
        // a zombie.
        $giveUpAt = hrtime(true) + self::COLLECT_SECONDS * 1e9;
        while ($process->isRunning() && hrtime(true) < $giveUpAt && ($running = self::startedBy($pid)) !== []) {
            $started = $running + $started;
            self::kill(array_diff_key($running, array_column($running, null, 'parent')));
            usleep(self::PAUSE_MICROSECONDS);
        }

        if ($process->isRunning()) {
            // It may have started another one since.
            $started = self::startedBy($pid) + $started;
            $process->stop(0);
        }

        self::kill($started);
    }

    /**
     * The programs $pid started that still run, and those they started, by
     * process id. A program comes before those it started.
     *
     * @return array<int, array{parent: int, startTime: string}>
     */
    private static function startedBy(int $pid): array
    {
        $programs = [];
        foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $directory) {
            $id = (int) basename($directory);
            $programs[$id] = self::program($id);
        }

        $started = [];
        $parents = [$pid => true];
        while ($parents !== []) {
            $parents = array_filter($programs, fn (?array $program): bool => $program !== null && isset($parents[$program['parent']]));
            $started += $parents;
        }

        return $started;
    }

    /**
     * @param  array<int, array{parent: int, startTime: string}>  $programs  as startedBy() noted them
     */
    private static function kill(array $programs): void
    {
        foreach ($programs as $pid => $program) {
            // One that ended may have left its process id to another program.
            if ((self::program($pid)['startTime'] ?? null) === $program['startTime']) {
                posix_kill($pid, SIGKILL);
            }
        }
    }

    /**
     * What Linux says about a running program, null when it has ended.
     *
     * @return array{parent: int, startTime: string}|null
     */
    private static function program(int $pid): ?array
    {
        // "pid (name) state parent ...", and the start time is the 22nd field.
        // The name can hold anything, so count from the last bracket.
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");
        $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return isset($fields[19]) ? ['parent' => (int) $fields[1], 'startTime' => $fields[19]] : null;
    }
}
