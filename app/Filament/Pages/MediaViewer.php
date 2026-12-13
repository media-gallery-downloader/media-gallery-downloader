<?php

namespace App\Filament\Pages;

use App\Models\Media;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;

class MediaViewer extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-play';

    protected static string $view = 'filament.pages.media-viewer';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'view/{record}';

    public ?Media $media = null;

    public function mount(int|string $record): void
    {
        $this->media = Media::findOrFail($record);
    }

    /** @var Collection<int, Media>|null */
    private ?Collection $albumItems = null;

    /**
     * The items of the album this one belongs to, in order; empty for an
     * item that stands alone.
     *
     * @return Collection<int, Media>
     */
    public function albumItems(): Collection
    {
        return $this->albumItems ??= $this->media->album_id
            ? Media::where('album_id', $this->media->album_id)->orderBy('position')->get()
            : new Collection;
    }

    /** This item's place in its album, counted from 0. */
    public function albumIndex(): int
    {
        return (int) $this->albumItems()->search(fn (Media $item) => $item->id === $this->media->id);
    }

    public function previousItem(): ?Media
    {
        return $this->albumItems()->get($this->albumIndex() - 1);
    }

    public function nextItem(): ?Media
    {
        return $this->albumItems()->get($this->albumIndex() + 1);
    }

    /** "3 / 12" in an album, else nothing. */
    public function albumCounter(): ?string
    {
        return $this->albumItems()->isNotEmpty()
            ? ($this->albumIndex() + 1).' / '.$this->albumItems()->count()
            : null;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->media->album
            ? $this->media->album->title.' · '.$this->albumCounter()
            : $this->media->name;
    }

    public function getHeading(): string|Htmlable
    {
        return $this->media->album->title ?? $this->media->name;
    }

    #[\Override]
    public function getSubheading(): string|Htmlable|null
    {
        // The counter sits beside the arrows; the heading names the album.
        return $this->media->album ? $this->media->name : null;
    }
}
