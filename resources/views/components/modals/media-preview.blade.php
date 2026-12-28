{{-- Album viewer styles. Scoped CSS rather than Tailwind utilities: the panel
     pages only carry Filament's prebuilt stylesheet, which lacks most of these. --}}
<style>
    .mgd-viewer-nav {
        position: absolute; top: 50%; transform: translateY(-50%); z-index: 20;
        width: 2.5rem; height: 2.5rem; border-radius: 9999px;
        display: flex; align-items: center; justify-content: center;
        background: rgba(0, 0, 0, 0.55); color: #fff;
    }
    .mgd-viewer-nav:hover { background: rgba(0, 0, 0, 0.75); }
    .mgd-viewer-nav:disabled { opacity: 0.25; cursor: default; }
    .mgd-viewer-nav.prev { left: 0.5rem; }
    .mgd-viewer-nav.next { right: 0.5rem; }
    .mgd-filmstrip {
        display: flex; gap: 0.25rem; overflow-x: auto; padding: 0.5rem;
        border-top: 1px solid rgba(128, 128, 128, 0.25);
    }
    .mgd-filmstrip-item {
        position: relative; flex: none; width: 48px; height: 48px;
        border-radius: 0.25rem; overflow: hidden; opacity: 0.6;
        background: rgba(128, 128, 128, 0.35); outline-offset: -2px;
    }
    .mgd-filmstrip-item:hover { opacity: 1; }
    .mgd-filmstrip-item[aria-current] { opacity: 1; outline: 2px solid rgb(var(--primary-500, 59 130 246)); }
    .mgd-filmstrip-item img { width: 100%; height: 100%; object-fit: cover; }
    .mgd-filmstrip-play {
        position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
        color: #fff; font-size: 0.75rem; background: rgba(0, 0, 0, 0.3);
    }
    /* The edit dialog opens on top of the viewer, not behind it. */
    .fi-modal .fixed.inset-0.z-40 { z-index: 60; }
    /* Info and menu in the player's control bar, left of the gear. */
    .mgd-player-actions { position: relative; display: flex; align-items: center; }
    .mgd-player-menu {
        position: absolute; right: 0; bottom: calc(100% + 1.25rem); z-index: 30; min-width: 9rem;
        padding: 0.25rem 0; border-radius: 0.375rem; border: 1px solid #000; background: #2d2d2d;
    }
    /* Above the seek bar, whose touch area reaches over the menu. */
    .vds-controls-group:has(.mgd-player-menu:not([hidden])) { z-index: 20; }
    .mgd-player-menu.below { bottom: auto; top: calc(100% + 0.5rem); }
    .mgd-player-menu[hidden] { display: none; }
    .mgd-player-menu button {
        display: flex; align-items: center; gap: 0.5rem; width: 100%; padding: 0.5rem 0.75rem;
        font-size: 0.875rem; line-height: 1.25rem; white-space: nowrap; color: #e5e7eb; pointer-events: auto;
    }
    .mgd-player-menu button:hover, .mgd-player-menu button:focus-visible { background: #404040; color: #fff; }
    .mgd-player-menu button.danger { color: #f87171; }
    .mgd-player-menu svg { width: 1rem; height: 1rem; flex: none; }
    .mgd-viewer-info {
        position: absolute; top: 0.5rem; right: 0.5rem; z-index: 25; max-width: 18rem;
        padding: 0.5rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; line-height: 1.25rem;
        background: rgba(0, 0, 0, 0.8); color: #fff; word-break: break-word;
    }
</style>
<div
    x-data="{
        open: false,
        mediaUrl: '',
        mediaName: '',
        mediaType: '',
        isVideo: false,
        isAudio: false,
        isImage: false,
        isPdf: false,
        isOther: false,
        isFullscreen: false,
        fullscreenListening: false,
        // Album mode: the album's items and the one on screen. An album tile
        // only names its album ({album, title, count, index}); the items are
        // fetched when it opens. A payload without one leaves this empty and
        // the modal works as before.
        items: [],
        index: 0,
        albumTitle: '',
        albumRequest: null,
        albumStatus: '',
        infoOpen: false,
        touchX: null,
        touchY: null,
        // What the player's info and menu buttons act on, as on the tile: the
        // item, or the album it was opened from.
        target: null,
        fileName: '',
        openPreview(detail) {
            this.target = detail.album
                ? { kind: 'album', id: detail.album, name: detail.title ?? '' }
                : (detail.id ? { kind: 'media', id: detail.id, name: detail.name ?? '' } : null);
            this.open = true;
            this.infoOpen = false;
            this.items = Array.isArray(detail.items) ? detail.items : [];
            this.albumTitle = detail.title ?? '';
            this.albumRequest = null;
            this.albumStatus = '';
            if (detail.album) {
                this.openAlbum(detail);
            } else if (this.items.length) {
                this.index = Math.min(Math.max(detail.index ?? 0, 0), this.items.length - 1);
                this.load(this.items[this.index]);
                this.scrollFilmstrip();
            } else {
                this.index = 0;
                this.load(detail);
            }
        },
        openAlbum(detail) {
            const requested = detail.album;
            this.albumRequest = requested;
            this.albumStatus = 'Loading…';
            this.index = 0;
            this.load({ url: '', name: detail.title ?? '', type: '' });
            this.isOther = false;
            fetch(`/api/albums/${requested}`, { headers: { Accept: 'application/json' } })
                .then((response) => response.ok ? response.json() : Promise.reject(response.status))
                .then((album) => {
                    // Closed, or another tile opened, while this was loading.
                    if (!this.open || this.albumRequest !== requested) return;
                    this.items = Array.isArray(album.items) ? album.items : [];
                    if (!this.items.length) {
                        this.albumStatus = 'This album has no items.';
                        return;
                    }
                    this.albumStatus = '';
                    this.index = Math.min(Math.max(detail.index ?? 0, 0), this.items.length - 1);
                    this.load(this.items[this.index]);
                    this.scrollFilmstrip();
                })
                .catch(() => {
                    if (this.albumRequest === requested) this.albumStatus = 'The album could not be loaded.';
                });
        },
        load(entry) {
            this.mediaUrl = entry.url;
            this.mediaName = entry.name;
            this.fileName = entry.file ?? '';
            this.mediaType = entry.type ?? '';
            this.isVideo = this.mediaType.includes('video');
            this.isAudio = this.mediaType.includes('audio');
            this.isImage = this.mediaType.includes('image');
            this.isPdf = this.mediaType.includes('pdf');
            this.isOther = !this.isVideo && !this.isAudio && !this.isImage && !this.isPdf;
            if (this.isVideo) {
                this.loadAndPlayVideo();
                this.setupFullscreenListeners();
                this.$nextTick(() => this.addPlayerActions());
            }
        },
        addPlayerActions() {
            // The layout has no slot for more buttons, and draws itself anew
            // when its size class changes: put them back whenever that happens.
            const player = this.$refs.videoPlayer;
            if (!player) return;
            if (player.mgdActions) return player.mgdActions.update();
            const actions = player.mgdActions = this.$refs.playerActions.content.firstElementChild.cloneNode(true);
            const menu = actions.querySelector('.mgd-player-menu');
            const toggle = actions.querySelector('[data-action=menu]');
            const showMenu = (shown) => {
                const button = toggle.getBoundingClientRect();
                const box = player.getBoundingClientRect();
                menu.classList.toggle('below', button.top - box.top < box.height / 2);
                menu.hidden = !shown;
                toggle.setAttribute('aria-expanded', shown);
            };
            const run = {
                menu: () => showMenu(menu.hidden),
                edit: () => this.editTarget(),
                download: () => this.downloadCurrent(),
                delete: () => this.deleteTarget(),
            };
            actions.addEventListener('click', (event) => {
                const action = event.target.closest('[data-action]')?.dataset.action;
                event.stopPropagation();
                if (!action) return;
                if (action !== 'menu') showMenu(false);
                run[action]();
            });
            // Keys on these buttons press them, and don't also play or pause.
            actions.addEventListener('keydown', (event) => {
                if ([' ', 'Enter'].includes(event.key)) event.stopPropagation();
                if (event.key === 'Escape' && !menu.hidden) {
                    event.stopPropagation();
                    showMenu(false);
                    toggle.focus();
                }
            });
            player.addEventListener('pointerdown', (event) => {
                if (!actions.contains(event.target)) showMenu(false);
            });
            const place = () => {
                const gear = player.querySelector('.vds-settings-menu');
                if (gear && gear.previousElementSibling !== actions) gear.before(actions);
            };
            // The same player shows the next thing that is opened.
            actions.update = () => {
                showMenu(false);
                actions.style.display = this.target ? '' : 'none';
                actions.querySelector('[data-action=delete] span').textContent = this.target?.kind === 'album' ? 'Delete album' : 'Delete';
            };
            new MutationObserver(place).observe(player, { childList: true, subtree: true });
            place();
            actions.update();
        },
        async leaveFullscreen() {
            // The dialogs are on the page, which a fullscreen player covers.
            if (document.fullscreenElement) await document.exitFullscreen().catch(() => {});
        },
        async editTarget() {
            const { kind, id } = this.target;
            this.$refs.videoPlayer?.pause?.();
            await this.leaveFullscreen();
            this.$wire.mountAction(kind === 'album' ? 'editAlbumInfo' : 'editMediaInfo', { id });
        },
        async deleteTarget() {
            const { kind, id, name } = this.target;
            this.$refs.videoPlayer?.pause?.();
            await this.leaveFullscreen();
            this.$dispatch('open-delete-modal', { id, name, kind });
        },
        downloadCurrent() {
            const link = document.createElement('a');
            link.href = this.mediaUrl;
            link.download = this.fileName;
            link.click();
        },
        renamed({ kind, id, name }) {
            if (this.target?.kind !== kind || this.target.id !== id) return;
            this.target.name = name;
            kind === 'album' ? this.albumTitle = name : this.mediaName = name;
        },
        dialogOpen() {
            return !!document.querySelector('.fi-modal-open')
                || (document.querySelector('.mgd-delete-modal')?.getClientRects().length ?? 0) > 0;
        },
        show(i) {
            if (i < 0 || i >= this.items.length || i === this.index) return;
            // Release the current item first (a video stops and drops its
            // connection), then load the next one on the following tick so
            // the player sees an empty source in between.
            this.stopMedia();
            this.index = i;
            const entry = this.items[i];
            this.$nextTick(() => {
                this.load(entry);
                this.scrollFilmstrip();
            });
        },
        next() { this.show(this.index + 1); },
        prev() { this.show(this.index - 1); },
        current() { return this.items[this.index] ?? null; },
        scrollFilmstrip() {
            this.$nextTick(() => {
                this.$refs.filmstrip?.querySelector('[aria-current]')
                    ?.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' });
            });
        },
        stepByKey(event, step) {
            // Arrow keys belong to the player (seeking) or a form field when
            // one of those has focus.
            if (!this.open || this.isFullscreen || this.items.length < 2 || this.dialogOpen()) return;
            if (event.target?.closest?.('media-player, input, textarea, select')) return;
            event.preventDefault();
            step === 1 ? this.next() : this.prev();
        },
        touchStart(event) {
            // One finger, and not on a slider (dragging the video's scrubber
            // is not a swipe).
            if (event.touches.length !== 1 || event.target.closest?.('[role=slider]')) {
                this.touchX = null;
                return;
            }
            this.touchX = event.touches[0].clientX;
            this.touchY = event.touches[0].clientY;
        },
        touchEnd(event) {
            if (this.touchX === null || this.items.length < 2) return;
            const dx = event.changedTouches[0].clientX - this.touchX;
            const dy = event.changedTouches[0].clientY - this.touchY;
            this.touchX = null;
            if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) {
                dx < 0 ? this.next() : this.prev();
            }
        },
        stopMedia() {
            // Detach the source so the player releases the connection. A stalled
            // range request left holding a connection after the modal closes is
            // what made the whole app unresponsive until a hard refresh. Vidstack
            // aborts its in-flight request and tears down as soon as src is
            // cleared; the native <audio> needs an explicit load() to do the same.
            if (this.$refs.videoPlayer) this.$refs.videoPlayer.pause?.();
            if (this.$refs.audioPlayer) this.$refs.audioPlayer.pause();
            this.mediaUrl = '';
            this.$nextTick(() => {
                if (this.$refs.audioPlayer) this.$refs.audioPlayer.load();
            });
        },
        loadAndPlayVideo() {
            // Start playback from the tap that opened the modal. Mobile
            // browsers only allow unmuted play() within the tap's transient
            // activation, so try immediately AND once the player reports
            // can-play (the source loads async). If sound autoplay is still
            // refused, fall back to muted playback rather than sitting paused —
            // the user can unmute from the controls.
            this.$nextTick(() => {
                const player = this.$refs.videoPlayer;
                if (!player || !this.isVideo) return;
                const attempt = () => {
                    if (typeof player.play !== 'function') return;
                    Promise.resolve(player.play()).catch(() => {
                        player.muted = true;
                        Promise.resolve(player.play()).catch(() => {});
                    });
                };
                attempt();
                player.addEventListener('can-play', attempt, { once: true });
            });
        },
        setupFullscreenListeners() {
            // Once per page: stepping through an album's videos would
            // otherwise add another set of listeners for every video shown.
            if (this.fullscreenListening) return;
            this.$nextTick(() => {
                if (this.$refs.videoPlayer && !this.fullscreenListening) {
                    this.fullscreenListening = true;
                    // Listen for fullscreen changes
                    document.addEventListener('fullscreenchange', () => {
                        this.isFullscreen = !!document.fullscreenElement;
                    });
                    document.addEventListener('webkitfullscreenchange', () => {
                        this.isFullscreen = !!document.webkitFullscreenElement;
                    });
                    document.addEventListener('mozfullscreenchange', () => {
                        this.isFullscreen = !!document.mozFullScreenElement;
                    });
                    document.addEventListener('MSFullscreenChange', () => {
                        this.isFullscreen = !!document.msFullscreenElement;
                    });
                }
            });
        }
    }"
    x-on:open-media-preview.window="openPreview($event.detail)"
    x-on:media-renamed.window="renamed($event.detail)"
    x-show="open"
    x-transition.opacity
    x-transition:enter.duration.300ms
    x-transition:leave.duration.200ms
    class="fixed inset-0 z-50 flex items-center justify-center bg-black bg-opacity-75 p-4"
    x-cloak
    {{-- Dismiss on a genuine backdrop click only (@click.self = target is the overlay
         itself). NOT @click.away on the content box: Vidstack portals its settings/speed
         menu to <body> (outside this subtree), so @click.away treated menu clicks as
         "outside" and closed the modal — clicking a playback-speed option just dismissed
         the player. --}}
    @click.self="if (open && !isFullscreen) { stopMedia(); open = false; }"
    {{-- Captured, so that it comes before the dialogs' own handlers: Escape
         closes a dialog first, then the viewer. --}}
    @keydown.escape.window.capture="if (open && !isFullscreen && !dialogOpen() && !$event.target.closest?.('.mgd-player-actions')) { stopMedia(); open = false; }"
    @keydown.arrow-left.window="stepByKey($event, -1)"
    @keydown.arrow-right.window="stepByKey($event, 1)">
    {{-- addPlayerActions() copies this into the player's control bar. --}}
    <template x-ref="playerActions">
        <div class="mgd-player-actions">
            <button type="button" class="vds-button" data-action="edit" title="Edit title, source &amp; tags" aria-label="Edit title, source &amp; tags">
                <x-heroicon-m-information-circle class="vds-icon" />
            </button>
            <button type="button" class="vds-button" data-action="menu" title="Menu" aria-label="Menu" aria-expanded="false">
                <x-heroicon-m-bars-3 class="vds-icon" />
            </button>
            <div class="mgd-player-menu" hidden>
                <button type="button" data-action="download"><x-heroicon-m-arrow-down-tray />Download</button>
                <button type="button" class="danger" data-action="delete"><x-heroicon-m-trash /><span>Delete</span></button>
            </div>
        </div>
    </template>
    <div class="relative w-full max-w-3xl bg-white dark:bg-gray-800 rounded-lg shadow-xl overflow-hidden flex flex-col border border-white dark:border-gray-700">
        <!-- Modal header -->
        <div class="flex justify-between items-center p-3 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-base font-medium text-gray-900 dark:text-white truncate"
                x-text="items.length > 1 ? `${albumTitle} · ${index + 1} / ${items.length}` : mediaName"></h3>
            <div class="flex items-center gap-3 shrink-0 ml-3">
            <template x-if="items.length">
                <div class="flex items-center gap-3">
                    <a :href="mediaUrl" download
                        @click.stop
                        class="text-gray-400 hover:text-gray-500"
                        title="Download this item">
                        <x-heroicon-m-arrow-down-tray class="w-5 h-5" />
                    </a>
                    <button type="button"
                        @click.stop="infoOpen = !infoOpen"
                        class="text-gray-400 hover:text-gray-500"
                        :class="{ 'text-primary-500': infoOpen }"
                        title="About this item">
                        <x-heroicon-m-information-circle class="w-5 h-5" />
                    </button>
                </div>
            </template>
            <button
                @click="if (!isFullscreen) { stopMedia(); open = false; }"
                type="button"
                class="text-gray-400 hover:text-gray-500 focus:outline-none"
                :class="{ 'pointer-events-none opacity-50': isFullscreen }">
                <x-heroicon-m-x-mark class="w-5 h-5" />
            </button>
            </div>
        </div>

        <!-- Modal content section -->
        <div class="relative p-2 overflow-auto" style="max-height: calc(85vh - 110px);"
            @touchstart.passive="touchStart($event)"
            @touchend.passive="touchEnd($event)">
            <!-- Album: previous/next, and the current item's details -->
            <button type="button" class="mgd-viewer-nav prev" data-testid="album-prev"
                x-show="items.length > 1" :disabled="index === 0"
                @click.stop="prev()" title="Previous (←)">
                <x-heroicon-m-chevron-left class="w-6 h-6" />
            </button>
            <button type="button" class="mgd-viewer-nav next" data-testid="album-next"
                x-show="items.length > 1" :disabled="index >= items.length - 1"
                @click.stop="next()" title="Next (→)">
                <x-heroicon-m-chevron-right class="w-6 h-6" />
            </button>
            <div class="mgd-viewer-info" x-show="infoOpen && current()" x-cloak @click.stop>
                <div x-text="current()?.name"></div>
                <div x-text="current()?.type"></div>
                <div x-text="current()?.size"></div>
            </div>
            <p class="p-8 text-center text-gray-500 dark:text-gray-400" data-testid="album-status"
                x-show="albumStatus" x-text="albumStatus"></p>
            <div class="flex items-center justify-center">
                <!-- Video content (Vidstack web component; wire:ignore so Livewire
                     doesn't morph the player's internal DOM out from under it). -->
                <template x-if="isVideo">
                    <div class="w-full flex items-center justify-center" wire:ignore>
                        {{-- Stock Vidstack layout; the .mgd-player padding override
                             (resources/css/vidstack-custom.css) drops the control bar
                             into a black band below the video so burned-in captions
                             stay visible. --}}
                        <media-player
                            x-ref="videoPlayer"
                            :src="mediaUrl"
                            :title="mediaName"
                            view-type="video"
                            class="mgd-player w-full"
                            style="max-height: calc(80vh - 110px); max-width: 100%; --media-border-radius: 0.5rem;"
                            playsinline
                            autoplay
                            @fullscreen-change="isFullscreen = !!$event.detail">
                            <media-provider></media-provider>
                            <media-video-layout></media-video-layout>
                        </media-player>
                    </div>
                </template>

                <!-- Audio content -->
                <template x-if="isAudio">
                    <div class="w-full flex flex-col items-center justify-center p-4">
                        <div class="w-full max-w-md bg-gray-100 dark:bg-gray-700 rounded-lg p-6 shadow-inner">
                            <div class="flex justify-center mb-6">
                                <div class="w-24 h-24 rounded-full bg-gradient-to-br from-blue-500 to-purple-600 flex items-center justify-center">
                                    <svg class="w-12 h-12 text-white" fill="currentColor" viewBox="0 0 20 20">
                                        <path d="M18 3a1 1 0 00-1.196-.98l-10 2A1 1 0 006 5v9.114A4.369 4.369 0 005 14c-1.657 0-3 .895-3 2s1.343 2 3 2 3-.895 3-2V7.82l8-1.6v5.894A4.37 4.37 0 0015 12c-1.657 0-3 .895-3 2s1.343 2 3 2 3-.895 3-2V3z"></path>
                                    </svg>
                                </div>
                            </div>
                            <p class="text-center text-gray-800 dark:text-gray-200 mb-4 font-medium" x-text="mediaName"></p>
                            <audio x-ref="audioPlayer" class="w-full" controls>
                                <source :src="mediaUrl" :type="mediaType">
                                Your browser does not support audio playback.
                            </audio>
                        </div>
                    </div>
                </template>

                <!-- Image content -->
                <template x-if="isImage">
                    <img :src="mediaUrl" :alt="mediaName" style="max-height: calc(80vh - 110px); max-width: 100%;">
                </template>

                <!-- PDF Document -->
                <template x-if="isPdf">
                    <div class="w-full h-full flex flex-col items-center">
                        <div class="bg-gray-100 dark:bg-gray-700 rounded-lg p-4 mb-4 text-center">
                            <p class="text-gray-800 dark:text-gray-200">PDF Document Preview</p>
                        </div>
                        <iframe :src="mediaUrl" class="w-full" style="height: calc(70vh - 110px);"></iframe>
                    </div>
                </template>

                <!-- Other file types -->
                <template x-if="isOther">
                    <div class="w-full flex flex-col items-center justify-center p-8 text-center">
                        <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-2" x-text="mediaName"></h3>
                        <p class="mb-4 text-gray-500 dark:text-gray-400">This file type cannot be previewed directly.</p>
                        <div class="flex justify-center space-x-3">
                            <a :href="mediaUrl" download class="inline-flex items-center px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">
                                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
                                </svg>
                                Download File
                            </a>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <!-- Album filmstrip: every item, the current one outlined -->
        <div class="mgd-filmstrip" x-ref="filmstrip" data-testid="album-filmstrip" x-show="items.length > 1">
            <template x-for="(entry, i) in items" :key="i">
                <button type="button" class="mgd-filmstrip-item"
                    :aria-current="i === index ? 'true' : null"
                    :title="entry.name"
                    @click.stop="show(i)">
                    {{-- A video without a thumbnail stays a gray square: an <img>
                         can't decode a video, and pointing one at the file would
                         download the whole video for a broken icon. --}}
                    <template x-if="entry.thumbnail || (entry.type ?? '').includes('image')">
                        <img :src="entry.thumbnail || entry.url" alt="" loading="lazy">
                    </template>
                    <template x-if="(entry.type ?? '').includes('video')">
                        <span class="mgd-filmstrip-play">▶</span>
                    </template>
                </button>
            </template>
        </div>
    </div>
</div>