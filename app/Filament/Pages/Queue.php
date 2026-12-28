<?php

namespace App\Filament\Pages;

use App\Models\FailedDownload;
use App\Services\Line\DownloadLine;
use App\Services\Maintenance\ImportService;
use App\Services\UploadService;
use App\Settings\MaintenanceSettings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

class Queue extends Page
{
    use DetectsConcurrencyErrors;

    /** How many waiting downloads are listed. There can be thousands, and the page polls. */
    private const WAITING_SHOWN = 50;

    /** How many of the busy sites are listed: a list can hold thousands. */
    private const SITES_SHOWN = 50;

    /** How many failed downloads are listed of each group. */
    private const FAILURES_SHOWN = 20;

    protected static ?string $navigationLabel = 'Queue';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.queue';

    public static function getNavigationIcon(): string|Htmlable|null
    {
        return new HtmlString(Blade::render('<livewire:queue-nav-icon />'));
    }

    public array $uploadQueue = [];

    public array $importQueue = [];

    public ?string $currentUploadId = null;

    public ?string $currentImportId = null;

    /**
     * What this request has read of the line; see sites().
     *
     * @var list<array{key: string, name: string, running: int, waiting: int, paused_until: ?string, next_in: ?int}>|null
     */
    private ?array $sites = null;

    /**
     * Reads the queues here, and nowhere else: once per request, and after
     * whatever the request changed.
     */
    public function render(): View
    {
        $this->uploadQueue = app(UploadService::class)->getQueue();
        $this->currentUploadId = collect($this->uploadQueue)->firstWhere('status', 'processing')['id'] ?? null;

        $this->importQueue = app(ImportService::class)->getQueue();
        $this->currentImportId = collect($this->importQueue)->firstWhere('status', 'importing')['id'] ?? null;

        return parent::render();
    }

    protected function getViewData(): array
    {
        $sites = $this->sites();
        $downloads = app(DownloadLine::class)->listing(self::WAITING_SHOWN);

        $listed = count(array_keys(array_column($downloads, 'status'), 'queued', true));

        return [
            'sites' => array_slice($sites, 0, self::SITES_SHOWN),
            'full' => $this->isFull() ? $this->counts()['running'] : null,
            'moreSites' => max(0, count($sites) - self::SITES_SHOWN),
            'groups' => app(DownloadLine::class)->groups(self::FAILURES_SHOWN),
            'downloads' => $downloads,
            'moreWaiting' => max(0, $this->counts()['waiting'] - $listed),
        ];
    }

    /**
     * Whether a site could start its next download if fewer ran elsewhere.
     */
    private function isFull(): bool
    {
        return $this->counts()['running'] >= app(MaintenanceSettings::class)->download_max_running
            && in_array(0, array_column($this->sites(), 'next_in'), true);
    }

    /**
     * Each site with what runs and waits there. Read once per request, and
     * again after a change: the page, the button and its dialog all ask.
     *
     * @return list<array{key: string, name: string, running: int, waiting: int, paused_until: ?string, next_in: ?int}>
     */
    private function sites(): array
    {
        return $this->sites ??= app(DownloadLine::class)->overview();
    }

    /**
     * @return array{running: int, waiting: int}
     */
    private function counts(): array
    {
        return [
            'running' => array_sum(array_column($this->sites(), 'running')),
            'waiting' => array_sum(array_column($this->sites(), 'waiting')),
        ];
    }

    /**
     * $url is for a download whose row is gone by now.
     */
    public function cancelDownload(string $downloadId, string $url): void
    {
        $found = $this->changeLine(fn (): array => app(DownloadLine::class)->cancel($downloadId, $url));

        // The line is busy, or there was nothing left to cancel.
        if ($found === false || array_sum($found) === 0) {
            return;
        }

        Notification::make()
            // A running one takes a few seconds to stop.
            ->title($found['stopping'] > 0 ? 'Cancelling the download' : 'Download cancelled')
            ->info()
            ->send();
    }

    /**
     * Remove the message of a download that ended.
     */
    public function dismissDownload(string $downloadId): void
    {
        $this->changeLine(fn () => app(DownloadLine::class)->dismiss($downloadId));
    }

    /**
     * Try a group's failed download again.
     */
    public function retryDownload(string $url): void
    {
        $found = $this->changeLine(function () use ($url): bool {
            if (! app(DownloadLine::class)->retryInGroup($url)) {
                return false;
            }

            // As on the Logs page: the outcome settles the record.
            FailedDownload::query()->where('url', $url)->where('status', '!=', 'resolved')->latest('id')->first()?->markRetrying();

            return true;
        });

        if ($found) {
            Notification::make()->title('Back in the queue')->success()->send();
        }
    }

    public function cancelGroup(int $groupId): void
    {
        $found = $this->changeLine(fn (): array => app(DownloadLine::class)->cancelGroup($groupId));

        if ($found !== false && array_sum($found) > 0) {
            Notification::make()
                ->title($found['stopping'] > 0 ? 'Cancelling the downloads' : 'Downloads cancelled')
                ->info()
                ->send();
        }
    }

    /**
     * Remove a group that only shows what failed.
     */
    public function dismissGroup(int $groupId): void
    {
        $this->changeLine(fn () => app(DownloadLine::class)->dismissGroup($groupId));
    }

    public function cancelAllAction(): Action
    {
        return Action::make('cancelAll')
            ->label('Cancel all')
            ->color('danger')
            ->outlined()
            ->extraAttributes(['class' => 'whitespace-nowrap'])
            ->visible(fn (): bool => $this->sites() !== [])
            ->requiresConfirmation()
            ->modalHeading('Cancel all downloads')
            ->modalDescription(fn (array $arguments): string => "Cancel {$arguments['running']} running and {$arguments['waiting']} waiting downloads? Anything already saved stays in your library.")
            ->modalSubmitActionLabel('Cancel all')
            // "Cancel" would be ambiguous here.
            ->modalCancelActionLabel('Go back')
            ->mountUsing(function (Action $action): void {
                // Kept with the dialog: the page polls while it is open, and
                // the numbers shouldn't change while someone reads them.
                $counts = $this->counts();
                $this->mountedActionsArguments[array_key_last($this->mountedActionsArguments)] = $counts;
                $action->arguments($counts);
            })
            ->action(function (Action $action): void {
                $found = $this->changeLine(app(DownloadLine::class)->cancelAll(...));
                if ($found === false) {
                    $action->halt();
                }

                Notification::make()
                    ->title($found['stopping'] > 0 ? 'Cancelling the downloads' : 'Downloads cancelled')
                    ->info()
                    ->send();
            });
    }

    /**
     * End a site's pause.
     */
    public function resume(string $laneKey): void
    {
        $this->changeLine(fn () => app(DownloadLine::class)->resume($laneKey));
    }

    /**
     * Run $change on the download line, or tell the user that the line is
     * busy, in which case it changed nothing.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T|false what $change returns, or false when the line is busy
     */
    private function changeLine(callable $change): mixed
    {
        $this->sites = null;

        try {
            return $change();
        } catch (LockTimeoutException|\PDOException $e) {
            // Any other database error is a fault, not a matter of trying again.
            if (! $e instanceof LockTimeoutException && ! $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            Notification::make()
                ->title('The queue is busy. Try again in a moment.')
                ->warning()
                ->send();

            return false;
        }
    }

    public function cancelUpload($uploadId): void
    {
        $uploadService = app(UploadService::class);
        $uploadService->removeFromQueue($uploadId);

        Notification::make()
            ->title('Upload cancelled')
            ->info()
            ->send();

        $this->dispatch('refresh-upload-queue');
    }

    public function clearUploadQueue(): void
    {
        $uploadService = app(UploadService::class);
        $uploadService->clearQueue();

        Notification::make()
            ->title('Upload queue cleared')
            ->info()
            ->send();

        $this->dispatch('refresh-upload-queue');
    }

    public function cancelImport($importId): void
    {
        $importService = app(ImportService::class);
        $importService->removeFromQueue($importId);

        Notification::make()
            ->title('Import cancelled')
            ->info()
            ->send();

        $this->dispatch('refresh-import-queue');
    }

    public function clearImportQueue(): void
    {
        $importService = app(ImportService::class);
        $importService->clearQueue();

        Notification::make()
            ->title('Import queue cleared')
            ->info()
            ->send();

        $this->dispatch('refresh-import-queue');
    }
}
