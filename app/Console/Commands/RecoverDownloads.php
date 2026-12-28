<?php

namespace App\Console\Commands;

use App\Services\Line\DownloadLine;
use Illuminate\Console\Command;

/**
 * Puts the downloads back in line that were interrupted when the container
 * stopped. .docker/start.sh runs it before any worker: one that still runs
 * would be downloaded a second time.
 */
class RecoverDownloads extends Command
{
    protected $signature = 'downloads:recover';

    protected $description = 'Put interrupted downloads back in line (for the container\'s start, when no worker runs)';

    public function handle(DownloadLine $line): int
    {
        $this->info("Downloads put back in line: {$line->recover()}");

        return self::SUCCESS;
    }
}
