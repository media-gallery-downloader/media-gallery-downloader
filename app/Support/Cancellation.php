<?php

namespace App\Support;

use App\Services\Line\DownloadLine;
use PDOException;

/**
 * Whether the download a job is working on has been cancelled. Whatever takes
 * long in a download calls check() all the time; the line is only asked every
 * 2 seconds.
 *
 * Bound as a scoped instance, like Deadline: none outside a job, and a job's
 * own is forgotten when the worker takes the next one.
 */
final class Cancellation
{
    private const ASK_EVERY_SECONDS = 2;

    private bool $requested = false;

    /** In seconds of hrtime(): the wall clock can be set back. */
    private float $askAgainAt = 0;

    private function __construct(private readonly ?string $id, private readonly string $token = '') {}

    public static function none(): self
    {
        return new self(null);
    }

    /**
     * For the run $token of the download $id (see DownloadLine).
     */
    public static function for(string $id, string $token): self
    {
        return new self($id, $token);
    }

    /**
     * Once true, it stays true.
     */
    public function requested(): bool
    {
        if ($this->id === null || $this->requested || hrtime(true) / 1e9 < $this->askAgainAt) {
            return $this->requested;
        }

        try {
            $this->requested = app(DownloadLine::class)->isCancelled($this->id, $this->token);
        } catch (PDOException) {
            // A busy database must not end a download: ask again later.
        }

        $this->askAgainAt = hrtime(true) / 1e9 + self::ASK_EVERY_SECONDS;

        return $this->requested;
    }

    /**
     * @throws DownloadCancelledException when the download was cancelled
     */
    public function check(): void
    {
        if ($this->requested()) {
            throw new DownloadCancelledException('The download was cancelled.');
        }
    }
}
