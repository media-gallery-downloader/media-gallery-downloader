<?php

use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlPost;

$post = fn (string $fixture, string $url = 'https://example.com/post') => GalleryDlPost::fromJson(galleryDlFixture($fixture), $url);

describe('GalleryDlPost', function () use ($post) {
    it('reads a reddit gallery', function () use ($post) {
        $gallery = $post('reddit-gallery');

        expect($gallery->items)->toHaveCount(5)
            ->and($gallery->title)->toBe('Shakira in the 1990s')
            ->and($gallery->category)->toBe('reddit')
            ->and($gallery->subcategory)->toBe('submission')
            ->and($gallery->siteKey())->toBe('reddit:1yijy9d')
            ->and($gallery->isCollection())->toBeFalse()
            ->and($gallery->items[0]->url)->toBe('https://i.redd.it/shakira1.jpg')
            ->and($gallery->items[0]->index)->toBe(1)
            ->and($gallery->items[4]->index)->toBe(5)
            ->and($gallery->items[0]->isImage())->toBeTrue();
    });

    it('marks ytdl items as videos for yt-dlp', function () use ($post) {
        $mixed = $post('mixed');
        $ytdl = array_values(array_filter($mixed->items, fn ($item) => $item->needsYtDlp()));

        expect($mixed->items)->toHaveCount(4)
            ->and($ytdl)->toHaveCount(1)
            ->and($ytdl[0]->fileUrl())->toBe('https://v.redd.it/abc/DASHPlaylist.mpd')
            ->and($ytdl[0]->isVideo())->toBeTrue()
            ->and($ytdl[0]->index)->toBe(4);
    });

    it('treats unsupported child links as links, not media', function () use ($post) {
        $linkOnly = $post('link-only');

        expect($linkOnly->items)->toBe([])
            ->and($linkOnly->links)->toBe([
                'https://youtu.be/dQw4w9WgXcQ',
                "Unsupported URL 'https://example.org/article'",
            ]);
    });

    it('lists the posts a post links to without following them', function () use ($post) {
        $parent = $post('reddit-with-links', 'https://www.reddit.com/r/x/comments/lnk0002/y/');

        expect($parent->items)->toHaveCount(1)
            ->and($parent->items[0]->sourceUrl)->toBe('https://www.reddit.com/r/x/comments/lnk0002/y/')
            ->and($parent->url)->toBe('https://www.reddit.com/r/x/comments/lnk0002/y/')
            ->and($parent->links)->toBe(['https://imgur.com/a/AbC1234', 'https://imgur.com/Ab3dE7g'])
            ->and($parent->isCollection())->toBeFalse()
            ->and($parent->isRedirect())->toBeFalse();
    });

    it('takes a page that is nothing but one link for a redirect', function () use ($post) {
        $redirect = $post('imgur-gallery-redirect', 'https://imgur.com/gallery/x-img0001');

        expect($redirect->isRedirect())->toBeTrue()
            ->and($redirect->isCollection())->toBeFalse()
            ->and($redirect->links)->toBe(['https://imgur.com/a/AbC1234']);
    });

    it('takes a page of nothing but links for a collection', function () use ($post) {
        $page = $post('link-collection', 'https://imgur.com/user/someone/posts');

        expect($page->isCollection())->toBeTrue()
            ->and($page->isRedirect())->toBeFalse()
            ->and($page->refusalMessage())->toBe('This is an Imgur user page; mgd downloads single posts.');
    });

    it('adds the media of the posts it links to, numbered on from its own', function () use ($post) {
        $parent = $post('reddit-with-links', 'https://www.reddit.com/r/x/comments/lnk0002/y/');
        $album = $post('imgur-album', 'https://imgur.com/a/AbC1234');
        $image = $post('imgur-single-image', 'https://imgur.com/Ab3dE7g');

        $merged = $parent->withLinkedPosts([$album, $image], ['Linked post https://imgur.com/a/gone could not be read: gone']);

        expect(array_map(fn ($item) => $item->index, $merged->items))->toBe([1, 2, 3, 4, 5])
            ->and(array_map(fn ($item) => $item->sourceUrl, $merged->items))->toBe([
                'https://www.reddit.com/r/x/comments/lnk0002/y/',
                'https://imgur.com/a/AbC1234', 'https://imgur.com/a/AbC1234', 'https://imgur.com/a/AbC1234',
                'https://imgur.com/Ab3dE7g',
            ])
            ->and($merged->items[1]->url)->toBe($album->items[0]->url)
            ->and($merged->siteKey())->toBe('reddit:lnk0002')
            ->and($merged->title)->toBe('A post with links')
            ->and($merged->failedLinks)->toBe(['Linked post https://imgur.com/a/gone could not be read: gone']);
    });

    it('keeps a file that a linked post lists again only once', function () use ($post) {
        $album = $post('imgur-album', 'https://imgur.com/a/AbC1234');

        $merged = $album->withLinkedPosts([$post('imgur-album', 'https://imgur.com/gallery/AbC1234')], []);

        expect($merged->items)->toHaveCount(count($album->items));
    });

    it('throws on an extraction error', function () use ($post) {
        expect(fn () => $post('aborted'))
            ->toThrow(GalleryDlException::class, 'blocked by network security');
    });

    it('names the Python error when a site\'s answer breaks gallery-dl', function () {
        // gallery-dl's own errors (AbortExtraction, HttpError, ...) explain
        // themselves; a bare Python error such as KeyError: 'data' only makes
        // sense with its type and a word on what usually causes it.
        expect(fn () => GalleryDlPost::fromJson('[[-1, {"error": "KeyError", "message": "\'data\'"}]]', 'https://www.reddit.com/r/a/'))
            ->toThrow(GalleryDlException::class, "KeyError: 'data' (gallery-dl got no answer from the site, or one it didn't expect)");
    });

    it('keeps gallery-dl\'s own error messages as they are', function () use ($post) {
        try {
            $post('aborted');
        } catch (GalleryDlException $e) {
            expect($e->getMessage())->toBe("You've been blocked by network security.");

            return;
        }

        $this->fail('No exception thrown');
    });

    it('uses "an" before a site name that starts with a vowel', function () {
        $json = json_encode([
            [2, ['category' => 'imgur', 'subcategory' => 'user', 'album' => ['id' => 'a1']]],
            [2, ['category' => 'imgur', 'subcategory' => 'user', 'album' => ['id' => 'a2']]],
        ]);

        expect(GalleryDlPost::fromJson($json, 'https://imgur.com/user/someone')->refusalMessage())
            ->toBe('This is an Imgur user page; mgd downloads single posts.');
    });

    it('titles an album after the album, not its first image', function () {
        $json = json_encode([
            [2, ['category' => 'imgur', 'subcategory' => 'album', 'title' => 'First image caption', 'album' => ['id' => 'a1', 'title' => 'Holiday album']]],
            [3, 'https://i.imgur.com/one.jpg', ['category' => 'imgur', 'extension' => 'jpg', 'title' => 'First image caption', 'album' => ['id' => 'a1', 'title' => 'Holiday album']]],
        ]);

        expect(GalleryDlPost::fromJson($json, 'https://imgur.com/a/a1')->title)->toBe('Holiday album');
    });

    it('lists a file the post names twice only once', function () {
        $json = json_encode([
            [2, ['category' => 'reddit', 'subcategory' => 'submission', 'id' => 'p1', 'title' => 'Twice']],
            [3, 'https://i.redd.it/same.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
            [3, 'https://i.redd.it/other.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
            [3, 'https://i.redd.it/same.jpg', ['category' => 'reddit', 'extension' => 'jpg']],
        ]);

        $items = GalleryDlPost::fromJson($json, 'https://www.reddit.com/r/a/comments/p1/')->items;

        expect(array_map(fn ($item) => [$item->index, $item->url], $items))->toBe([
            [1, 'https://i.redd.it/same.jpg'],
            [2, 'https://i.redd.it/other.jpg'],
        ]);
    });

    it('throws on output that is not a gallery-dl dump', function () {
        expect(fn () => GalleryDlPost::fromJson('Traceback (most recent call last)', 'https://example.com'))
            ->toThrow(GalleryDlException::class);
    });

    it('detects a collection', function () use ($post) {
        $collection = $post('collection');

        expect($collection->isCollection())->toBeTrue()
            ->and($collection->refusalMessage())->toBe('This is a Reddit subreddit page; mgd downloads single posts.');
    });

    it('ignores files that are neither image nor video', function () use ($post) {
        $files = $post('with-other-files');

        expect($files->items)->toHaveCount(2)
            ->and($files->ignoredFiles)->toBe(2)
            ->and(array_map(fn ($item) => $item->index, $files->items))->toBe([1, 2]);
    });

    it('reads an imgur album whose images each open a directory', function () use ($post) {
        $album = $post('imgur-album');

        expect($album->isCollection())->toBeFalse()
            ->and($album->directoryCount)->toBe(3)
            ->and($album->items)->toHaveCount(3)
            ->and($album->siteKey())->toBe('imgur:AbC1234')
            ->and($album->title)->toBe('Road trip')
            ->and($album->items[2]->isVideo())->toBeTrue()
            ->and($album->items[2]->needsYtDlp())->toBeFalse();
    });

    it('counts a linked album as part of its parent post', function () use ($post) {
        $parent = $post('reddit-with-imgur-child');

        expect($parent->isCollection())->toBeFalse()
            ->and($parent->siteKey())->toBe('reddit:par0001')
            ->and($parent->title)->toBe('Look at these')
            ->and($parent->items)->toHaveCount(2)
            ->and($parent->items[0]->category)->toBe('imgur');
    });

    it('reads a single imgur image that has no num', function () use ($post) {
        $image = $post('imgur-single-image');

        expect($image->items)->toHaveCount(1)
            ->and($image->items[0]->isImage())->toBeTrue()
            ->and($image->siteKey())->toBe('imgur:Ab3dE7g')
            ->and($image->title)->toBe('Sunset');
    });

    it('takes the album title when the file has none', function () use ($post) {
        expect($post('imgur-single-video')->title)->toBe('Well if you put it that way')
            ->and($post('imgur-single-video')->siteKey())->toBe('imgur:MbJZv2N');
    });

    it('names an untitled post after its site and id', function () {
        $json = json_encode([
            [2, ['category' => 'tumblr', 'subcategory' => 'post', 'id' => 12345]],
            [3, 'https://64.media.tumblr.com/a.jpg', ['category' => 'tumblr', 'subcategory' => 'post', 'id' => 12345, 'extension' => 'jpg', 'num' => 1]],
        ]);

        expect(GalleryDlPost::fromJson($json, 'https://x.tumblr.com/post/12345')->title)->toBe('Tumblr post 12345');
    });

    it('tells files apart by their path when every path differs', function () use ($post) {
        $items = $post('reddit-gallery')->items;

        expect(array_map(fn ($item) => $item->matchByPath, $items))->each->toBeTrue();
    });

    it('tells files apart by their whole URL when two share a path', function () {
        $file = fn (string $url, string $extension) => [3, $url, ['category' => 'site', 'subcategory' => 'post', 'id' => 1, 'extension' => $extension]];
        $listing = fn (array ...$files) => GalleryDlPost::fromJson((string) json_encode([[2, ['category' => 'site', 'subcategory' => 'post', 'id' => 1]], ...$files]), 'https://e.com/post/1');

        $byQuery = $listing($file('https://e.com/file.php?id=1', 'jpg'), $file('https://e.com/file.php?id=2', 'jpg'));
        $withIgnored = $listing($file('https://e.com/a.jpg?size=large', 'jpg'), $file('https://e.com/a.jpg?download=zip', 'zip'));
        $repeated = $listing($file('https://e.com/a.jpg', 'jpg'), $file('https://e.com/a.jpg', 'jpg'));

        expect($byQuery->items[0]->matchByPath)->toBeFalse()
            ->and($byQuery->items[1]->matchByPath)->toBeFalse()
            ->and($withIgnored->items[0]->matchByPath)->toBeFalse()
            ->and($repeated->items[0]->matchByPath)->toBeTrue();
    });
});
