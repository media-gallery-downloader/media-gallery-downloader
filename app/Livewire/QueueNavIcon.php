<?php

namespace App\Livewire;

use App\Filament\Pages\Home;
use App\Services\Line\DownloadLine;
use App\Services\UploadService;
use App\Support\GalleryListing;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * On every page, and polls: it never reads the links that wait, as there can
 * be thousands.
 */
class QueueNavIcon extends Component
{
    /**
     * The downloads and uploads that ran at the last poll.
     *
     * @var list<string>
     */
    #[Locked]
    public array $running = [];

    /**
     * The gallery's newest entries at the last poll; null before the first.
     *
     * @var array{media: int, album: int}|null
     */
    #[Locked]
    public ?array $newest = null;

    public function render()
    {
        // Check for failed and skipped downloads and notify. Filament shows
        // titles and bodies as HTML, and sites have a say in these.
        foreach (app(DownloadLine::class)->ended() as $item) {
            if ($item['status'] === 'failed') {
                Notification::make()
                    ->title('Download failed')
                    ->body(e($item['error'] ?? 'Unknown error'))
                    ->danger()
                    ->send();
            } else {
                // A gallery that was already downloaded in full: nothing failed,
                // but the user should know why no new tile appeared.
                Notification::make()
                    ->title('Already downloaded')
                    ->body(e($item['error']))
                    ->info()
                    ->send();
            }

            app(DownloadLine::class)->dismiss($item['id']);
        }

        foreach (app(DownloadLine::class)->endedGroups() as $group) {
            $this->report($group);
        }

        $running = [
            ...app(DownloadLine::class)->runningIds(),
            ...app(UploadService::class)->processingIds(),
        ];

        $newest = GalleryListing::newest();

        // What ended may have changed the gallery. A quick download starts and
        // ends between two polls: only its new entry shows that it ran.
        if (array_diff($this->running, $running) !== [] || $this->hasNewer($newest)) {
            $this->dispatch('refresh-gallery');
            $this->dispatch('refresh-gallery')->to(Home::class);
        }

        $this->running = $running;
        $this->newest = $newest;

        return view('livewire.queue-nav-icon', [
            'hasActive' => $running !== [],
        ]);
    }

    /**
     * One message for a whole list or playlist.
     *
     * @param  array{name: string, done: int, skipped: int, failed: int}  $group
     */
    private function report(array $group): void
    {
        $counts = array_filter([
            $group['done'] > 0 ? "{$group['done']} downloaded" : null,
            $group['skipped'] > 0 ? "{$group['skipped']} already in your library" : null,
            $group['failed'] > 0 ? "{$group['failed']} failed" : null,
        ]);

        Notification::make()
            ->title(e("{$group['name']} finished"))
            ->body(implode(', ', $counts).($group['failed'] > 0 ? '. The Queue page lists what failed.' : ''))
            ->status($group['failed'] > 0 ? 'warning' : 'success')
            ->send();
    }

    /**
     * @param  array{media: int, album: int}  $newest
     */
    private function hasNewer(array $newest): bool
    {
        return $this->newest !== null
            && ($newest['media'] > $this->newest['media'] || $newest['album'] > $this->newest['album']);
    }
}
