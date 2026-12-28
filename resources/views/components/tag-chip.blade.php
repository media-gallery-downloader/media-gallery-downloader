@props(['tag', 'url', 'active' => false])

{{-- A tag of the gallery's tag row: a link that filters by it and, while the
     section with all tags is open, a star that makes it a favorite or not
     (Home::setTagFavorite). The styles are in media-gallery.blade.php. The
     star moves the tag between the row and the section, so the focus it loses
     is given back for whoever uses the keyboard. --}}
@php $favorite = (bool) $tag->is_favorite; @endphp
<span wire:key="tag-{{ $tag->id }}"
    class="mgd-tag text-xs rounded-full border transition {{ $active ? 'mgd-tag-active bg-primary-600 text-white border-primary-600' : 'bg-gray-100 text-gray-700 border-gray-300 dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600' }}">
    <a href="{{ $url }}" data-tag class="mgd-tag-link">{{ $tag->name }}</a>
    <button type="button" id="mgd-tag-star-{{ $tag->id }}" class="mgd-tag-star"
        aria-label="Favorite tag: {{ $tag->name }}"
        aria-pressed="{{ $favorite ? 'true' : 'false' }}"
        title="{{ $favorite ? 'Remove from favorites' : 'Add to favorites' }}"
        x-on:click="$wire.setTagFavorite({{ $tag->id }}, {{ $favorite ? 'false' : 'true' }}).then(() => $nextTick(() => {
            if (document.activeElement === document.body) document.getElementById('mgd-tag-star-{{ $tag->id }}')?.focus({ preventScroll: true });
        }))">
        @if($favorite)
        <x-heroicon-m-star class="w-4 h-4" />
        @else
        <x-heroicon-o-star class="w-4 h-4" />
        @endif
    </button>
</span>
