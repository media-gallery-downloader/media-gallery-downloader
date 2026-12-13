<?php

namespace App\Support;

/**
 * When a download job's work has to be over. Each gallery-dl and yt-dlp run
 * gets no more than the time that is left, so a job that runs many of them
 * (an album, a post's linked posts) ends with its own error before the queue
 * kills the worker, which would leave the running program and its cookie
 * copy behind.
 *
 * Bound as a scoped instance: none outside a job, and a job's own deadline
 * is forgotten when the worker takes the next one.
 */
final class Deadline
{
    private function __construct(private readonly ?float $endsAt) {}

    public static function none(): self
    {
        return new self(null);
    }

    public static function in(float $seconds): self
    {
        return new self(microtime(true) + $seconds);
    }

    public function passed(): bool
    {
        return $this->endsAt !== null && $this->endsAt <= microtime(true);
    }

    /**
     * $timeout (0: none), cut to the time that is left.
     *
     * @throws DeadlinePassedException when no time is left
     */
    public function cap(float $timeout): float
    {
        if ($this->endsAt === null) {
            return $timeout;
        }

        $left = $this->endsAt - microtime(true);

        if ($left <= 0) {
            throw new DeadlinePassedException('The download ran out of time; a retry fetches what is missing.');
        }

        return $timeout > 0 ? min($timeout, $left) : $left;
    }
}
