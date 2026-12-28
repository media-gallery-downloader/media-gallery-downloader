@php
use Illuminate\Support\Js;

$sortOptions = [
'newest' => 'Newest First',
'oldest' => 'Oldest First',
'name_asc' => 'Name (A-Z)',
'name_desc' => 'Name (Z-A)',
'size_asc' => 'Size (Smallest)',
'size_desc' => 'Size (Largest)',
];

$sort = $sort ?? request()->query('sort', 'newest');
$perPage = $perPage ?? request()->query('per_page', 20);
$search = $search ?? request()->query('search', '');
$tags = array_values(array_filter((array) ($tags ?? request()->query('tags', []))));
// Page comes from the component (#[Url] $page) so it survives Livewire updates;
// fall back to the request only on a non-Livewire render.
$page = (int) ($page ?? request()->query('page', 1));

// Tags for the filter bar + URL helpers that preserve the current state.
// Favorites and the tags filtered by are in the row, the others in the
// section below it.
$allTags = \App\Support\GalleryListing::tags($tags);
[$rowTags, $moreTags] = $allTags->partition(fn ($tag) => $tag->is_favorite || in_array($tag->name, $tags, true));
$tagsQs = $tags ? '&' . http_build_query(['tags' => $tags]) : '';
$baseParams = array_filter(['sort' => $sort, 'per_page' => $perPage, 'search' => $search], fn ($v) => $v !== null && $v !== '');
$clearTagsUrl = '?' . http_build_query($baseParams);
$tagToggleUrl = function (string $name) use ($baseParams, $tags) {
    $next = in_array($name, $tags, true)
        ? array_values(array_diff($tags, [$name]))
        : array_values(array_merge($tags, [$name]));

    return '?' . http_build_query($next ? $baseParams + ['tags' => $next] : $baseParams);
};

// Standalone media and albums, as one list. The page is passed explicitly
// instead of read from the request — during a Livewire update the request has
// no ?page, which is what made the gallery snap back to page 1 when the edit
// modal opened.
$media = \App\Support\GalleryListing::paginate($sort, (int) $perPage, (string) $search, $tags, $page);
@endphp

<div class="space-y-4 pt-0 pb-2 px-2 container mx-auto">
    {{-- Scoped layout CSS. The Filament panel loads only its own compiled
         Tailwind (plus the app.js chunk) — resources/css/app.css is never
         injected here, so new utility classes (grid-cols-*, aspect-*, sm:*)
         silently do nothing. This component therefore carries its own
         responsive rules, matching its existing inline-style approach. --}}
    <style>
        .mgd-gallery-grid { display: grid; grid-template-columns: 1fr; gap: 0.75rem; }
        .mgd-card-media { position: relative; aspect-ratio: 16 / 9; }
        .mgd-overlay-title { display: none; }
        .mgd-card-caption { padding: 0.5rem; }
        .mgd-caption-date { max-width: 60%; }
        @media (max-width: 639.98px) {
            .mgd-search-wrap { order: -1; width: 100%; }
            .mgd-search-input { width: 100%; }
            .mgd-card-caption .mgd-menu-btn { color: rgb(107 114 128); }
            .dark .mgd-card-caption .mgd-menu-btn { color: rgb(209 213 219); }
        }
        @media (min-width: 640px) {
            .mgd-gallery-grid { grid-template-columns: repeat(3, 1fr); gap: 0.5rem; }
            .mgd-card-media { aspect-ratio: 1 / 1; }
            .mgd-overlay-title { display: block; }
            .mgd-caption-title { display: none; }
            .mgd-search-input { width: 16rem; }
            /* caption becomes the translucent bottom overlay (original look) */
            .mgd-card-caption {
                position: absolute; left: 0; right: 0; bottom: 0; z-index: 15;
                background: black; opacity: 0.8; color: #fff; padding: 0.25rem;
            }
            .mgd-card-caption .mgd-caption-date { color: #fff; }
        }
        @media (min-width: 1024px) {
            .mgd-gallery-grid { grid-template-columns: repeat(5, 1fr); }
        }
        /* Album item counts, top right (under the title bar from sm up) */
        .mgd-album-badge {
            position: absolute; top: 0.375rem; right: 0.375rem; z-index: 16;
            padding: 0.125rem 0.375rem; border-radius: 0.375rem;
            background: rgba(0, 0, 0, 0.75); color: #fff;
            font-size: 0.75rem; line-height: 1rem; white-space: nowrap;
        }
        @media (min-width: 640px) {
            .mgd-album-badge { top: 1.875rem; }
        }
        /* The tag row: chips (tag-chip.blade.php), and the section with all
           tags, which also shows the stars. */
        .mgd-tag { display: inline-flex; align-items: stretch; max-width: 100%; overflow: hidden; }
        .mgd-tag:not(.mgd-tag-active):hover { background: rgb(var(--gray-200)); }
        .dark .mgd-tag:not(.mgd-tag-active):hover { background: rgb(var(--gray-600)); }
        .mgd-tag-link { display: flex; align-items: center; min-width: 0; padding: 0.125rem 0.5rem; overflow-wrap: anywhere; }
        .mgd-tag-star { display: flex; align-items: center; justify-content: center; flex: none; min-width: 1.75rem; min-height: 1.5rem; }
        .mgd-tag-star[aria-pressed="true"] { color: rgb(var(--primary-600)); }
        .dark .mgd-tag-star[aria-pressed="true"] { color: rgb(var(--primary-400)); }
        .mgd-tag-active .mgd-tag-star[aria-pressed] { color: inherit; }
        .mgd-tag-link:focus-visible, .mgd-tag-star:focus-visible { outline: 2px solid currentColor; outline-offset: -2px; border-radius: 9999px; }
        .mgd-more-tags { padding-top: 0.5rem; }
        .mgd-tags-toggle { display: inline-flex; align-items: center; }
        .mgd-tags:not(.mgd-tags-open) :is(.mgd-tag-star, .mgd-more-tags, .mgd-tags-fewer),
        .mgd-tags-open .mgd-tags-all { display: none; }
        @media (max-width: 639.98px), (pointer: coarse) {
            .mgd-tag-link, .mgd-tag-star, .mgd-tags-toggle { min-height: 2.25rem; }
            .mgd-tag-link { padding-inline: 0.75rem; }
            .mgd-tag-star { min-width: 2.5rem; }
        }
    </style>
    <!-- Controls Section -->
    <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 p-2 rounded-lg shadow bg-white dark:bg-gray-800 z-10">
        <div class="flex items-center gap-2">
            <span class="text-xs font-medium text-gray-700 dark:text-gray-200">Sort by:</span>
            <select
                x-data="{}"
                x-on:change="window.location = `?sort=${$event.target.value}&per_page={{ $perPage }}&search={{ urlencode($search ?? '') }}{!! $tagsQs !!}`"
                class="text-xs text-black dark:text-white rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                @foreach($sortOptions as $value => $label)
                <option value="{{ $value }}" {{ $sort === $value ? 'selected' : '' }}>
                    {{ $label }}
                </option>
                @endforeach
            </select>

            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 ml-2">Show:</span>
            <select
                x-data="{}"
                x-on:change="window.location = `?sort={{ $sort }}&per_page=${$event.target.value}&search={{ urlencode($search ?? '') }}{!! $tagsQs !!}`"
                class="text-xs text-black dark:text-white rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                @foreach([10, 20, 50, 100] as $value)
                <option value="{{ $value }}" {{ $perPage == $value ? 'selected' : '' }}>
                    {{ $value }}
                </option>
                @endforeach
            </select>
        </div>

        {{-- Search: full-width and first on phones, right-aligned fixed width on sm+. --}}
        <div class="flex items-center gap-2 mgd-search-wrap">
            <input
                type="search"
                placeholder="Search media..."
                value="{{ $search }}"
                x-data="{}"
                x-on:keydown.enter.prevent="window.location = `?search=${encodeURIComponent($event.target.value)}&sort={{ $sort }}&per_page={{ $perPage }}{!! $tagsQs !!}`"
                class="text-xs text-black dark:text-white rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 shadow-sm focus:border-primary-500 focus:ring-primary-500 mgd-search-input"
            >
            @if(!empty($search))
            <a href="?sort={{ $sort }}&per_page={{ $perPage }}{!! $tagsQs !!}" class="text-xs text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                <x-heroicon-m-x-mark class="w-4 h-4" />
            </a>
            @endif
        </div>
    </div>

    <!-- Tag filter bar: favorites in the row, the other tags in the section
         the button opens. The browser remembers whether it is open. -->
    @if($allTags->isNotEmpty())
    <div data-tag-row class="mgd-tags px-1"
        x-data="{ open: $persist(false).as('mgd-tags-open') }"
        x-bind:class="{ 'mgd-tags-open': open }">
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-xs font-medium text-gray-700 dark:text-gray-200 mr-1">Tags:</span>
            @foreach($rowTags as $tag)
            <x-tag-chip :tag="$tag" :url="$tagToggleUrl($tag->name)" :active="in_array($tag->name, $tags, true)" />
            @endforeach
            @if(!empty($tags))
            <a href="{{ $clearTagsUrl }}" class="mgd-tags-toggle text-xs px-2 py-0.5 text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200 underline">
                Clear
            </a>
            @endif
            <button type="button" aria-controls="mgd-more-tags" aria-expanded="false"
                x-bind:aria-expanded="open.toString()"
                x-on:click="open = ! open"
                class="mgd-tags-toggle text-xs px-2 py-0.5 text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200 underline">
                <span class="mgd-tags-all">Show all tags ({{ $allTags->count() }})</span>
                <span class="mgd-tags-fewer">Show fewer</span>
            </button>
        </div>
        <div id="mgd-more-tags" class="mgd-more-tags">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach($moreTags as $tag)
                <x-tag-chip :tag="$tag" :url="$tagToggleUrl($tag->name)" />
                @endforeach
            </div>
        </div>
    </div>
    @endif

    <!-- Gallery grid: 1-column 16:9 feed on phones, 3-across on tablets, 5-across on desktop -->
    <div class="w-full">
        <div class="mgd-gallery-grid">
            @forelse($media as $item)
            @php
                // An album is one tile: its cover, its counts, and a viewer
                // that steps through its items.
                $isAlbum = $item instanceof \App\Models\Album;
                $title = $isAlbum ? $item->title : $item->name;
                if ($isAlbum) {
                    $cover = $item->cover();
                    $coverSrc = $cover?->thumbnail_url ?: ($cover?->isImage() ? $cover->url : null);
                    $badge = '▣ '.($item->isPartial() ? $item->itemCount().'/'.$item->expected_count : $item->itemCount())
                        .($item->videoCount() > 0 ? ' ▶ '.$item->videoCount() : '');
                    // The viewer fetches the items (GET /api/albums/{id}) when
                    // it opens: a tile carries no item list of its own.
                    $preview = ['album' => $item->id, 'title' => $item->title, 'count' => $item->itemCount(), 'index' => 0];
                } else {
                    $preview = ['id' => $item->id, 'url' => $item->url, 'name' => $item->name, 'type' => $item->mime_type, 'file' => $item->file_name];
                }
            @endphp
            <div
                wire:key="{{ $isAlbum ? 'album-'.$item->id.'-'.$item->itemCount() : 'media-'.$item->id }}-{{ $item->updated_at->timestamp }}"
                class="relative cursor-pointer overflow-hidden rounded-lg shadow bg-white dark:bg-gray-800"
                {{-- A middle click opens the item's page; an album's opens
                     its first item, which steps through the album. --}}
                @if($viewerId = $isAlbum ? $item->cover()?->id : $item->id) data-media-url="/admin/view/{{ $viewerId }}" @endif
                x-data="{ cardMenuOpen: false, overCard: false, overPopup: false }"
                @mouseenter="overCard = true"
                @mouseleave="overCard = false; setTimeout(() => { if (!overCard && !overPopup) cardMenuOpen = false }, 50)"
                x-on:click="$dispatch('open-media-preview', {{ Js::from($preview) }})">
                <!-- Media region: 16:9 feed tile on phones, square from sm up.
                     Title overlay + content are absolutely positioned within it;
                     the date/buttons bar lives AFTER it (caption on phones,
                     bottom overlay on sm+). -->
                <div class="mgd-card-media">
                <!-- Title overlay (sm+ only — phones put the title in the caption bar) -->
                <div class="p-1 mgd-overlay-title" style="position:absolute;top:0;background:black;margin-right:0px;margin-left:0px;width:100%;opacity:0.8;z-index:15;">
                    <div class="group relative flex overflow-hidden max-w-[60%]"
                        x-data="{
                        shouldScroll: false,
                        init() {
                            this.checkOverflow();
                            window.addEventListener('resize', () => this.checkOverflow());
                        },
                        checkOverflow() {
                            const el = this.$refs.titleText;
                            if (!el) return; // the tile is gone, its resize listener isn't
                            this.shouldScroll = el.scrollWidth > el.clientWidth;
                        }
                    }">
                        <span
                            x-ref="titleText"
                            class="text-xs text-white whitespace-nowrap transition-all duration-1000 ease-in-out"
                            :class="{ 'hover:translate-x-[max(calc(60%-100%),calc(-100%+60px))]': shouldScroll }"
                            title="{{ $title }}">
                            {{ $title }}
                        </span>
                    </div>
                </div>
                <!-- Content container inside your gallery grid item. It is a
                     link for hover-zoom browser extensions: to the full-size
                     file, or to an album's item list, so they show the
                     original rather than enlarge the thumbnail. A click opens
                     the viewer instead (the card's handler), and a middle
                     click the item's page (the script below; for an album,
                     its first item's page). -->
                <a href="{{ $isAlbum ? route('api.albums.show', $item) : $item->url }}"
                    class="absolute inset-0 block bg-gray-200 dark:bg-gray-700"
                    x-on:click.prevent
                    x-on:auxclick.prevent>
                    @if($isAlbum)
                    <!-- Album: the cover (a video item shows its thumbnail) and the item counts -->
                    <div class="absolute inset-0">
                        @if($coverSrc)
                        <img
                            src="{{ $coverSrc }}"
                            alt="{{ $item->title }}"
                            class="w-full h-full object-cover"
                            loading="lazy">
                        @endif
                        @if($cover?->isVideo())
                        <div class="absolute inset-0 flex items-center justify-center bg-black bg-opacity-30">
                            <svg class="w-6 h-6 text-white opacity-70" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"></path>
                            </svg>
                        </div>
                        @endif
                        <span class="mgd-album-badge" title="Album: {{ $item->itemCount() }} of {{ max($item->expected_count, $item->itemCount()) }} items saved">{{ $badge }}</span>
                    </div>

                    @elseif(Str::contains($item->mime_type, 'video'))
                    <!-- Video thumbnail with hover-to-play -->
                    <div class="absolute inset-0"
                        x-data="{
                            isHovering: false,
                            hasThumbnail: {{ $item->thumbnail_path ? 'true' : 'false' }},
                            videoSrc: '{{ $item->url }}',
                            stopPreview() {
                                if (!this.isHovering) return;
                                this.isHovering = false;
                                this.$refs.videoElement.pause();
                                {{-- Release the media resource: pause() alone leaves the
                                     stream attached, and each hovered card then holds one
                                     of the browser's ~6 per-origin connections open. With
                                     enough hovered cards the preview-modal's own video
                                     request queues forever (endless spinner until a page
                                     refresh aborts everything). removeAttribute+load() is
                                     the spec'd way to abort the fetch and free the slot. --}}
                                this.$refs.videoElement.removeAttribute('src');
                                this.$refs.videoElement.load();
                            },
                            {{-- An update that adds a tile moves the others in the
                                 page, or removes the last. The browser then sends no
                                 mouseleave to the one under the pointer. Alpine calls
                                 destroy() on a removed tile, and on most moved ones;
                                 mouseover.window below catches the rest. --}}
                            destroy() { this.stopPreview(); }
                        }"
                        @mouseenter="
                            if (!window.matchMedia('(hover: hover)').matches) return; // touch: no preview, save bandwidth
                            isHovering = true;
                            if ($refs.videoElement.src !== videoSrc) {
                                $refs.videoElement.src = videoSrc;
                                $refs.videoElement.load();
                            }
                            $refs.videoElement.currentTime = 0;
                            $refs.videoElement.play().catch(e => console.log('Could not play video:', e))
                        "
                        @mouseleave="stopPreview()"
                        @mouseover.window="if (!$el.contains($event.target)) stopPreview()"
                        @click="$dispatch('open-media-preview', {
                            url: '{{ $item->url }}',
                            name: {{ Js::from($item->name) }},
                            type: '{{ $item->mime_type }}'
                        })">

                        @if($item->thumbnail_url)
                        <!-- Static thumbnail -->
                        <img
                            src="{{ $item->thumbnail_url }}"
                            alt="{{ $item->name }}"
                            class="w-full h-full object-cover"
                            x-show="!isHovering"
                            loading="lazy">
                        @else
                        {{-- No thumbnail: leave the gray region — an <img> can't
                             decode a video, so pointing it at the file just made
                             every pageview download the video for a broken icon. --}}
                        @endif

                        <!-- Video preview on hover -->
                        <video
                            x-ref="videoElement"
                            class="w-full h-full object-cover"
                            x-show="isHovering"
                            muted
                            loop
                            preload="none">
                        </video>

                        <!-- Play button overlay -->
                        <div class="absolute inset-0 flex items-center justify-center bg-black bg-opacity-30 transition-opacity duration-300"
                            x-show="!isHovering">
                            <svg class="w-6 h-6 text-white opacity-70" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"></path>
                            </svg>
                        </div>
                    </div>

                    @elseif(Str::contains($item->mime_type, 'image'))
                    <!-- Image thumbnail with GIF hover animation -->
                    <div class="absolute inset-0"
                        x-data="{
                            isHovering: false,
                            isGif: {{ pathinfo($item->file_name, PATHINFO_EXTENSION) === 'gif' ? 'true' : 'false' }},
                            hasThumbnail: {{ $item->thumbnail_path ? 'true' : 'false' }}
                        }"
                        @mouseenter="isHovering = true"
                        @mouseleave="isHovering = false"
                        @mouseover.window="if (!$el.contains($event.target)) isHovering = false"
                        @click="$dispatch('open-media-preview', {
                            url: '{{ $item->url }}',
                            name: {{ Js::from($item->name) }},
                            type: '{{ $item->mime_type }}'
                        })">

                        @if(pathinfo($item->file_name, PATHINFO_EXTENSION) === 'gif')
                        <!-- Static thumbnail for GIF -->
                        <img
                            src="{{ $item->thumbnail_url ?: $item->url }}"
                            alt="{{ $item->name }}"
                            class="w-full h-full object-cover"
                            x-show="!isHovering"
                            loading="lazy">

                        <!-- Animated GIF on hover -->
                        <img
                            src="{{ $item->url }}"
                            alt="{{ $item->name }}"
                            class="w-full h-full object-cover"
                            x-show="isHovering"
                            loading="lazy">

                        <!-- Play button overlay for GIF (matches video style) -->
                        <div class="absolute inset-0 flex items-center justify-center bg-black bg-opacity-30 transition-opacity duration-300"
                            x-show="!isHovering">
                            <svg class="w-6 h-6 text-white opacity-70" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"></path>
                            </svg>
                        </div>
                        @else
                        <!-- Regular static image (its thumbnail, once made) -->
                        <img
                            src="{{ $item->thumbnail_url ?: $item->url }}"
                            alt="{{ $item->name }}"
                            class="w-full h-full object-cover"
                            loading="lazy">
                        @endif
                    </div>

                    @elseif(Str::contains($item->mime_type, 'audio'))
                    <!-- Audio thumbnail -->
                    <div class="absolute inset-0 flex items-center justify-center bg-gradient-to-br from-blue-500 to-purple-600"
                        @click="$dispatch('open-media-preview', {
                            url: '{{ $item->url }}',
                            name: {{ Js::from($item->name) }},
                            type: '{{ $item->mime_type }}'
                        })">
                        <svg class="w-16 h-16 text-white opacity-80" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M18 3a1 1 0 00-1.196-.98l-10 2A1 1 0 006 5v9.114A4.369 4.369 0 005 14c-1.657 0-3 .895-3 2s1.343 2 3 2 3-.895 3-2V7.82l8-1.6v5.894A4.37 4.37 0 0015 12c-1.657 0-3 .895-3 2s1.343 2 3 2 3-.895 3-2V3z"></path>
                        </svg>
                        <div class="absolute bottom-2 left-0 right-0 text-center">
                            <span class="text-xs text-white font-medium px-2 py-1 bg-black bg-opacity-50 rounded-full">
                                {{ Str::limit($item->name, 15) }}
                            </span>
                        </div>
                    </div>

                    @elseif(Str::contains($item->mime_type, 'pdf'))
                    <!-- PDF Document thumbnail -->
                    <div class="absolute inset-0 flex flex-col items-center justify-center bg-gradient-to-br from-red-500 to-red-700"
                        @click="$dispatch('open-media-preview', {
                            url: '{{ $item->url }}',
                            name: {{ Js::from($item->name) }},
                            type: '{{ $item->mime_type }}'
                        })">
                        <svg class="w-16 h-16 text-white opacity-80" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 100-2H7z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-xs text-white font-medium mt-2 px-2 py-1 bg-black bg-opacity-50 rounded-full">PDF</span>
                    </div>

                    @elseif(Str::contains($item->mime_type, ['word', 'document', 'msword', 'officedocument.wordprocessingml']))
                    <!-- Word Document thumbnail -->
                    <div class="absolute inset-0 flex flex-col items-center justify-center bg-gradient-to-br from-blue-600 to-blue-800">
                        <svg class="w-16 h-16 text-white opacity-80" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 100-2H7z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-xs text-white font-medium mt-2 px-2 py-1 bg-black bg-opacity-50 rounded-full">DOC</span>
                    </div>

                    @elseif(Str::contains($item->mime_type, ['excel', 'spreadsheet', 'sheet', 'officedocument.spreadsheetml']))
                    <!-- Excel Document thumbnail -->
                    <div class="absolute inset-0 flex flex-col items-center justify-center bg-gradient-to-br from-green-600 to-green-800">
                        <svg class="w-16 h-16 text-white opacity-80" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M5 4a3 3 0 00-3 3v6a3 3 0 003 3h10a3 3 0 003-3V7a3 3 0 00-3-3H5zm-1 9v-1h5v2H5a1 1 0 01-1-1zm7 1h4a1 1 0 001-1v-1h-5v2zm0-4h5V8h-5v2zM9 8H4v2h5V8z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-xs text-white font-medium mt-2 px-2 py-1 bg-black bg-opacity-50 rounded-full">XLS</span>
                    </div>

                    @else
                    <!-- Generic File thumbnail for other types -->
                    <div class="absolute inset-0 flex flex-col items-center justify-center bg-gradient-to-br from-gray-500 to-gray-700">
                        <svg class="w-16 h-16 text-white opacity-80" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4z" clip-rule="evenodd"></path>
                        </svg>
                        <span class="text-xs text-white font-medium mt-2 px-2 py-1 bg-black bg-opacity-50 rounded-full">
                            {{ Str::upper(pathinfo($item->file_name, PATHINFO_EXTENSION)) ?: 'FILE' }}
                        </span>
                    </div>
                    @endif
                </a>
                </div>

                <!-- Caption bar: static under the thumbnail on phones; the
                     translucent bottom overlay from sm up (the original look). -->
                <div class="mgd-card-caption">
                    <div class="mgd-caption-title text-sm font-medium text-gray-900 dark:text-white truncate mb-1" title="{{ $title }}">{{ $title }}</div>
                    <div class="flex justify-between items-center">
                        <span class="text-xs text-gray-500 dark:text-gray-400 truncate mgd-caption-date">{{ $item->created_at->toDayDateTimeString() }}</span>
                        {{-- Buttons and the box around the second one are flex, so
                             that no line height pushes one icon lower. --}}
                        <div class="flex items-center space-x-1">
                            <button
                                type="button"
                                wire:click.stop="mountAction('{{ $isAlbum ? 'editAlbumInfo' : 'editMediaInfo' }}', { id: {{ $item->id }} })"
                                @click.stop
                                title="{{ $isAlbum ? 'Edit album title, source & tags' : 'Edit title, source & tags' }}"
                                class="flex text-blue-400 hover:text-blue-300">
                                <x-heroicon-m-information-circle class="w-5 h-5" />
                            </button>
                            <!-- Hamburger menu -->
                            <div class="relative flex" x-data="{
                                menuPosition: { top: 0, left: 0 },
                                updatePosition() {
                                    const rect = this.$refs.menuBtn.getBoundingClientRect();
                                    this.menuPosition = {
                                        top: rect.top - 8,
                                        left: rect.right - 144
                                    };
                                }
                            }" @click.stop>
                                <button
                                    type="button"
                                    x-ref="menuBtn"
                                    @click.prevent="updatePosition(); cardMenuOpen = !cardMenuOpen"
                                    title="Menu"
                                    class="flex text-gray-300 hover:text-white mgd-menu-btn">
                                    <x-heroicon-m-bars-3 class="w-5 h-5" />
                                </button>
                                <template x-teleport="body">
                                    <div
                                        x-show="cardMenuOpen"
                                        x-transition:enter="transition ease-out duration-100"
                                        x-transition:enter-start="transform opacity-0 scale-95"
                                        x-transition:enter-end="transform opacity-100 scale-100"
                                        x-transition:leave="transition ease-in duration-75"
                                        x-transition:leave-start="transform opacity-100 scale-100"
                                        x-transition:leave-end="transform opacity-0 scale-95"
                                        @mouseenter="overPopup = true"
                                        @mouseleave="overPopup = false; setTimeout(() => { if (!overCard && !overPopup) cardMenuOpen = false }, 50)"
                                        class="fixed w-36 rounded-md shadow-lg z-[9999]"
                                        :style="'top: ' + menuPosition.top + 'px; left: ' + menuPosition.left + 'px; transform: translateY(-100%); background-color: #2d2d2d; border: 1px solid #000000;'">
                                        <div class="py-1">
                                            @unless($isAlbum)
                                            <button
                                                type="button"
                                                @click.stop.prevent="
                                                    cardMenuOpen = false;
                                                    const link = document.createElement('a');
                                                    link.href = {{ Js::from($item->url) }};
                                                    link.download = {{ Js::from($item->file_name) }};
                                                    link.style.display = 'none';
                                                    document.body.appendChild(link);
                                                    link.click();
                                                    document.body.removeChild(link);
                                                "
                                                class="flex items-center gap-2 w-full px-3 py-2 text-sm focus:outline-none text-left"
                                                style="color: #e5e7eb;"
                                                onmouseover="this.style.backgroundColor='#404040'; this.style.color='#ffffff';"
                                                onmouseout="this.style.backgroundColor='transparent'; this.style.color='#e5e7eb';">
                                                <x-heroicon-m-arrow-down-tray class="w-4 h-4" />
                                                Download
                                            </button>
                                            @endunless
                                            <button
                                                type="button"
                                                @click.prevent="cardMenuOpen = false; $dispatch('open-delete-modal', {
                                                    id: {{ $item->id }},
                                                    name: {{ Js::from($title) }},
                                                    kind: '{{ $isAlbum ? 'album' : 'media' }}'
                                                })"
                                                class="flex items-center gap-2 w-full px-3 py-2 text-sm focus:outline-none"
                                                style="color: #f87171;"
                                                onmouseover="this.style.backgroundColor='#404040'; this.style.color='#fca5a5';"
                                                onmouseout="this.style.backgroundColor='transparent'; this.style.color='#f87171';">
                                                <x-heroicon-m-trash class="w-4 h-4" />
                                                Delete
                                            </button>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            @empty
            <div class="w-full p-4 text-center">
                <p class="text-gray-500 dark:text-gray-400">No media files found</p>
            </div>
            @endforelse
        </div>
    </div>

    <!-- Pagination Links -->
    <div class="mt-6 flex justify-between items-center">
        <div class="text-sm text-gray-500 dark:text-gray-400">
            Showing {{ $media->firstItem() ?? 0 }} to {{ $media->lastItem() ?? 0 }} of {{ $media->total() }} results
        </div>
        <div>
            {{-- withPath('') makes the page links relative (?page=N&…) so the browser
                 resolves them against the address bar. Without it the paginator bakes in
                 the current request path, which during a Livewire render is the POST-only
                 /livewire/update endpoint — a GET there returned 405. --}}
            {{ $media->withPath('')->appends(array_filter(['sort' => $sort, 'per_page' => $perPage, 'search' => $search, 'tags' => $tags], fn ($v) => $v !== null && $v !== '' && $v !== []))->onEachSide(1)->links('vendor.pagination.tailwind-no-info') }}
        </div>
    </div>
</div>

<!-- Modal Components -->
<x-modals.media-preview />
<x-modals.delete-confirmation />

<script>
    // Prevent auto-scroll on middle mouse button down
    document.addEventListener('mousedown', function(e) {
        if (e.button === 1) { // Middle click
            const mediaItem = e.target.closest('[data-media-url]');
            if (mediaItem) {
                e.preventDefault();
            }
        }
    }, true);

    // Open media viewer on middle mouse button up (attempts background tab)
    document.addEventListener('mouseup', function(e) {
        if (e.button === 1) { // Middle click
            const mediaItem = e.target.closest('[data-media-url]');
            if (mediaItem) {
                e.preventDefault();
                e.stopPropagation();

                // Create a temporary link and simulate middle-click on it
                // This leverages the browser's native middle-click behavior which opens in background
                const link = document.createElement('a');
                link.href = mediaItem.dataset.mediaUrl;
                link.target = '_blank';
                link.rel = 'noopener';
                link.style.display = 'none';
                document.body.appendChild(link);

                // Dispatch a middle-click event on the link
                const clickEvent = new MouseEvent('click', {
                    button: 1,
                    ctrlKey: true, // Ctrl+click typically opens in background
                    bubbles: true,
                    cancelable: true,
                    view: window
                });
                link.dispatchEvent(clickEvent);

                // Fallback: also try regular click with ctrl
                link.click();

                document.body.removeChild(link);
            }
        }
    }, true);
</script>
