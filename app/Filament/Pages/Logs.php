<?php

namespace App\Filament\Pages;

use App\Models\FailedDownload;
use App\Models\FailedUpload;
use App\Services\DownloadService;
use App\Services\Line\DownloadLine;
use App\Services\MaintenanceService;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\File;

/**
 * @property Form $form
 */
class Logs extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static string $view = 'filament.pages.logs';

    protected static ?int $navigationSort = 50;

    public ?array $data = [];

    /**
     * Badge on the Logs nav item: number of failed downloads/uploads needing
     * attention (anything not resolved). Null hides the badge entirely.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = FailedDownload::where('status', '!=', 'resolved')->count()
            + FailedUpload::where('status', '!=', 'resolved')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public function mount()
    {
        $this->form->fill([
            'log_lines' => 100,
        ]);
    }

    // Failed downloads methods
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
    }

    public function deleteDownload(int $id): void
    {
        FailedDownload::destroy($id);

        Notification::make()
            ->title('Failed download removed')
            ->success()
            ->send();
    }

    public function clearResolved(): void
    {
        FailedDownload::where('status', 'resolved')->delete();

        Notification::make()
            ->title('Resolved downloads cleared')
            ->success()
            ->send();
    }

    public function clearAllFailed(): void
    {
        FailedDownload::where('status', 'failed')->delete();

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
    }

    /** Clear the whole failed-downloads log (every status). */
    public function clearAllDownloads(): void
    {
        FailedDownload::query()->delete();

        Notification::make()
            ->title('Failed downloads log cleared')
            ->success()
            ->send();
    }

    /** Clear the whole failed-uploads log (every status). */
    public function clearAllUploads(): void
    {
        FailedUpload::query()->delete();

        Notification::make()
            ->title('Failed uploads log cleared')
            ->success()
            ->send();
    }

    // Failed uploads methods
    public function getFailedUploads(): array
    {
        return FailedUpload::orderByDesc('created_at')
            ->take(20)
            ->get()
            ->toArray();
    }

    public function deleteUpload(int $id): void
    {
        FailedUpload::destroy($id);

        Notification::make()
            ->title('Failed upload removed')
            ->success()
            ->send();
    }

    public function clearResolvedUploads(): void
    {
        FailedUpload::where('status', 'resolved')->delete();

        Notification::make()
            ->title('Resolved uploads cleared')
            ->success()
            ->send();
    }

    public function clearAllFailedUploads(): void
    {
        FailedUpload::where('status', 'failed')->delete();

        Notification::make()
            ->title('Failed uploads cleared')
            ->success()
            ->send();
    }

    // System log methods
    protected function getLogFiles(): array
    {
        $files = File::glob(storage_path('logs/*.log'));
        $options = [];
        foreach ($files as $file) {
            $filename = basename($file);
            $options[$filename] = $filename;
        }
        krsort($options);

        return $options;
    }

    /**
     * The full path of a log file the page lists, null for any other name: the
     * selected name comes from the browser, which can send any path.
     */
    private function logPath(string $filename): ?string
    {
        return array_key_exists($filename, $this->getLogFiles())
            ? storage_path('logs/'.$filename)
            : null;
    }

    protected function getLogContent(string $filename, int $lines = 100): string
    {
        $path = $this->logPath($filename);
        if ($path === null) {
            return 'File not found.';
        }

        $command = "tail -n {$lines} ".escapeshellarg($path);
        $output = shell_exec($command);

        return $output ?: 'Log is empty or could not be read.';
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Section::make('System Logs')
                ->description('View and download system logs.')
                ->collapsible()
                ->schema([
                    Forms\Components\Select::make('log_file')
                        ->label('Select Log File')
                        ->options($this->getLogFiles())
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set) {
                            if ($state) {
                                $set('log_content', $this->getLogContent($state));
                                $set('log_lines', 100);
                            }
                        }),

                    Forms\Components\Textarea::make('log_content')
                        ->label('Log Content')
                        ->rows(20)
                        ->readOnly()
                        ->extraAttributes(['class' => 'font-mono text-xs']),

                    Forms\Components\Actions::make([
                        Forms\Components\Actions\Action::make('refresh')
                            ->label('Refresh')
                            ->icon('heroicon-m-arrow-path')
                            ->action(function (Forms\Get $get, Forms\Set $set) {
                                $file = $get('log_file');
                                $lines = $get('log_lines') ?? 100;
                                if ($file) {
                                    $set('log_content', $this->getLogContent($file, $lines));
                                }
                            }),

                        Forms\Components\Actions\Action::make('load_more')
                            ->label('Load More (+100 lines)')
                            ->icon('heroicon-m-plus')
                            ->action(function (Forms\Get $get, Forms\Set $set) {
                                $file = $get('log_file');
                                $lines = ($get('log_lines') ?? 100) + 100;
                                $set('log_lines', $lines);
                                if ($file) {
                                    $set('log_content', $this->getLogContent($file, $lines));
                                }
                            }),

                        Forms\Components\Actions\Action::make('download')
                            ->label('Download Log')
                            ->icon('heroicon-m-arrow-down-tray')
                            ->action(function (Forms\Get $get) {
                                $path = $this->logPath((string) $get('log_file'));
                                if ($path !== null) {
                                    return response()->download($path);
                                }
                            }),
                    ])->alignRight(),

                    Forms\Components\Hidden::make('log_lines')->default(100),
                ])->columnSpanFull(),
        ])->statePath('data');
    }
}
