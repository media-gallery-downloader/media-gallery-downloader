<?php

namespace App\Services\GalleryDl;

use App\Support\CommandSecrets;
use App\Support\Deadline;
use Closure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs gallery-dl as a separate program: lists what a post contains, and
 * downloads chosen files of it.
 */
class GalleryDl
{
    /** The installed wheel the `gallery-dl` wrapper runs (see .docker/gallery-dl). */
    public const WHEEL_PATH = '/usr/local/lib/gallery-dl/gallery_dl.whl';

    /** gallery-dl's exit status for a URL no extractor supports. */
    public const UNSUPPORTED_URL_EXIT = 64;

    /** The shell's exit status for a command it can't find. */
    private const NOT_FOUND_EXIT = 127;

    /** Listing caps: enough to tell a single post from a collection. */
    private const POST_RANGE = ['--post-range', '1-2'];

    /** The most linked posts mgd follows (see GalleryPlanner). */
    public const LINK_LIMIT = 20;

    /**
     * Links are listed, not followed: one more than LINK_LIMIT, so a post
     * with more is known to have more. gallery-dl stops listing at the last
     * one.
     */
    private const LINK_RANGE = ['--child-range', '1-21'];

    /** Pages that only point at another (Imgur's /gallery/ at /a/) followed in a row. */
    private const MAX_REDIRECTS = 3;

    private const RUN_CONFIG = '.mgd-gallery-dl.json';

    /** @var Closure(list<string>): Process */
    private Closure $processFactory;

    /**
     * $processFactory builds each gallery-dl process; tests pass a fake.
     *
     * @param  (Closure(list<string>): Process)|null  $processFactory
     */
    public function __construct(?Closure $processFactory = null)
    {
        $this->processFactory = $processFactory ?? static fn (array $command): Process => new Process($command);
    }

    /**
     * List the post at $url. The first, capped listing stops after two posts,
     * so a collection is cheap to spot; when one post spanned several
     * directories (Imgur opens one per image) it is listed again in full.
     *
     * @throws GalleryDlUnsupportedUrlException when no extractor handles $url
     * @throws GalleryDlException when gallery-dl fails
     */
    public function listPost(string $url, GalleryDlRunOptions $options, string $workingDirectory): GalleryDlPost
    {
        for ($hops = 0; ; $hops++) {
            $post = $this->list($url, $options, $workingDirectory, capPosts: true);

            if (! $post->isCollection() && $post->directoryCount >= 2) {
                $post = $this->list($url, $options, $workingDirectory, capPosts: false);
            }

            // A page that only points at the post is listed as that post.
            if (! $post->isRedirect() || $hops === self::MAX_REDIRECTS) {
                return $post;
            }

            $url = $post->links[0];
        }
    }

    /**
     * Download the given (non-ytdl) items of the post at $url into $directory,
     * each as item_<index>.<extension>. Returns gallery-dl's error output,
     * empty when it reported none; check each item with fileFor().
     * $onFile(int $index) is called as each file is saved.
     *
     * @param  list<GalleryDlItem>  $items
     * @param  (callable(int): void)|null  $onFile
     */
    public function download(string $url, array $items, string $directory, GalleryDlRunOptions $options, ?callable $onFile = null): string
    {
        if ($items === []) {
            return '';
        }

        $runConfig = $directory.'/'.self::RUN_CONFIG;
        file_put_contents($runConfig, (string) json_encode([
            'extractor' => [
                'image-filter' => self::filterExpression($items),
                'filename' => self::filenameExpression($items),
                // The post's own files only: the posts it links to are
                // downloaded from their own URLs, with their own settings.
                'children' => false,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        $command = [
            ...$this->baseCommand(),
            '--config', $runConfig,
            ...$options->toArguments(),
            '--directory', $directory,
            '--', $url,
        ];

        // gallery-dl prints the path of each file it saves, one per line
        // ("# " marks files it skipped).
        $pending = '';
        $onOutput = $onFile === null ? null : function (string $type, string $buffer) use (&$pending, $onFile): void {
            if ($type !== Process::OUT) {
                return;
            }

            $lines = explode("\n", $pending.$buffer);
            $pending = (string) array_pop($lines);

            foreach ($lines as $line) {
                if (! str_starts_with($line, '#') && preg_match('#/item_(\d{4,})\.[^/]*$#', trim($line), $match)) {
                    $onFile((int) $match[1]);
                }
            }
        };

        try {
            $process = $this->run($command, $directory, (int) config('mgd.timeouts.download', 6000), $onOutput);
        } catch (Throwable $e) {
            return CommandSecrets::redact($e->getMessage(), $command);
        } finally {
            @unlink($runConfig);
        }

        return $process->isSuccessful() ? '' : CommandSecrets::redact(self::errorOutput($process), $command);
    }

    /**
     * The file gallery-dl saved for $item, or null when it saved none.
     */
    public function fileFor(GalleryDlItem $item, string $directory): ?string
    {
        foreach (glob($directory.'/'.self::fileStem($item).'.*') ?: [] as $file) {
            if (! str_ends_with($file, '.part') && is_file($file)) {
                return $file;
            }
        }

        return null;
    }

    public function version(): ?string
    {
        try {
            $process = $this->run(['gallery-dl', '--version'], null, 30);
        } catch (Throwable) {
            return null;
        }

        $version = trim($process->getOutput());

        return $process->isSuccessful() && $version !== '' ? $version : null;
    }

    private function list(string $url, GalleryDlRunOptions $options, string $workingDirectory, bool $capPosts): GalleryDlPost
    {
        $command = [
            ...$this->baseCommand(),
            ...$options->toArguments(),
            '--dump-json',
            ...($capPosts ? self::POST_RANGE : []),
            ...self::LINK_RANGE,
            '--', $url,
        ];

        try {
            return $this->readListing($command, $url, $workingDirectory);
        } catch (GalleryDlException $e) {
            throw self::redacted($e, $command);
        }
    }

    /**
     * $e with the command's secrets hidden in its message. The original
     * isn't kept as the previous exception: logs would print its message.
     *
     * @param  list<string>  $command
     */
    private static function redacted(GalleryDlException $e, array $command): GalleryDlException
    {
        $message = CommandSecrets::redact($e->getMessage(), $command);

        if ($message === $e->getMessage() && ! self::chainLeaks($e, $command)) {
            return $e;
        }

        $class = $e::class;

        return new $class($message);
    }

    /**
     * @param  list<string>  $command
     */
    private static function chainLeaks(Throwable $e, array $command): bool
    {
        for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if (CommandSecrets::redact($previous->getMessage(), $command) !== $previous->getMessage()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $command
     */
    private function readListing(array $command, string $url, string $workingDirectory): GalleryDlPost
    {
        try {
            $process = $this->run($command, $workingDirectory, (int) config('mgd.timeouts.metadata', 120));
        } catch (ProcessStartFailedException $e) {
            throw self::unavailable($e->getMessage(), $command);
        } catch (Throwable $e) {
            throw new GalleryDlException('gallery-dl could not read the post: '.$e->getMessage(), 0, $e);
        }

        if ($process->getExitCode() === self::UNSUPPORTED_URL_EXIT) {
            throw new GalleryDlUnsupportedUrlException("gallery-dl does not support {$url}");
        }

        // Not found, or a gallery-dl that crashed before listing anything (a
        // broken install: in this mode site failures come back as JSON error
        // entries with exit 0): every URL would fail, so take the yt-dlp path.
        if ($process->getExitCode() === self::NOT_FOUND_EXIT
            || (! $process->isSuccessful() && ! str_starts_with(ltrim($process->getOutput()), '['))) {
            throw self::unavailable(self::errorOutput($process), $command);
        }

        if (! $process->isSuccessful()) {
            throw new GalleryDlException('gallery-dl could not read the post: '.self::errorOutput($process));
        }

        try {
            return GalleryDlPost::fromJson($process->getOutput(), $url);
        } catch (GalleryDlException $e) {
            // A site failure is an error entry with exit 0; its cause (a
            // refused connection, an HTTP status) may be only in gallery-dl's
            // warnings.
            $reason = rtrim($e->getMessage());
            $warnings = self::warnings($process);

            if ($warnings !== '') {
                $reason .= (preg_match('/[.!?]$/', $reason) ? '' : '.').' gallery-dl also reported: '.$warnings;
            }

            throw new GalleryDlException('gallery-dl could not read the post: '.$reason, 0, $e);
        }
    }

    /**
     * gallery-dl's own warning and error lines ("[reddit][warning] ..."),
     * without their prefixes, the last three at most.
     */
    private static function warnings(Process $process): string
    {
        preg_match_all('/^\[[^\]]+\]\[(?:warning|error)\]\s*(.+)$/m', $process->getErrorOutput(), $matches);

        return implode('; ', array_slice(array_unique(array_map('trim', $matches[1])), -3));
    }

    /**
     * Without gallery-dl (e.g. mgd run outside its Docker image), every URL
     * takes the yt-dlp path, as before gallery-dl was added.
     */
    /**
     * @param  list<string>  $command
     */
    private static function unavailable(string $reason, array $command): GalleryDlUnsupportedUrlException
    {
        $reason = CommandSecrets::redact($reason, $command);
        Log::warning('gallery-dl is not available; downloading with yt-dlp', ['reason' => $reason]);

        return new GalleryDlUnsupportedUrlException('gallery-dl is not available: '.$reason);
    }

    /**
     * @return list<string>
     */
    private function baseCommand(): array
    {
        // --config-ignore: only mgd's own settings apply, never a user's or
        // the system's gallery-dl config. --no-input: never wait on a prompt.
        return ['gallery-dl', '--config-ignore', '--config', resource_path('gallery-dl/config.json'), '--no-input'];
    }

    /**
     * @param  list<string>  $command
     * @param  (callable(string, string): void)|null  $onOutput
     */
    private function run(array $command, ?string $workingDirectory, int $timeout, ?callable $onOutput = null): Process
    {
        $process = ($this->processFactory)($command);
        // See resources/gallery-dl/openssl.cnf: keeps TLS 1.3 when a site
        // setting turns TLS 1.2 off.
        $process->setEnv([...$process->getEnv(), 'OPENSSL_CONF' => resource_path('gallery-dl/openssl.cnf')]);

        if ($workingDirectory !== null) {
            $process->setWorkingDirectory($workingDirectory);
        }

        $process->setTimeout(app(Deadline::class)->cap($timeout));
        $process->run($onOutput);

        return $process;
    }

    /**
     * A Python expression gallery-dl evaluates per file: keep only the files
     * whose URL key (see GalleryDlItem::key()) is one of the items'. Keys go
     * in hex-encoded, so nothing from a site's output is ever written into
     * the expression as code.
     *
     * @param  list<GalleryDlItem>  $items
     */
    private static function filterExpression(array $items): string
    {
        $byPath = self::matchByPath($items);
        $hexes = array_map(fn (GalleryDlItem $item) => "'".bin2hex(GalleryDlItem::key($item->url, $byPath))."'", $items);

        return self::urlKeyExpression($byPath).' in {'.implode(', ', $hexes).'}';
    }

    /**
     * A gallery-dl expression filename: item_<index>.<extension> per URL key.
     *
     * @param  list<GalleryDlItem>  $items
     */
    private static function filenameExpression(array $items): string
    {
        $byPath = self::matchByPath($items);
        $entries = array_map(
            fn (GalleryDlItem $item) => "'".bin2hex(GalleryDlItem::key($item->url, $byPath))."': '".self::fileStem($item)."'",
            $items,
        );

        return "\fE {".implode(', ', $entries).'}.get('.self::urlKeyExpression($byPath).", 'unexpected') + '.' + extension";
    }

    /**
     * Items of one post all match the same way.
     *
     * @param  list<GalleryDlItem>  $items
     */
    private static function matchByPath(array $items): bool
    {
        return array_all($items, fn (GalleryDlItem $item) => $item->matchByPath);
    }

    /**
     * GalleryDlItem::key() of gallery-dl's _url, in Python, hex-encoded.
     */
    private static function urlKeyExpression(bool $byPath): string
    {
        return $byPath
            ? "(lambda address, url: address.split('://', 1)[-1].partition('/')[2] or url)(_url.split('#')[0].split('?')[0], _url).encode().hex()"
            : '_url.encode().hex()';
    }

    private static function fileStem(GalleryDlItem $item): string
    {
        return sprintf('item_%04d', $item->index);
    }

    private static function errorOutput(Process $process): string
    {
        $output = trim($process->getErrorOutput()) ?: trim($process->getOutput());
        $lines = array_slice(preg_split('/\R/', $output) ?: [], -5);

        return trim(implode("\n", $lines)) ?: "gallery-dl exited with status {$process->getExitCode()}";
    }
}
