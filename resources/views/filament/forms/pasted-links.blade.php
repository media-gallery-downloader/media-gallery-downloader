{{-- What was found in the URL field (Home::checkLinks). --}}
@php
    $pasted = $this->pasted;
    $skipped = $pasted === null ? [] : array_filter([
        $pasted['owned'] > 0 ? $pasted['owned'].' already in your library' : null,
        $pasted['waiting'] > 0 ? $pasted['waiting'].' already in the queue' : null,
        $pasted['repeated'] > 0 ? $pasted['repeated'].' repeated '.Str::plural('link', $pasted['repeated']) : null,
    ]);
@endphp

<div class="text-sm text-gray-500 dark:text-gray-400" aria-live="polite">
    <div wire:loading.flex wire:target="checkLinks" class="items-center gap-2">
        <x-filament::loading-indicator class="h-4 w-4" />
        <span>Checking the links…</span>
    </div>

    @if ($pasted !== null)
        <div wire:loading.remove wire:target="checkLinks" class="space-y-1">
            @if ($pasted['links'] === 1 && $pasted['owned'] === 1)
                <p>This link is already in your library.</p>
            @elseif ($pasted['links'] === 1 && $pasted['waiting'] === 1)
                <p>This link is already in the queue.</p>
            @else
                @if ($pasted['new'] > 1)
                    <p>
                        {{ $pasted['new'] }} links:
                        {{ collect($pasted['sites'])->take(5)->map(fn (int $count, string $site): string => "{$count} from {$site}")->implode(', ') }}{{ count($pasted['sites']) > 5 ? ' and '.(count($pasted['sites']) - 5).' more sites' : '' }}
                    </p>
                @endif

                @if ($skipped !== [])
                    <p>Skipping {{ collect($skipped)->join(', ', ' and ') }}</p>
                @endif
            @endif

            @if ($pasted['playlists'] > 0)
                <p>{{ $pasted['playlists'] === 1 ? 'A playlist' : $pasted['playlists'].' playlists' }}: each video is downloaded by itself and tagged with the playlist's name.</p>
            @endif

            @if ($pasted['ignored_count'] > 0)
                <p style="overflow-wrap: anywhere">
                    Left out, not a link:
                    {{ collect($pasted['ignored'])->map(fn (string $line): string => "“{$line}”")->implode(', ') }}{{ $pasted['ignored_count'] > count($pasted['ignored']) ? ' and '.($pasted['ignored_count'] - count($pasted['ignored'])).' more' : '' }}
                </p>
            @endif
        </div>
    @endif
</div>
