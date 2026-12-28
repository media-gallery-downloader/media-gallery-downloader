<?php

use App\Services\Download\YtDlpPlaylist;
use App\Services\GalleryDl\GalleryRefusedException;

function flatEntry(string $url, string $title = 'A video', array $more = []): string
{
    return (string) json_encode(['_type' => 'url', 'url' => $url, 'webpage_url' => $url, 'title' => $title, 'playlist_title' => 'My  list', ...$more]);
}

const PLAYLIST = 'https://www.youtube.com/playlist?list=PL1';

it('reads a playlist, without the videos that are gone or repeated', function () {
    $playlist = YtDlpPlaylist::from(implode("\n", [
        flatEntry('https://www.youtube.com/watch?v=aaaaaaaaaaa'),
        flatEntry('https://www.youtube.com/watch?v=bbbbbbbbbbb', '[Private video]'),
        flatEntry('https://www.youtube.com/watch?v=ccccccccccc', '[Deleted video]'),
        flatEntry('https://www.youtube.com/watch?v=ddddddddddd'),
        flatEntry('https://www.youtube.com/watch?v=aaaaaaaaaaa'),
    ])."\n", PLAYLIST);

    expect($playlist->title)->toBe('My list')
        ->and($playlist->urls)->toBe(['https://www.youtube.com/watch?v=aaaaaaaaaaa', 'https://www.youtube.com/watch?v=ddddddddddd']);
});

it('takes a video for a video', function () {
    expect(YtDlpPlaylist::from('{"_type":"video","title":"One"}', 'https://example.com/1'))->toBeNull()
        ->and(YtDlpPlaylist::from('{"title":"One"}', 'https://example.com/1'))->toBeNull()
        ->and(YtDlpPlaylist::from('', 'https://example.com/1'))->toBeNull();
});

it('takes one entry for a playlist only where the address says so', function () {
    $entry = flatEntry('https://www.youtube.com/watch?v=aaaaaaaaaaa');

    expect(YtDlpPlaylist::from($entry, PLAYLIST)->urls)->toHaveCount(1)
        ->and(YtDlpPlaylist::from($entry, 'https://example.com/page'))->toBeNull();
});

it('refuses a page whose videos have no address of their own', function () {
    // They would lead back to the page, for ever.
    $entry = flatEntry('https://example.com/page');

    YtDlpPlaylist::from("{$entry}\n{$entry}", 'https://example.com/page');
})->throws(GalleryRefusedException::class);

it('refuses a channel whose address does not show that it is one', function () {
    $entry = fn (string $id): string => flatEntry("https://www.youtube.com/watch?v={$id}", more: ['playlist_id' => 'UCabc']);

    YtDlpPlaylist::from($entry('aaaaaaaaaaa')."\n".$entry('bbbbbbbbbbb'), 'https://www.youtube.com/SomeName');
})->throws(GalleryRefusedException::class, 'YouTube channel');
