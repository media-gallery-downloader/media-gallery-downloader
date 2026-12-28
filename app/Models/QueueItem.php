<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One queued download or upload. Backs DownloadLine / UploadService.
 *
 * Stable, queryable fields (type, status, url, ...) are columns; per-update
 * dynamic data (progress, error, and any other extras) lives in the `meta`
 * JSON column so it round-trips with its original types.
 */
class QueueItem extends Model
{
    protected $fillable = [
        'queue_id',
        'type',
        'status',
        'url',
        'filename',
        'mime_type',
        'method',
        'meta',
        'priority',
        'run_token',
        'download_group_id',
    ];

    protected $casts = [
        'meta' => 'array',
        'download_group_id' => 'integer',
    ];
}
