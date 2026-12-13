<?php

namespace App\Console\Commands;

use App\Services\MaintenanceService;
use Illuminate\Console\Command;

/**
 * Keep the captions embedded in existing videos as caption files the browser
 * player can show. Queues a job per video without caption files, so a large
 * library doesn't time out; safe to run again.
 */
class ExtractCaptions extends Command
{
    protected $signature = 'media:extract-captions';

    protected $description = 'Copy the captions embedded in videos without caption files out to WebVTT caption files';

    public function handle(MaintenanceService $maintenance): int
    {
        $queued = $maintenance->queueCaptionExtraction();

        $this->info("Queued {$queued} videos without caption files. Each video's embedded text captions become caption files as the queue gets to it.");

        return self::SUCCESS;
    }
}
