<?php

namespace App\Filament\Widgets;

use App\Models\QueueItem;
use App\Services\Download\DownloadOptions;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

class DownloadQueueWidget extends Widget
{
    private const ITEMS_SHOWN = 10;

    protected static string $view = 'filament.widgets.download-queue';

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $pollingInterval = '5s';

    public function getQueueData(): array
    {
        $line = app(DownloadLine::class);
        $counts = $line->countsByStatus();

        return [
            'items' => array_slice($line->listing(self::ITEMS_SHOWN), 0, self::ITEMS_SHOWN),
            'stats' => [
                'pending' => $counts['queued'] ?? 0,
                'downloading' => ($counts['starting'] ?? 0) + ($counts['downloading'] ?? 0),
                'completed' => $counts['completed'] ?? 0,
                'failed' => $counts['failed'] ?? 0,
                'total' => array_sum($counts),
            ],
        ];
    }

    public function clearCompleted(): void
    {
        QueueItem::where('type', 'download')->where('status', 'completed')->delete();

        $this->dispatch('$refresh');
    }

    public function retryFailed(string $downloadId): void
    {
        $item = QueueItem::where('type', 'download')
            ->where('status', 'failed')
            ->firstWhere('queue_id', $downloadId);

        if ($item && app(DownloadLine::class)->has($item->url)) {
            Notification::make()
                ->title('Already in the queue')
                ->info()
                ->send();
        } elseif ($item) {
            app(DownloadLine::class)->dismiss($downloadId);
            app(DownloadService::class)->downloadFromUrl($item->url, uniqid('retry_'), DownloadOptions::fromArray($item->meta));
        }

        $this->dispatch('$refresh');
    }
}
