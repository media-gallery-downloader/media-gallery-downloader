<?php

namespace App\Models;

use App\Services\Download\DownloadOptions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FailedDownload extends Model
{
    use HasFactory;

    protected $fillable = [
        'url',
        'method',
        'error_message',
        'retry_count',
        'last_attempt_at',
        'next_retry_at',
        'status',
        'extra_args',
        'combine_args',
        'tags',
    ];

    protected $casts = [
        'last_attempt_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'combine_args' => 'boolean',
        'tags' => 'array',
    ];

    /**
     * The one-off yt-dlp arguments this download was started with; rows
     * saved before those existed have none.
     */
    public function downloadOptions(): DownloadOptions
    {
        return DownloadOptions::fromArray($this->only(['extra_args', 'combine_args']));
    }

    /**
     * Record (or advance) the failure of a download.
     *
     * Reuses the URL's existing un-resolved row so retries don't accumulate
     * duplicates, and ALWAYS goes through markFailed() so every failure
     * advances the exponential backoff and the attempt cap. (Previously the
     * row was reset to a fresh 'pending' with no next_retry_at, so the hourly
     * retry task re-queued it immediately, forever.)
     *
     * @param  list<string>  $tags  for what a retry saves
     */
    public static function record(string $url, string $method, string $message, DownloadOptions $options, int $maxRetries = 5, array $tags = []): void
    {
        $row = self::where('url', $url)
            ->whereIn('status', ['pending', 'retrying'])
            ->latest('id')
            ->first();

        if (! $row) {
            $row = self::create([
                'url' => $url,
                'method' => $method,
                'error_message' => $message,
                'status' => 'pending',
                'retry_count' => 0,
                'last_attempt_at' => now(),
                ...$options->toArray(),
                'tags' => $tags,
            ]);
        } else {
            $row->method = $method;
            $row->fill([...$options->toArray(), 'tags' => $tags]);
        }

        $row->markFailed($message, $maxRetries);
    }

    /**
     * Scope for pending retries
     */
    public function scopePendingRetry($query)
    {
        return $query->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', now());
            });
    }

    /**
     * Scope for permanently failed
     */
    public function scopePermanentlyFailed($query)
    {
        return $query->where('status', 'failed');
    }

    /**
     * Mark as retrying
     */
    public function markRetrying(): void
    {
        $this->update([
            'status' => 'retrying',
            'last_attempt_at' => now(),
            'retry_count' => $this->retry_count + 1,
        ]);
    }

    /**
     * Mark as failed with exponential backoff. markRetrying() counts towards
     * $maxRetries too, so the default of 5 makes 3 attempts in all.
     */
    public function markFailed(string $errorMessage, int $maxRetries = 5): void
    {
        $newRetryCount = $this->retry_count + 1;

        if ($newRetryCount >= $maxRetries) {
            $this->update([
                'status' => 'failed',
                'error_message' => $errorMessage,
                'last_attempt_at' => now(),
                'retry_count' => $newRetryCount,
                'next_retry_at' => null,
            ]);
        } else {
            // Exponential backoff: 10 minutes after the first failed attempt
            // (count 1), 40 after the second (count 3). The third marks the
            // row permanently 'failed' (no more auto-retries).
            $delayMinutes = pow(2, $newRetryCount) * 5;

            $this->update([
                'status' => 'pending',
                'error_message' => $errorMessage,
                'last_attempt_at' => now(),
                'retry_count' => $newRetryCount,
                'next_retry_at' => now()->addMinutes($delayMinutes),
            ]);
        }
    }

    /**
     * Mark as resolved
     */
    public function markResolved(): void
    {
        $this->update([
            'status' => 'resolved',
            'next_retry_at' => null,
        ]);
    }
}
