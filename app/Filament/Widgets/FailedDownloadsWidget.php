<?php

namespace App\Filament\Widgets;

use App\Models\FailedDownload;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\MaintenanceService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

class FailedDownloadsWidget extends Widget
{
    protected static string $view = 'filament.widgets.failed-downloads';

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 'full';

    public function getFailedDownloads(): array
    {
        return FailedDownload::orderByDesc('created_at')
            ->take(20)
            ->get()
            ->toArray();
    }

    public function retryDownload(int $id): void
    {
        $failed = FailedDownload::find($id);
        if (! $failed) {
            return;
        }

        if (app(DownloadLine::class)->has($failed->url)) {
            Notification::make()
                ->title('Already in the queue')
                ->info()
                ->send();

            return;
        }

        $downloadService = app(DownloadService::class);

        $failed->markRetrying();

        try {
            // Queues the job; the job's outcome resolves or re-fails the row.
            $downloadService->retryFailed($failed);

            Notification::make()
                ->title('Download queued for retry')
                ->success()
                ->send();
        } catch (\Exception $e) {
            $failed->markFailed($e->getMessage());

            Notification::make()
                ->title('Retry failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }

        $this->dispatch('$refresh');
    }

    public function deleteDownload(int $id): void
    {
        FailedDownload::destroy($id);
        $this->dispatch('$refresh');

        Notification::make()
            ->title('Failed download removed')
            ->success()
            ->send();
    }

    public function clearResolved(): void
    {
        FailedDownload::where('status', 'resolved')->delete();
        $this->dispatch('$refresh');

        Notification::make()
            ->title('Resolved downloads cleared')
            ->success()
            ->send();
    }

    public function clearAllFailed(): void
    {
        FailedDownload::where('status', 'failed')->delete();
        $this->dispatch('$refresh');

        Notification::make()
            ->title('Failed downloads cleared')
            ->success()
            ->send();
    }

    public function retryAllPending(): void
    {
        $service = app(MaintenanceService::class);
        $count = $service->retryFailedDownloads();

        Notification::make()
            ->title("Retrying {$count} downloads")
            ->success()
            ->send();

        $this->dispatch('$refresh');
    }
}
