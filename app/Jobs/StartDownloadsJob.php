<?php

namespace App\Jobs;

use App\Services\Line\DownloadLine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Starts the downloads that are due. DownloadLine queues it for the moment a
 * site's wait or pause ends. It never queues another one: the sync queue
 * ignores delays, so that would go on forever.
 */
class StartDownloadsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 60;

    public $tries = 1;

    public function handle(DownloadLine $line): void
    {
        $line->start();
    }
}
