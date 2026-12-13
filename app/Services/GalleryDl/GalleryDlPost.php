<?php

namespace App\Services\GalleryDl;

/**
 * What gallery-dl's --dump-json listing says about a URL: the post, its media
 * files and the links it holds (other posts, not followed while listing).
 *
 * The dump is a list of messages: [2, kwdict] opens a directory (a post, or a
 * single file on sites like Imgur), [3, url, kwdict] is a file, [6, url,
 * kwdict] is a link, and [-1, {error, message}] is an error.
 */
final class GalleryDlPost
{
    private const DIRECTORY = 2;

    private const FILE = 3;

    private const QUEUE = 6;

    private const ERROR = -1;

    /** Keys that identify a post, most specific first. */
    private const CONTAINER_KEYS = ['album', 'gallery'];

    private const ID_KEYS = ['post_id', 'tweet_id', 'id'];

    /**
     * @param  list<GalleryDlItem>  $items  image and video files, in post order
     * @param  list<string>  $links  links the listing holds (or unsupported-URL messages)
     * @param  string  $url  the URL that was listed
     * @param  list<string>  $failedLinks  linked posts that could not be read, and why
     */
    public function __construct(
        public readonly string $category,
        public readonly string $subcategory,
        public readonly ?string $postId,
        public readonly string $title,
        public readonly int $postCount,
        public readonly int $directoryCount,
        public readonly array $items,
        public readonly array $links,
        public readonly int $ignoredFiles,
        public readonly string $url = '',
        public readonly array $failedLinks = [],
    ) {}

    /**
     * gallery-dl's own error types (gallery_dl/exception.py). Their messages
     * explain themselves; any other type is a Python error inside gallery-dl.
     */
    private const GALLERY_DL_ERRORS = [
        'GalleryDLException', 'ExtractionError', 'HttpError', 'ChallengeError',
        'AuthenticationError', 'AuthorizationError', 'AuthRequired', 'NotFoundError',
        'InputError', 'FormatError', 'FilenameFormatError', 'DirectoryFormatError',
        'FilterError', 'InputFileError', 'NoExtractorError', 'ControlException',
        'StopExtraction', 'AbortExtraction', 'TerminateExtraction', 'RestartExtraction',
        'StopDownload',
    ];

    /**
     * @param  array<string, mixed>  $error  an error entry's {error, message}
     */
    private static function errorText(array $error): string
    {
        $type = (string) ($error['error'] ?? '');
        $message = trim((string) ($error['message'] ?? ''));

        if ($type !== '' && ! in_array($type, self::GALLERY_DL_ERRORS, true)) {
            // A bare KeyError: 'data' or ValueError means gallery-dl choked on
            // what the site sent (often nothing: a refused connection).
            return "{$type}: {$message} (gallery-dl got no answer from the site, or one it didn't expect)";
        }

        return trim($message, " \"'") ?: ($type !== '' ? $type : 'unknown error');
    }

    /**
     * @throws GalleryDlException
     */
    public static function fromJson(string $json, string $url): self
    {
        $messages = json_decode($json, true);

        if (! is_array($messages) || ! array_is_list($messages)) {
            throw new GalleryDlException("gallery-dl returned output mgd can't read for {$url}");
        }

        $category = '';
        $subcategory = '';
        $first = null;
        $posts = [];
        $directories = 0;
        $files = [];
        $items = [];
        $links = [];
        $ignored = 0;

        foreach ($messages as $message) {
            if (! is_array($message) || ! isset($message[0])) {
                continue;
            }

            switch ($message[0]) {
                case self::ERROR:
                    $error = is_array($message[1] ?? null) ? $message[1] : [];

                    if (($error['error'] ?? null) === 'NoExtractorError') {
                        $links[] = (string) ($error['message'] ?? '');

                        break;
                    }

                    throw new GalleryDlException(self::errorText($error));
                case self::DIRECTORY:
                    $kwdict = is_array($message[1] ?? null) ? $message[1] : [];
                    $directories++;

                    if ($first === null) {
                        $first = $kwdict;
                        $category = (string) ($kwdict['category'] ?? '');
                        $subcategory = (string) ($kwdict['subcategory'] ?? '');
                    }

                    // Only directories of the top-level site count as posts: a
                    // Reddit post that links an Imgur album is still one post.
                    if (($kwdict['category'] ?? null) === $category) {
                        $posts[self::postIdentity($kwdict) ?? 'directory-'.$directories] = true;
                    }

                    break;

                case self::FILE:
                    $fileUrl = $message[1] ?? null;
                    $kwdict = is_array($message[2] ?? null) ? $message[2] : [];

                    // A file the post names twice is one file (both would be
                    // saved under one name, and one would never arrive).
                    if (! is_string($fileUrl) || $fileUrl === '' || isset($files[$fileUrl])) {
                        break;
                    }

                    $files[$fileUrl] = [$fileUrl, $kwdict];

                    break;

                case self::QUEUE:
                    if (is_string($message[1] ?? null)) {
                        $links[] = $message[1];
                    }

                    // A page of nothing but links (a user's posts, a
                    // redirect) is named by the extractor that queued them.
                    if ($first === null && $category === '' && is_array($message[2] ?? null)) {
                        $category = (string) ($message[2]['category'] ?? '');
                        $subcategory = (string) ($message[2]['subcategory'] ?? '');
                    }

                    break;
            }
        }

        // Files are told apart by path when no two of them (media or not,
        // since gallery-dl downloads by the same match) share one.
        $files = array_values($files);
        $urls = array_column($files, 0);
        $byPath = count(array_unique(array_map(fn (string $url) => GalleryDlItem::key($url, true), $urls))) === count($urls);

        foreach ($files as [$fileUrl, $kwdict]) {
            $extension = strtolower((string) ($kwdict['extension'] ?? ''));
            $item = new GalleryDlItem(
                category: (string) ($kwdict['category'] ?? $category),
                url: $fileUrl,
                extension: $extension,
                mimeType: GalleryDlItem::mimeTypeFor($extension, $kwdict),
                index: count($items) + 1,
                matchByPath: $byPath,
                sourceUrl: $url,
            );

            if ($item->isImage() || $item->isVideo()) {
                $items[] = $item;
            } else {
                $ignored++;
            }
        }

        $postId = $first !== null ? self::postIdentity($first) : null;

        return new self(
            category: $category,
            subcategory: $subcategory,
            postId: $postId,
            title: self::titleFrom($first ?? [], $category, $postId),
            postCount: count($posts),
            directoryCount: $directories,
            items: $items,
            links: $links,
            ignoredFiles: $ignored,
            url: $url,
        );
    }

    /**
     * Several posts, or a page of nothing but links to them (a user's posts).
     */
    public function isCollection(): bool
    {
        return $this->postCount > 1 || ($this->directoryCount === 0 && count($this->links) > 1);
    }

    /**
     * A page that only points at another (Imgur's /gallery/ at its /a/).
     */
    public function isRedirect(): bool
    {
        return $this->directoryCount === 0 && $this->items === [] && count($this->links) === 1;
    }

    /**
     * This post with the media of the posts it links to added after its own,
     * in link order and numbered on. A file listed again stays once.
     *
     * @param  list<self>  $linked
     * @param  list<string>  $failedLinks
     */
    public function withLinkedPosts(array $linked, array $failedLinks): self
    {
        $items = $this->items;
        $seen = array_fill_keys(array_map(fn (GalleryDlItem $item) => $item->url, $items), true);
        $ignored = $this->ignoredFiles;

        foreach ($linked as $post) {
            $ignored += $post->ignoredFiles;

            foreach ($post->items as $item) {
                if (! isset($seen[$item->url])) {
                    $seen[$item->url] = true;
                    $items[] = $item->withIndex(count($items) + 1);
                }
            }
        }

        return new self(
            category: $this->category,
            subcategory: $this->subcategory,
            postId: $this->postId,
            title: $this->title,
            postCount: $this->postCount,
            directoryCount: $this->directoryCount,
            items: $items,
            links: $this->links,
            ignoredFiles: $ignored,
            url: $this->url,
            failedLinks: $failedLinks,
        );
    }

    /**
     * Identifies the post across URL forms (old.reddit.com, /gallery/ vs /a/).
     */
    public function siteKey(): ?string
    {
        return $this->postId !== null && $this->category !== ''
            ? "{$this->category}:{$this->postId}"
            : null;
    }

    public function refusalMessage(): string
    {
        $site = ucfirst($this->category);

        return sprintf(
            'This is %s %s %s page; mgd downloads single posts.',
            preg_match('/^[aeiou]/i', $site) ? 'an' : 'a',
            $site,
            $this->subcategory,
        );
    }

    /**
     * @param  array<string, mixed>  $kwdict
     */
    private static function postIdentity(array $kwdict): ?string
    {
        foreach (self::CONTAINER_KEYS as $key) {
            $id = is_array($kwdict[$key] ?? null) ? ($kwdict[$key]['id'] ?? null) : null;

            if (is_scalar($id) && (string) $id !== '') {
                return (string) $id;
            }
        }

        foreach (self::ID_KEYS as $key) {
            $id = $kwdict[$key] ?? null;

            if (is_scalar($id) && ! is_bool($id) && (string) $id !== '') {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $kwdict
     */
    private static function titleFrom(array $kwdict, string $category, ?string $postId): string
    {
        // The album's or gallery's own title first: on Imgur, "title" is the
        // first image's caption.
        $candidates = [
            is_array($kwdict['album'] ?? null) ? ($kwdict['album']['title'] ?? null) : null,
            is_array($kwdict['gallery'] ?? null) ? ($kwdict['gallery']['title'] ?? null) : null,
            $kwdict['title'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return trim(ucfirst($category ?: 'gallery').' post '.($postId ?? ''));
    }
}
