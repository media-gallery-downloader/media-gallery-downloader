{{-- Drawn by the server at each poll. The panel doesn't load app.css, so
     whatever Filament's stylesheet has no class for is an inline style. --}}
@use('Illuminate\Support\Js')

<div class="flex items-center justify-between gap-3">
    <h3 class="text-lg font-medium">Download Queue</h3>

    @if ($this->cancelAllAction->isVisible())
        {{ $this->cancelAllAction }}
    @endif
</div>

@if ($sites === [] && $groups === [] && $downloads === [])
    <p class="mt-3 text-sm italic text-gray-500 dark:text-gray-400">Download queue is empty.</p>
@endif

@if ($full !== null)
    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $full }} {{ \Illuminate\Support\Str::plural('download', $full) }} at once is the most the settings allow. The next one starts when one ends.</p>
@endif

@if ($sites !== [])
    <ul class="mt-3 divide-y divide-gray-200 dark:divide-white/10" aria-label="Sites">
        @foreach ($sites as $site)
            <li wire:key="site-{{ $site['key'] }}" class="flex flex-wrap items-center gap-3 py-3 text-sm">
                {{-- Resume goes below the text where both don't fit. --}}
                <div class="min-w-0" style="flex: 1 1 11rem">
                    <div class="truncate font-medium text-gray-950 dark:text-white" title="{{ $site['name'] }}">{{ $site['name'] }}</div>
                    <div class="flex flex-wrap gap-x-3 text-gray-500 dark:text-gray-400">
                        <span>{{ $site['running'] }} running, {{ $site['waiting'] }} waiting</span>

                        @if ($site['paused_until'] !== null)
                            <span class="text-custom-600 dark:text-custom-400" style="{{ \Filament\Support\get_color_css_variables('warning', [400, 600]) }}">
                                Paused until <time datetime="{{ $site['paused_until'] }}" x-text="new Date($el.dateTime).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })"></time>, too many requests
                            </span>
                        @elseif ($site['next_in'] > 0)
                            <span>next in {{ $site['next_in'] }} s</span>
                        @endif
                    </div>
                </div>

                @if ($site['paused_until'] !== null)
                    <x-filament::button
                        color="gray"
                        icon="heroicon-m-play"
                        wire:click="resume({{ Js::from($site['key']) }})"
                    >
                        Resume<span class="sr-only"> {{ $site['name'] }}</span>
                    </x-filament::button>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($moreSites > 0)
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">and {{ $moreSites }} more {{ \Illuminate\Support\Str::plural('site', $moreSites) }}</p>
    @endif
@endif

@if ($groups !== [])
    <ul class="mt-3 space-y-2" aria-label="Lists and playlists">
        @foreach ($groups as $group)
            @php
                $left = $group['running'] + $group['waiting'];
                $settled = $group['done'] + $group['skipped'] + $group['failed'];
                $percent = (int) floor(100 * $settled / max(1, $settled + $left));
            @endphp

            <li wire:key="group-{{ $group['id'] }}" class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="min-w-0" style="flex: 1 1 11rem">
                        <div class="truncate text-sm font-medium text-gray-950 dark:text-white" title="{{ $group['name'] }}">{{ $group['name'] }}</div>
                        <div class="mt-1 flex flex-wrap gap-x-3 text-xs text-gray-500 dark:text-gray-400">
                            <span>{{ $group['done'] + $group['skipped'] }} of {{ $settled + $left }} done</span>
                            @if ($group['running'] > 0)
                                <span>{{ $group['running'] }} running</span>
                            @endif
                            @if ($group['waiting'] > 0)
                                <span>{{ $group['waiting'] }} waiting</span>
                            @endif
                            @if ($group['failed'] > 0)
                                <span class="text-custom-600 dark:text-custom-400" style="{{ \Filament\Support\get_color_css_variables('danger', [400, 600]) }}">{{ $group['failed'] }} failed</span>
                            @endif
                        </div>
                    </div>

                    @if ($left > 0)
                        <x-filament::button color="danger" outlined size="sm" wire:click="cancelGroup({{ $group['id'] }})">
                            Cancel<span class="sr-only"> {{ $group['name'] }}</span>
                        </x-filament::button>
                    @else
                        <x-filament::button color="gray" size="sm" wire:click="dismissGroup({{ $group['id'] }})">
                            Dismiss<span class="sr-only"> {{ $group['name'] }}</span>
                        </x-filament::button>
                    @endif
                </div>

                <div
                    role="progressbar"
                    aria-label="{{ $group['name'] }}"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-valuenow="{{ $percent }}"
                    class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10"
                >
                    <div class="h-full rounded-full bg-primary-500 transition-all duration-500" style="width: {{ $percent }}%"></div>
                </div>

                @if ($group['failures'] !== [])
                    <ul class="mt-3 divide-y divide-gray-200 dark:divide-white/10" aria-label="Failed">
                        @foreach ($group['failures'] as $failure)
                            <li wire:key="failure-{{ $failure['id'] }}" class="flex items-start gap-2 py-2">
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm text-gray-950 dark:text-white" style="font-size: 0.8125rem" title="{{ $failure['url'] }}">{{ \App\Support\ShortUrl::from($failure['url']) }}</div>
                                    <p class="text-xs text-gray-500 dark:text-gray-400" style="overflow-wrap: anywhere">{{ \Illuminate\Support\Str::limit((string) $failure['error'], 300) }}</p>
                                </div>
                                <x-filament::button color="gray" size="sm" class="shrink-0" :wire:click="'retryDownload('.Js::from($failure['url']).')'">
                                    Retry<span class="sr-only"> {{ $failure['url'] }}</span>
                                </x-filament::button>
                                <x-filament::icon-button
                                    icon="heroicon-m-x-mark"
                                    color="gray"
                                    class="shrink-0"
                                    :label="'Dismiss '.$failure['url']"
                                    :wire:click="'dismissDownload('.Js::from($failure['id']).')'"
                                />
                            </li>
                        @endforeach
                    </ul>

                    @if ($group['failed'] > count($group['failures']))
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">and {{ $group['failed'] - count($group['failures']) }} more on the Logs page</p>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
@endif

@if ($downloads !== [])
    <ul class="mt-3 space-y-2" aria-label="Downloads">
        @foreach ($downloads as $download)
            @php
                [$label, $color] = match ($download['status']) {
                    'queued' => ['Waiting', 'gray'],
                    'starting' => ['Starting', 'primary'],
                    'downloading' => ['Downloading', 'primary'],
                    'cancelling' => ['Cancelling…', 'warning'],
                    'failed' => ['Failed', 'danger'],
                    default => [ucfirst($download['status']), 'gray'],
                };
                $ended = in_array($download['status'], ['failed', 'skipped'], true);
                $press = $ended
                    ? 'dismissDownload('.Js::from($download['id']).')'
                    : 'cancelDownload('.Js::from($download['id']).', '.Js::from($download['url']).')';
                $progress = $download['status'] === 'downloading' && $download['progress'] !== null
                    ? (int) round(min(100, max(0, $download['progress'])))
                    : null;
            @endphp

            <li wire:key="download-{{ $download['id'] }}" class="flex items-start gap-2 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                <div class="min-w-0 flex-1">
                    {{-- 13px: a YouTube address then fits on one line on a phone. --}}
                    <div class="truncate text-sm font-medium text-gray-950 dark:text-white" style="font-size: 0.8125rem" title="{{ $download['url'] }}">{{ \App\Support\ShortUrl::from($download['url']) }}</div>

                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                        <x-filament::badge :color="$color">{{ $label }}{{ $progress === null ? '' : " {$progress}%" }}</x-filament::badge>
                        <span>Method: {{ $download['method'] }}</span>
                        @if ($download['album_progress'] !== null)
                            <span>{{ $download['album_progress'] }}</span>
                        @endif
                        <span>Added: <time datetime="{{ $download['added_at'] }}" x-text="new Date($el.dateTime).toLocaleString()"></time></span>
                    </div>

                    @if ($ended && $download['error'] !== null)
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400" style="white-space: pre-line; overflow-wrap: anywhere">{{ $download['error'] }}</p>
                    @endif

                    @if ($progress !== null)
                        <div
                            role="progressbar"
                            aria-label="Progress"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            aria-valuenow="{{ $progress }}"
                            class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10"
                        >
                            <div class="h-full rounded-full bg-primary-500 transition-all duration-500" style="width: {{ $progress }}%"></div>
                        </div>
                    @endif
                </div>

                @if ($download['status'] !== 'cancelling')
                    <x-filament::icon-button
                        icon="heroicon-m-x-mark"
                        icon-size="md"
                        size="xl"
                        color="gray"
                        class="shrink-0"
                        :label="($ended ? 'Dismiss ' : 'Cancel ').$download['url']"
                        :wire:click="$press"
                    />
                @endif
            </li>
        @endforeach
    </ul>

    @if ($moreWaiting > 0)
        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">and {{ $moreWaiting }} more waiting</p>
    @endif
@endif
