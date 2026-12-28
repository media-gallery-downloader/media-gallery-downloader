<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What keeps a lane's links waiting besides its running downloads (see
 * App\Services\Line\DownloadLine): the wait after each download that ended,
 * which keeps its slot busy, and the pause after the site refused one.
 *
 * @property string $key
 * @property list<int> $cooldowns when each wait ends (Unix time)
 * @property Carbon|null $paused_until
 */
class LaneState extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'key',
        'cooldowns',
        'paused_until',
    ];

    protected $attributes = [
        'cooldowns' => '[]',
    ];

    protected $casts = [
        'cooldowns' => 'array',
        'paused_until' => 'datetime',
    ];

    /**
     * The waits that aren't over, the first to end first.
     *
     * @return list<int>
     */
    public function activeCooldowns(): array
    {
        $active = array_filter($this->cooldowns, fn (int $end): bool => $end > now()->timestamp);
        sort($active);

        return $active;
    }

    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }
}
