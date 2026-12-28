<?php

namespace App\Filament\Pages;

use App\Models\Album;
use App\Models\Media;
use App\Services\Download\DownloadOptions;
use App\Services\Download\InvalidYtDlpArgumentsException;
use App\Services\Download\PastedLinks;
use App\Services\Download\YtDlpArguments;
use App\Services\DownloadService;
use App\Services\UploadService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Spatie\Tags\Tag;

/**
 * @property Form $form
 */
class Home extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-home';

    protected static ?string $navigationLabel = 'Home';

    protected static ?int $navigationSort = -5;

    protected static string $view = 'filament.pages.home';

    public ?array $data = [];

    /** Allowed page sizes — must match the gallery's per-page <select>. */
    public const PER_PAGE_OPTIONS = [10, 20, 50, 100];

    #[Url]
    public $per_page = 20;

    #[Url]
    public $sort = 'newest';

    #[Url]
    public ?string $search = null;

    /** @var array<int, string> Tag names the gallery is filtered by (match all). */
    #[Url]
    public array $tags = [];

    /**
     * Current gallery page. Kept in the URL (and thus in Livewire state) so it
     * survives round-trips like opening the edit modal — without this the plain
     * paginator re-resolves to page 1 on every Livewire update.
     */
    #[Url]
    public ?int $page = 1;

    /** Which intake the Add Media bar shows: 'download' (default) or 'upload'. */
    public string $intakeMode = 'download';

    /** Whether the one-off yt-dlp arguments section under the URL is open. */
    public bool $showDownloadOptions = false;

    /**
     * What checkLinks() found in the URL field; null while it is empty.
     *
     * @var array{links: int, new: int, repeated: int, owned: int, waiting: int, ignored: list<string>, ignored_count: int, playlists: int, sites: array<string, int>, text: string}|null
     */
    #[Locked]
    public ?array $pasted = null;

    /**
     * No page header: the "Home" heading only repeated the nav label and cost
     * ~100px of gallery space (worse on phones). Empty string skips Filament's
     * whole header block; getTitle() still names the browser tab.
     */
    public function getHeading(): string
    {
        return '';
    }

    public function mount()
    {
        // Persist an explicit per-page choice across visits (no accounts, so a
        // long-lived cookie). A ?per_page in the URL is the user picking a size —
        // remember it; a bare URL restores the remembered size over the default.
        // Must run before form->fill(): building the form captures per_page into
        // the gallery's viewData.
        $fromUrl = request()->query('per_page');
        if ($fromUrl !== null) {
            if (in_array((int) $fromUrl, self::PER_PAGE_OPTIONS, true)) {
                Cookie::queue('gallery_per_page', (string) (int) $fromUrl, 60 * 24 * 365);
            }
        } elseif (in_array((int) request()->cookie('gallery_per_page'), self::PER_PAGE_OPTIONS, true)) {
            $this->per_page = (int) request()->cookie('gallery_per_page');
        }

        $this->form->fill();
    }

    /**
     * Edit a media item's title, source and tags. Mounted from the gallery's
     * info ("i") button via wire:click="mountAction('editMediaInfo', { id })".
     */
    public function editMediaInfoAction(): Action
    {
        return Action::make('editMediaInfo')
            ->modalHeading('Edit media')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $media = Media::findOrFail($arguments['id']);

                return [
                    'name' => $media->name,
                    'source' => $media->source,
                    'tags' => $media->tags->map(fn (Tag $tag) => $tag->name)->all(),
                    'file_name' => $media->file_name,
                    'size' => $media->size,
                    'created_at' => $media->created_at?->toDayDateTimeString(),
                ];
            })
            ->form([
                Forms\Components\TextInput::make('name')
                    ->label('Title')
                    ->required()
                    ->maxLength(255),
                ...$this->sourceFields('Where this came from — a URL or a note.'),
                Forms\Components\TagsInput::make('tags')
                    ->label('Tags')
                    ->suggestions($this->tagSuggestions())
                    ->helperText('Type to search existing tags or add a new one.'),
                Forms\Components\Placeholder::make('details')
                    ->label('Details')
                    ->content(fn (Forms\Get $get): string => trim(sprintf(
                        '%s · %s · %s',
                        $get('file_name') ?: '—',
                        $this->humanSize((int) $get('size')),
                        $get('created_at') ?: '—',
                    ))),
            ])
            ->action(function (array $data, array $arguments): void {
                $media = Media::findOrFail($arguments['id']);
                $media->update([
                    'name' => $data['name'],
                    ...$this->editedSource($data),
                ]);
                $media->syncTags($data['tags'] ?? []);

                $this->dispatch('media-renamed', kind: 'media', id: $media->id, name: $media->name);
                Notification::make()->title('Media updated')->success()->send();
            });
    }

    /**
     * Edit an album's title, source and tags. Mounted from an album tile's
     * info ("i") button via wire:click="mountAction('editAlbumInfo', { id })".
     * The tags belong to the album; its items keep their own.
     */
    public function editAlbumInfoAction(): Action
    {
        return Action::make('editAlbumInfo')
            ->modalHeading('Edit album')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $album = Album::findOrFail($arguments['id']);

                return [
                    'title' => $album->title,
                    'tags' => $album->tags->map(fn (Tag $tag) => $tag->name)->all(),
                    'item_count' => $album->itemCount(),
                    'size' => $album->totalSize(),
                    'source' => $album->source,
                ];
            })
            ->form([
                Forms\Components\TextInput::make('title')
                    ->label('Title')
                    ->required()
                    ->maxLength(255),
                ...$this->sourceFields('The post this album came from.'),
                Forms\Components\TagsInput::make('tags')
                    ->label('Tags')
                    ->suggestions($this->tagSuggestions())
                    ->helperText('Type to search existing tags or add a new one.'),
                Forms\Components\Placeholder::make('details')
                    ->label('Details')
                    ->content(fn (Forms\Get $get): string => sprintf(
                        '%d %s · %s',
                        (int) $get('item_count'),
                        (int) $get('item_count') === 1 ? 'item' : 'items',
                        $this->humanSize((int) $get('size')),
                    )),
            ])
            ->action(function (array $data, array $arguments): void {
                $album = Album::findOrFail($arguments['id']);
                $album->update(['title' => $data['title'], ...$this->editedSource($data)]);
                $album->syncTags($data['tags'] ?? []);

                $this->dispatch('media-renamed', kind: 'album', id: $album->id, name: $album->title);
                Notification::make()->title('Album updated')->success()->send();
            });
    }

    /**
     * The info forms' Source: a link to it, with an Edit button that swaps in
     * a text field. Until Edit is pressed the field is hidden, so saving
     * leaves the source as it was (see editedSource()).
     *
     * @return array<int, Forms\Components\Component>
     */
    private function sourceFields(string $helperText): array
    {
        return [
            Forms\Components\Hidden::make('editing_source')
                ->dehydrated(false),
            Forms\Components\Placeholder::make('source_link')
                // Keyed by state path, as fields are, so its Edit action can
                // be found inside the action modal's form.
                ->key(fn (Forms\Components\Placeholder $component): string => $component->getStatePath())
                ->label('Source')
                ->content(fn (Forms\Get $get): HtmlString|string => $this->sourceLink((string) $get('source')))
                ->hintAction(
                    Forms\Components\Actions\Action::make('editSource')
                        ->label('Edit')
                        ->icon('heroicon-m-pencil-square')
                        ->action(fn (Forms\Set $set) => $set('editing_source', true)),
                )
                ->hidden(fn (Forms\Get $get): bool => (bool) $get('editing_source')),
            Forms\Components\TextInput::make('source')
                ->label('Source')
                ->maxLength(2048)
                ->helperText($helperText)
                ->visible(fn (Forms\Get $get): bool => (bool) $get('editing_source')),
        ];
    }

    /**
     * A web address as a link that opens in a new tab; anything else (a
     * note, another scheme) as plain text.
     */
    private function sourceLink(string $source): HtmlString|string
    {
        $source = trim($source);

        if ($source === '') {
            return '—';
        }

        if (! preg_match('#^https?://\S+$#i', $source)) {
            return $source;
        }

        return new HtmlString(sprintf(
            '<a href="%1$s" target="_blank" rel="noopener noreferrer" class="text-primary-600 hover:underline dark:text-primary-400" style="word-break: break-all;">%1$s</a>',
            e($source),
        ));
    }

    /**
     * The source to save: only when its field was opened with Edit (a hidden
     * field is left out of the form's data).
     *
     * @param  array<string, mixed>  $data
     * @return array{source?: string}
     */
    private function editedSource(array $data): array
    {
        return array_key_exists('source', $data)
            ? ['source' => (string) ($data['source'] ?? '')] // column is NOT NULL
            : [];
    }

    /** Existing tag names, most-recent first, for the tags-input autocomplete. */
    private function tagSuggestions(): array
    {
        return Tag::query()->latest('id')->get()->map(fn (Tag $tag) => $tag->name)->unique()->values()->all();
    }

    private function humanSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '—';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }

    /**
     * The page is rendered inside `<x-filament-panels::form wire:submit="submit">`,
     * so pressing Enter in any field (e.g. the search box) submits the form.
     * There is no whole-form action — downloads/uploads run from their own
     * buttons / afterStateUpdated — so this is intentionally a no-op. Without it,
     * the form submit throws a MethodNotFoundException (500).
     */
    public function submit(): void
    {
        //
    }

    #[On('refresh-gallery')]
    public function refreshGallery(): void
    {
        $this->dispatch('$refresh');
    }

    public function toggleDownloadOptions(): void
    {
        $this->showDownloadOptions = ! $this->showDownloadOptions;
    }

    /**
     * One-off settings are active when arguments are entered, or when
     * "combine" is unchecked (no arguments then means none at all).
     */
    public function hasOneOffArguments(): bool
    {
        return trim((string) ($this->data['extra_args'] ?? '')) !== '' || ! ($this->data['combine_args'] ?? true);
    }

    /**
     * Look at what was pasted, for the notes under the field and the button's
     * label. startDownload() checks it again.
     */
    public function checkLinks(): void
    {
        $text = trim((string) ($this->data['url'] ?? ''));
        $this->pasted = $text === '' ? null : PastedLinks::check($text)->summary() + ['text' => $text];
    }

    /**
     * A single link the library holds: the button then asks for it again.
     */
    private function onlyOwned(): bool
    {
        return $this->pasted !== null && $this->pasted['links'] === 1 && $this->pasted['owned'] === 1;
    }

    private function downloadLabel(): string
    {
        return match (true) {
            $this->onlyOwned() => 'Download again',
            ($this->pasted['new'] ?? 0) > 1 => "Download {$this->pasted['new']} links",
            default => 'Start Download',
        };
    }

    /**
     * The "Start Download" button: queue the links with the one-off
     * arguments. They are checked first, so a mistake shows up here rather
     * than as a failed download. They stay filled in for the next links.
     */
    public function startDownload(): void
    {
        $text = trim((string) ($this->data['url'] ?? ''));

        if ($text === '') {
            Notification::make()->title('Error')->body('URL is required')->danger()->send();

            return;
        }

        $links = PastedLinks::check($text);

        if ($links->first === null) {
            Notification::make()->title('Error')->body('Please enter a valid URL')->danger()->send();

            return;
        }

        $options = new DownloadOptions((string) ($this->data['extra_args'] ?? ''), (bool) ($this->data['combine_args'] ?? true));

        try {
            app(YtDlpArguments::class)->validateText($options->extraArgs);
        } catch (InvalidYtDlpArgumentsException $e) {
            $this->showDownloadOptions = true;
            Notification::make()->title('Invalid extra arguments')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        // Only once the button has said "Download again".
        $again = $this->onlyOwned() && $this->pasted['text'] === $text;
        $urls = $again && $links->owned === 1 ? [$links->first] : $links->new;

        if ($urls === []) {
            $this->checkLinks();
            Notification::make()
                ->title($links->waiting > 0 ? 'Already in the queue' : 'Already in your library')
                ->body($this->onlyOwned() ? 'Press "Download again" to download it once more.' : null)
                ->info()
                ->send();

            return;
        }

        if (count($urls) === 1) {
            $this->addToDownloadQueue($urls[0], $options);
            $body = 'URL: '.$urls[0];
        } else {
            try {
                $added = app(DownloadService::class)->downloadList('List of '.count($urls).' links', $urls, $options);
            } catch (LockTimeoutException) {
                Notification::make()->title('The queue is busy. Try again in a moment.')->warning()->send();

                return;
            }
            $body = "{$added} links";
        }

        $this->data['url'] = null;
        $this->pasted = null;

        Notification::make()
            ->title('Added to download queue')
            ->body($body)
            ->info()
            ->send();
    }

    public function addToDownloadQueue(string $url, ?DownloadOptions $options = null): void
    {
        $downloadService = app(DownloadService::class);

        // Validate URL first
        if (! $downloadService->validateUrl($url)) {
            Notification::make()
                ->title('Invalid URL')
                ->body('Please enter a valid HTTP or HTTPS URL')
                ->danger()
                ->send();

            return;
        }

        // Generate unique download ID
        $downloadId = Str::uuid()->toString();

        // Add to queue and dispatch
        $downloadService->downloadFromUrl($url, $downloadId, $options);
    }

    public function deleteMedia($id): void
    {
        $media = Media::find($id);

        if ($media) {
            // Delete database record (files will be deleted by model observer)
            $media->delete();

            Notification::make()
                ->title('Media deleted')
                ->success()
                ->send();
        }
    }

    public function form(Form $form): Form
    {
        $uploadService = app(UploadService::class);

        return $form->schema([
            // Download + Upload share one compact, collapsible bar: the mode
            // pills sit in the section header and the body is a single row,
            // reclaiming vertical space for the gallery — matters most on
            // phones. Download is the default; Upload is rarely used.
            Section::make('Add Media')
                ->collapsible()
                ->compact(true)
                ->headerActions([
                    Forms\Components\Actions\Action::make('downloadMode')
                        ->label('Download')
                        ->icon('heroicon-m-cloud-arrow-down')
                        // Closure: resolved at render, AFTER a pill click mutates
                        // $intakeMode. An eager value is baked into the schema
                        // before the action runs, leaving the highlight one
                        // click behind.
                        ->color(fn (): string => $this->intakeMode === 'download' ? 'primary' : 'gray')
                        // Bubbles to the section root's x-on:expand listener, so
                        // a pill tap also reopens a manually collapsed bar.
                        ->extraAttributes(['x-on:click' => '$dispatch(`expand`)'])
                        ->action(fn () => $this->intakeMode = 'download'),
                    Forms\Components\Actions\Action::make('uploadMode')
                        ->label('Upload')
                        ->icon('heroicon-m-cloud-arrow-up')
                        ->color(fn (): string => $this->intakeMode === 'upload' ? 'primary' : 'gray')
                        ->extraAttributes(['x-on:click' => '$dispatch(`expand`)'])
                        ->action(fn () => $this->intakeMode = 'upload'),
                ])
                ->schema([
                    // URL | gear | Start Download. On phones the URL and gear
                    // share the first row and the button gets its own. The
                    // mgd-download-row class centres the three on each other
                    // (home.blade.php): the button's label can wrap to two lines
                    // and the gear is a smaller icon button.
                    Forms\Components\Grid::make(['default' => 12])
                        ->extraAttributes(['class' => 'mgd-download-row'])
                        ->visible(fn (): bool => $this->intakeMode === 'download')
                        ->schema([
                            Forms\Components\Textarea::make('url')
                                ->hiddenLabel()
                                ->placeholder('Paste a link, or a list with one link per line')
                                ->rows(3)
                                // Enter starts what the field holds, Shift+Enter
                                // adds a line. The check reads the library, so it
                                // waits for a pause, and for a change that matters.
                                ->extraInputAttributes([
                                    'inputmode' => 'url',
                                    'autocapitalize' => 'off',
                                    'spellcheck' => 'false',
                                    'enterkeyhint' => 'go',
                                    'x-on:keydown.enter' => <<<'JS'
                                        if (! $event.shiftKey && ! $event.isComposing) {
                                            $event.preventDefault();
                                            $wire.startDownload();
                                        }
                                        JS,
                                    'x-on:input.debounce.600ms' => <<<'JS'
                                        if ($el.value.trim() !== ($wire.pasted?.text ?? '')) {
                                            $wire.checkLinks();
                                        }
                                        JS,
                                ])
                                ->columnSpan(['default' => 10, 'sm' => 8]),
                            Forms\Components\Actions::make([
                                Forms\Components\Actions\Action::make('downloadOptions')
                                    ->label('Extra yt-dlp arguments for this download')
                                    ->iconButton()
                                    ->icon('heroicon-m-cog-6-tooth')
                                    // Highlighted while one-off settings are active,
                                    // even with the section closed: they still apply.
                                    ->color(fn (): string => $this->hasOneOffArguments() ? 'primary' : 'gray')
                                    ->action(fn () => $this->toggleDownloadOptions()),
                            ])->alignCenter()->columnSpan(['default' => 2, 'sm' => 1]),
                            Forms\Components\Actions::make([
                                Forms\Components\Actions\Action::make('download')
                                    ->label(fn (): string => $this->downloadLabel())
                                    ->icon('heroicon-m-cloud-arrow-down')
                                    ->action(fn () => $this->startDownload()),
                            ])->fullWidth()->columnSpan(['default' => 12, 'sm' => 3]),
                        ]),
                    Forms\Components\View::make('filament.forms.pasted-links')
                        ->visible(fn (): bool => $this->intakeMode === 'download')
                        ->viewData(['pasted' => $this->pasted]),
                    // The gear's section: one-off yt-dlp arguments below the URL.
                    Forms\Components\Grid::make(['default' => 12])
                        ->visible(fn (): bool => $this->intakeMode === 'download' && $this->showDownloadOptions)
                        ->schema([
                            Forms\Components\Textarea::make('extra_args')
                                ->label('Extra yt-dlp arguments')
                                ->placeholder('--impersonate firefox')
                                ->helperText('For downloads started here, and kept for their retries. Quote values that contain spaces.')
                                ->rows(2)
                                ->columnSpan(['default' => 12, 'sm' => 9]),
                            Forms\Components\Checkbox::make('combine_args')
                                ->label('Combine with Settings arguments')
                                ->helperText('Unchecked: use only the arguments here.')
                                ->default(true)
                                ->columnSpan(['default' => 12, 'sm' => 3]),
                        ]),
                    Forms\Components\FileUpload::make('file')
                        ->hiddenLabel()
                        ->visible(fn (): bool => $this->intakeMode === 'upload')
                        ->placeholder('Upload video or archive file')
                        ->acceptedFileTypes([
                            'video/*',
                            'application/zip',
                            'application/x-zip-compressed',
                            'application/x-tar',
                            'application/gzip',
                            'application/x-gzip',
                            'application/x-bzip2',
                            'application/x-7z-compressed',
                            'application/x-rar-compressed',
                            'application/vnd.rar',
                        ])
                        ->live()
                        ->afterStateUpdated(function ($state, $set) use ($uploadService) {
                            if (! empty($state)) {
                                try {
                                    $uploadService->enqueueUpload($state);
                                    $set('file', null);

                                    Notification::make()
                                        ->title('Upload queued')
                                        ->body('File is being processed in the background')
                                        ->success()
                                        ->send();
                                } catch (\Exception $e) {
                                    Notification::make()
                                        ->title('Error queuing file')
                                        ->body($e->getMessage())
                                        ->danger()
                                        ->send();
                                }
                            }
                        }),
                ])->columnSpan(12),

            // Media Gallery section
            Section::make('Media Gallery')
                ->schema([
                    Forms\Components\ViewField::make('gallery')
                        ->view('components.media-gallery')
                        ->viewData([
                            'perPage' => $this->per_page,
                            'sort' => $this->sort,
                            'search' => $this->search,
                            'tags' => $this->tags,
                            'page' => $this->page,
                        ]),
                ])->columnSpan(12)->compact(true),
        ])->statePath('data')->columns(12);
    }

    /** The star of a tag in the gallery's tag row; favorites are the same for everyone. */
    public function setTagFavorite(int $id, bool $favorite): void
    {
        Tag::query()->whereKey($id)->update(['is_favorite' => $favorite]);
    }
}
