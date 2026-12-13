<x-filament-panels::page>
    @php
        $previous = $this->previousItem();
        $next = $this->nextItem();
    @endphp
    {{-- Album navigation styles. Scoped CSS rather than Tailwind utilities:
         the panel pages only carry Filament's prebuilt stylesheet. --}}
    <style>
        .mgd-page-nav { display: flex; align-items: center; gap: 0.5rem; }
        .mgd-page-nav a, .mgd-page-nav span[aria-disabled] {
            width: 2.25rem; height: 2.25rem; border-radius: 9999px;
            display: flex; align-items: center; justify-content: center;
            background: rgba(128, 128, 128, 0.2);
        }
        .mgd-page-nav a:hover { background: rgba(128, 128, 128, 0.4); }
        .mgd-page-nav span[aria-disabled] { opacity: 0.3; }
        .mgd-page-filmstrip {
            display: flex; gap: 0.25rem; overflow-x: auto; padding: 0.5rem;
            border: 1px solid rgba(128, 128, 128, 0.25); border-top: 0;
        }
        .mgd-page-filmstrip a {
            position: relative; flex: none; width: 56px; height: 56px;
            border-radius: 0.25rem; overflow: hidden; opacity: 0.6;
            background: rgba(128, 128, 128, 0.35); outline-offset: -2px;
        }
        .mgd-page-filmstrip a:hover { opacity: 1; }
        .mgd-page-filmstrip a[aria-current] { opacity: 1; outline: 2px solid rgb(var(--primary-500, 59 130 246)); }
        .mgd-page-filmstrip img { width: 100%; height: 100%; object-fit: cover; }
        .mgd-page-filmstrip-play {
            position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
            color: #fff; font-size: 0.75rem; background: rgba(0, 0, 0, 0.3);
        }
    </style>
    <div class="flex flex-col" style="height: calc(100vh - 200px);"
        x-data
        {{-- ← and → step through the album, except while the video or a
             form field has focus (the arrows seek or move the cursor). --}}
        @keydown.arrow-left.window="if (!$event.target.closest('video, input, textarea, select, [contenteditable]') && $refs.previous) window.location = $refs.previous.href"
        @keydown.arrow-right.window="if (!$event.target.closest('video, input, textarea, select, [contenteditable]') && $refs.next) window.location = $refs.next.href">
        <!-- Header: album navigation (in an album) and the download button -->
        <div class="flex items-center justify-between gap-4 p-4 bg-white dark:bg-gray-900 rounded-t-xl border border-gray-200 dark:border-gray-700">
            <div class="mgd-page-nav">
                @if($this->albumItems()->isNotEmpty())
                    @if($previous)
                        <a rel="prev" href="{{ \App\Filament\Pages\MediaViewer::getUrl(['record' => $previous->id]) }}" x-ref="previous" title="Previous (←)">
                            <x-heroicon-m-chevron-left class="w-5 h-5" />
                        </a>
                    @else
                        <span aria-disabled="true"><x-heroicon-m-chevron-left class="w-5 h-5" /></span>
                    @endif
                    <span class="text-sm text-gray-500 dark:text-gray-400">{{ $this->albumCounter() }}</span>
                    @if($next)
                        <a rel="next" href="{{ \App\Filament\Pages\MediaViewer::getUrl(['record' => $next->id]) }}" x-ref="next" title="Next (→)">
                            <x-heroicon-m-chevron-right class="w-5 h-5" />
                        </a>
                    @else
                        <span aria-disabled="true"><x-heroicon-m-chevron-right class="w-5 h-5" /></span>
                    @endif
                @endif
            </div>
            <x-filament::button
                tag="a"
                href="{{ $this->media->url }}"
                download="{{ $this->media->file_name }}"
                icon="heroicon-m-arrow-down-tray"
                size="sm">
                Download
            </x-filament::button>
        </div>

        <!-- Media Content -->
        <div class="flex-1 flex items-center justify-center p-4 bg-gray-100 dark:bg-gray-800 overflow-auto">
            @if(Str::contains($this->media->mime_type, 'video'))
            <video
                controls
                class="max-w-full max-h-full rounded-lg shadow-xl"
                style="max-height: calc(100vh - 350px);">
                <source src="{{ $this->media->url }}" type="{{ $this->media->mime_type }}">
                Your browser does not support video playback.
            </video>
            @elseif(Str::contains($this->media->mime_type, 'audio'))
            <div class="flex flex-col items-center gap-6">
                <div class="w-48 h-48 flex items-center justify-center bg-gradient-to-br from-blue-500 to-blue-700 rounded-2xl shadow-xl">
                    <x-heroicon-s-musical-note class="w-24 h-24 text-white opacity-80" />
                </div>
                <audio controls class="w-full max-w-md">
                    <source src="{{ $this->media->url }}" type="{{ $this->media->mime_type }}">
                    Your browser does not support audio playback.
                </audio>
            </div>
            @elseif(Str::contains($this->media->mime_type, 'image'))
            <img
                src="{{ $this->media->url }}"
                alt="{{ $this->media->name }}"
                class="max-w-full max-h-full object-contain rounded-lg shadow-xl"
                style="max-height: calc(100vh - 350px);">
            @elseif(Str::contains($this->media->mime_type, 'pdf'))
            <iframe
                src="{{ $this->media->url }}"
                class="w-full h-full rounded-lg bg-white"
                style="min-height: calc(100vh - 350px);">
            </iframe>
            @else
            <div class="text-center">
                <div class="w-32 h-32 mx-auto mb-4 flex items-center justify-center bg-gray-200 dark:bg-gray-700 rounded-2xl">
                    <x-heroicon-s-document class="w-16 h-16 text-gray-400" />
                </div>
                <p class="text-gray-500 dark:text-gray-400 mb-4">This file type cannot be previewed in the browser.</p>
                <x-filament::button
                    tag="a"
                    href="{{ $this->media->url }}"
                    download="{{ $this->media->file_name }}"
                    icon="heroicon-m-arrow-down-tray">
                    Download File
                </x-filament::button>
            </div>
            @endif
        </div>

        @if($this->albumItems()->isNotEmpty())
        <!-- Album filmstrip: every item, this one outlined -->
        <nav class="mgd-page-filmstrip bg-white dark:bg-gray-900" aria-label="Album items">
            @foreach($this->albumItems() as $item)
                {{-- A video without a thumbnail stays a gray square, as in the
                     gallery's viewer. --}}
                <a {!! $item->id === $this->media->id ? 'aria-current="true" ' : '' !!}data-testid="viewer-filmstrip-item" href="{{ \App\Filament\Pages\MediaViewer::getUrl(['record' => $item->id]) }}" title="{{ $item->name }}">
                    @if($item->thumbnail_url || Str::contains($item->mime_type, 'image'))
                        <img src="{{ $item->thumbnail_url ?: $item->url }}" alt="" loading="lazy">
                    @endif
                    @if(Str::contains($item->mime_type, 'video'))
                        <span class="mgd-page-filmstrip-play">▶</span>
                    @endif
                </a>
            @endforeach
        </nav>
        @endif

        <!-- Footer with file info -->
        <div class="p-3 bg-white dark:bg-gray-900 rounded-b-xl border border-t-0 border-gray-200 dark:border-gray-700">
            <div class="flex flex-wrap items-center justify-center gap-4 text-sm text-gray-500 dark:text-gray-400">
                <span class="flex items-center gap-1">
                    <x-heroicon-m-document class="w-4 h-4" />
                    {{ $this->media->mime_type }}
                </span>
                <span class="flex items-center gap-1">
                    <x-heroicon-m-circle-stack class="w-4 h-4" />
                    {{ number_format($this->media->size / 1024 / 1024, 2) }} MB
                </span>
                <span class="flex items-center gap-1">
                    <x-heroicon-m-calendar class="w-4 h-4" />
                    {{ $this->media->created_at->format('M d, Y g:i A') }}
                </span>
                @if($this->media->source)
                <a href="{{ $this->media->source }}" target="_blank" class="flex items-center gap-1 text-primary-500 hover:text-primary-400">
                    <x-heroicon-m-link class="w-4 h-4" />
                    Source
                </a>
                @endif
            </div>
        </div>
    </div>
</x-filament-panels::page>