<?php

namespace App\Models;

use App\Services\Line\DownloadLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The downloads of one pasted list or playlist. Only DownloadLine writes it.
 * $done and $skipped count those that left the line; the others are rows of
 * queue_items.
 *
 * @see DownloadLine
 *
 * @property int $id
 * @property string $name
 * @property int $done
 * @property int $skipped
 * @property ?Carbon $reported_at
 */
class DownloadGroup extends Model
{
    protected $fillable = ['name', 'done', 'skipped', 'reported_at'];

    protected $casts = [
        'done' => 'integer',
        'skipped' => 'integer',
        'reported_at' => 'datetime',
    ];
}
