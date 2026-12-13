<?php

use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlItem;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\GalleryDl\GalleryDlUnsupportedUrlException;
use App\Support\Deadline;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

function galleryWorkDir(): string
{
    $dir = sys_get_temp_dir().'/mgd-gallerydl-test-'.uniqid();
    mkdir($dir);

    return $dir;
}

describe('GalleryDl', function () {
    it('lists a post and its links, unfollowed, with mgd config, the run options and the range caps', function () {
        $commands = fakeGalleryDlProcesses([['stdout' => galleryDlFixture('reddit-gallery')]]);
        $url = 'https://www.reddit.com/r/OldSchoolCool/comments/1yijy9d/shakira_in_the_1990s/';
        $options = new GalleryDlRunOptions(cookiesPath: '/tmp/c', proxy: 'socks5://p:1', sourceAddress: '0.0.0.0', rateLimit: 512000);

        $post = app(GalleryDl::class)->listPost($url, $options, galleryWorkDir());

        expect($post)->toBeInstanceOf(GalleryDlPost::class)
            ->and($commands)->toHaveCount(1)
            ->and($commands[0])->toBe([
                'gallery-dl', '--config-ignore', '--config', resource_path('gallery-dl/config.json'), '--no-input',
                '--cookies', '/tmp/c', '--proxy', 'socks5://p:1', '-4', '--limit-rate', '512000',
                // A post's links are listed, not followed: one past the 20
                // mgd follows, so a post with more is known to have more.
                '--dump-json', '--post-range', '1-2', '--child-range', '1-21', '--', $url,
            ]);
    });

    it('lists again without the post cap when one post spans several directories', function () {
        $commands = fakeGalleryDlProcesses([
            ['stdout' => json_encode(array_slice(json_decode(galleryDlFixture('imgur-album'), true), 0, 4))],
            ['stdout' => galleryDlFixture('imgur-album')],
        ]);

        $post = app(GalleryDl::class)->listPost('https://imgur.com/a/AbC1234', GalleryDlRunOptions::none(), galleryWorkDir());

        expect($commands)->toHaveCount(2)
            ->and($commands[1])->not->toContain('--post-range')
            ->and($commands[1])->toContain('--child-range')
            ->and($post->items)->toHaveCount(3);
    });

    it('follows a page that is nothing but one link to the post it points at', function () {
        $commands = fakeGalleryDlProcesses([
            ['stdout' => galleryDlFixture('imgur-gallery-redirect')],
            ['stdout' => galleryDlFixture('imgur-album')],
        ]);

        $post = app(GalleryDl::class)->listPost('https://imgur.com/gallery/x-AbC1234', GalleryDlRunOptions::none(), galleryWorkDir());

        expect(end($commands[1]))->toBe('https://imgur.com/a/AbC1234')
            ->and($post->url)->toBe('https://imgur.com/a/AbC1234')
            ->and($post->siteKey())->toBe('imgur:AbC1234')
            ->and($post->items[0]->sourceUrl)->toBe('https://imgur.com/a/AbC1234');
    });

    it('stops following a page that keeps pointing on after three hops', function () {
        $commands = fakeGalleryDlProcesses([['stdout' => galleryDlFixture('imgur-gallery-redirect')]]);

        $post = app(GalleryDl::class)->listPost('https://imgur.com/gallery/x-AbC1234', GalleryDlRunOptions::none(), galleryWorkDir());

        expect($commands)->toHaveCount(4)
            ->and($post->isRedirect())->toBeTrue();
    });

    it('does not list a collection twice', function () {
        $commands = fakeGalleryDlProcesses([['stdout' => galleryDlFixture('collection')]]);

        $post = app(GalleryDl::class)->listPost('https://www.reddit.com/r/OldSchoolCool/', GalleryDlRunOptions::none(), galleryWorkDir());

        expect($commands)->toHaveCount(1)->and($post->isCollection())->toBeTrue();
    });

    it('throws unsupported on exit 64', function () {
        fakeGalleryDlProcesses([['stderr' => "[gallery-dl][error] Unsupported URL 'https://example.com/'", 'exit' => 64]]);

        expect(fn () => app(GalleryDl::class)->listPost('https://example.com/', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlUnsupportedUrlException::class);
    });

    it('treats a missing gallery-dl as an unsupported URL', function () {
        fakeGalleryDlProcesses([['stderr' => 'sh: gallery-dl: not found', 'exit' => 127]]);
        Log::spy();

        expect(fn () => app(GalleryDl::class)->listPost('https://imgur.com/a/x', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlUnsupportedUrlException::class, 'not available');
    });

    it('treats gallery-dl that cannot start as an unsupported URL', function () {
        app()->instance(GalleryDl::class, new GalleryDl(fn (array $command) => new Process(['/nonexistent/gallery-dl-'.uniqid()])));
        Log::spy();

        expect(fn () => app(GalleryDl::class)->listPost('https://imgur.com/a/x', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlUnsupportedUrlException::class, 'not available');
    });

    it('treats gallery-dl that crashes without listing anything as unavailable', function () {
        // A broken install (a truncated wheel, a missing module) exits
        // non-zero with only a traceback. Site failures come back as JSON
        // error entries with exit 0, so this is gallery-dl itself failing:
        // downloads take the yt-dlp path instead of every one failing.
        fakeGalleryDlProcesses([['stderr' => "zipimport.ZipImportError: can't decompress data", 'exit' => 1]]);
        Log::spy();

        expect(fn () => app(GalleryDl::class)->listPost('https://imgur.com/a/x', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlUnsupportedUrlException::class, 'not available');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($context['reason'] ?? '', 'ZipImportError'));
    });

    it('adds gallery-dl\'s warnings to an error in the listing', function () {
        // Site failures come back as an error entry with exit 0; the reason
        // (here a failed TLS handshake) is only in gallery-dl's warnings.
        fakeGalleryDlProcesses([[
            'stdout' => '[[-1, {"error": "ValueError", "message": "not enough values to unpack (expected 2, got 0)"}]]',
            'stderr' => "[reddit][debug] Using REST API\n[reddit][warning]  SSLError: TLSV1_ALERT_PROTOCOL_VERSION] tlsv1 alert protocol version (_ssl.c:992)\n",
        ]]);

        expect(fn () => app(GalleryDl::class)->listPost('https://www.reddit.com/r/a/comments/1/b/', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlException::class, "gallery-dl could not read the post: ValueError: not enough values to unpack (expected 2, got 0) (gallery-dl got no answer from the site, or one it didn't expect). gallery-dl also reported: SSLError: TLSV1_ALERT_PROTOCOL_VERSION] tlsv1 alert protocol version (_ssl.c:992)");
    });

    it('says gallery-dl could not read the post when the site refuses it', function () {
        fakeGalleryDlProcesses([['stdout' => galleryDlFixture('aborted')]]);

        expect(fn () => app(GalleryDl::class)->listPost('https://www.reddit.com/r/a/comments/1/b/', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlException::class, "gallery-dl could not read the post: You've been blocked by network security.");
    });

    it('runs gallery-dl with mgd\'s OpenSSL settings', function () {
        $galleryDl = new GalleryDl(fn (array $command) => new Process([PHP_BINARY, '-r', 'echo getenv("OPENSSL_CONF");']));

        expect($galleryDl->version())->toBe(resource_path('gallery-dl/openssl.cnf'))
            ->and(file_get_contents(resource_path('gallery-dl/openssl.cnf')))->toContain('MinProtocol = TLSv1.2');
    });

    it('throws with gallery-dl\'s error output on a failed exit after listing output', function () {
        fakeGalleryDlProcesses([['stdout' => '[[2, {"category": "imgur"}]]', 'stderr' => 'Traceback: something broke', 'exit' => 1]]);

        expect(fn () => app(GalleryDl::class)->listPost('https://imgur.com/a/x', GalleryDlRunOptions::none(), galleryWorkDir()))
            ->toThrow(GalleryDlException::class, 'something broke');
    });

    it('gives gallery-dl no more time than the download has left', function () {
        $processes = new ArrayObject;
        app()->instance(GalleryDl::class, new GalleryDl(function (array $command) use ($processes) {
            return $processes[] = new Process([PHP_BINARY, '-r', 'echo getenv("FAKE");'], null, ['FAKE' => galleryDlFixture('reddit-gallery')]);
        }));
        app()->instance(Deadline::class, Deadline::in(50));

        app(GalleryDl::class)->listPost('https://www.reddit.com/r/a/comments/1yijy9d/b/', GalleryDlRunOptions::none(), galleryWorkDir());

        expect($processes[0]->getTimeout())->toBeLessThanOrEqual(50.0);
    });

    it('keeps a proxy password out of a listing that timed out', function () {
        // The timeout message quotes the whole command line.
        config(['mgd.timeouts.metadata' => 1]);
        app()->instance(GalleryDl::class, new GalleryDl(fn (array $command) => new Process([PHP_BINARY, '-r', 'sleep(5);', '--', ...$command])));
        $options = new GalleryDlRunOptions(proxy: 'socks5://me:hunter22@proxy.example:1080');

        expect(fn () => app(GalleryDl::class)->listPost('https://imgur.com/a/x', $options, galleryWorkDir()))
            ->toThrow(function (GalleryDlException $e) {
                expect($e->getMessage())->toContain('exceeded the timeout')
                    ->toContain('socks5://me:***@proxy.example:1080')
                    ->not->toContain('hunter22')
                    ->and($e->getPrevious())->toBeNull();
            });
    });

    it('keeps a proxy password out of a download\'s error output', function () {
        fakeGalleryDlProcesses([['stderr' => "[downloader.http][error] ProxyError: socks5://me:hunter22@proxy.example:1080 refused\n", 'exit' => 1]]);
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-gallery'), 'https://www.reddit.com/r/x/comments/1yijy9d/y/');
        $options = new GalleryDlRunOptions(proxy: 'socks5://me:hunter22@proxy.example:1080');

        $error = app(GalleryDl::class)->download('https://www.reddit.com/r/x/comments/1yijy9d/y/', [$post->items[0]], galleryWorkDir(), $options);

        expect($error)->toContain('ProxyError')->not->toContain('hunter22');
    });

    it('downloads only the chosen items into a flat directory', function () {
        $configs = new ArrayObject;
        $commands = fakeGalleryDlProcesses([['stdout' => '']], $configs);
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-gallery'), 'https://www.reddit.com/r/x/comments/1yijy9d/y/');
        $dir = galleryWorkDir();
        $url = 'https://www.reddit.com/r/x/comments/1yijy9d/y/';

        app(GalleryDl::class)->download($url, [$post->items[0], $post->items[2]], $dir, GalleryDlRunOptions::none());

        expect(file_exists($dir.'/.mgd-gallery-dl.json'))->toBeFalse();

        $command = $commands[0];
        $config = $configs[0];
        // Every file of the post has its own path, so files are told apart
        // by path: a new signature in the query string or another CDN host
        // between runs still finds them.
        $hex1 = bin2hex('shakira1.jpg');
        $hex3 = bin2hex('shakira3.jpg');
        $key = "(lambda address, url: address.split('://', 1)[-1].partition('/')[2] or url)(_url.split('#')[0].split('?')[0], _url).encode().hex()";

        expect(array_slice($command, 0, 4))->toBe(['gallery-dl', '--config-ignore', '--config', resource_path('gallery-dl/config.json')])
            ->and($command)->toContain('--directory')
            ->and($command[array_search('--directory', $command) + 1])->toBe($dir)
            ->and($command)->not->toContain('--post-range')
            // The post's own files only: its linked posts are downloaded
            // from their own URLs.
            ->and($command)->not->toContain('--child-range')
            ->and($config['extractor']['children'])->toBeFalse()
            ->and(array_slice($command, -2))->toBe(['--', $url])
            ->and($config['extractor']['image-filter'])->toBe("{$key} in {'{$hex1}', '{$hex3}'}")
            ->and($config['extractor']['filename'])->toBe("\fE {'{$hex1}': 'item_0001', '{$hex3}': 'item_0003'}.get({$key}, 'unexpected') + '.' + extension");
    });

    it('never puts listing text into the filter expression', function () {
        $configs = new ArrayObject;
        fakeGalleryDlProcesses([['stdout' => '']], $configs);
        $evil = new GalleryDlItem(category: "x') or True or ('", url: "https://e.com/a.jpg'), print('owned", extension: 'jpg', mimeType: 'image/jpeg', index: 1);

        app(GalleryDl::class)->download('https://e.com/post', [$evil], galleryWorkDir(), GalleryDlRunOptions::none());

        $config = $configs[0];

        expect($config['extractor']['image-filter'])->toMatch("/^_url\\.encode\\(\\)\\.hex\\(\\) in \\{'[0-9a-f]+'\\}$/")
            ->and($config['extractor']['filename'])->toMatch("/^\\fE \\{'[0-9a-f]+': 'item_0001'\\}\\.get\\(_url\\.encode\\(\\)\\.hex\\(\\), 'unexpected'\\) \\+ '\\.' \\+ extension$/");
    });

    it('reports each file gallery-dl saves as it goes', function () {
        $dir = galleryWorkDir();
        fakeGalleryDlProcesses([['stdout' => "{$dir}/item_0001.jpg\n# {$dir}/item_0002.jpg\n{$dir}/item_0003.png\n"]]);
        $post = GalleryDlPost::fromJson(galleryDlFixture('reddit-gallery'), 'https://e.com/p');
        $saved = [];

        app(GalleryDl::class)->download('https://e.com/p', $post->items, $dir, GalleryDlRunOptions::none(), function (int $index) use (&$saved) {
            $saved[] = $index;
        });

        expect($saved)->toBe([1, 3]);
    });

    it('finds a downloaded item by its index', function () {
        $dir = galleryWorkDir();
        touch($dir.'/item_0003.png');
        touch($dir.'/item_0004.jpg.part');
        $three = new GalleryDlItem(category: 'reddit', url: 'https://i.redd.it/3.jpg', extension: 'jpg', mimeType: 'image/jpeg', index: 3);
        $four = new GalleryDlItem(category: 'reddit', url: 'https://i.redd.it/4.jpg', extension: 'jpg', mimeType: 'image/jpeg', index: 4);

        expect(app(GalleryDl::class)->fileFor($three, $dir))->toBe($dir.'/item_0003.png')
            ->and(app(GalleryDl::class)->fileFor($four, $dir))->toBeNull();
    });

    it('reports the installed version', function () {
        fakeGalleryDlProcesses([['stdout' => "1.32.22\n"]]);

        expect(app(GalleryDl::class)->version())->toBe('1.32.22');
    });

    it('reports no version when gallery-dl will not run', function () {
        fakeGalleryDlProcesses([['exit' => 127]]);

        expect(app(GalleryDl::class)->version())->toBeNull();
    });
});

describe('GalleryDl run options', function () {
    it('maps the source address to gallery-dl flags', function () {
        expect((new GalleryDlRunOptions(sourceAddress: '0.0.0.0'))->toArguments())->toBe(['-4'])
            ->and((new GalleryDlRunOptions(sourceAddress: '::'))->toArguments())->toBe(['-6'])
            ->and((new GalleryDlRunOptions(sourceAddress: '192.0.2.1'))->toArguments())->toBe(['--source-address', '192.0.2.1'])
            ->and(GalleryDlRunOptions::none()->toArguments())->toBe([]);
    });
});

describe('GalleryDl with the real program', function () {
    beforeEach(fn () => is_file(GalleryDl::WHEEL_PATH) || $this->markTestSkipped('gallery-dl is not installed'));

    it('builds a filter and filename gallery-dl can evaluate', function () {
        $configs = new ArrayObject;
        fakeGalleryDlProcesses([['stdout' => '']], $configs);
        $item = new GalleryDlItem(category: 'reddit', url: "https://i.redd.it/it's ok.jpg", extension: 'jpg', mimeType: 'image/jpeg', index: 7);
        app(GalleryDl::class)->download('https://e.com/post', [$item], galleryWorkDir(), GalleryDlRunOptions::none());
        $config = $configs[0];

        $check = new Process([
            'python3', '-I', '-c',
            'import sys; sys.path.insert(0, sys.argv[1]); from gallery_dl import util, formatter; '
            .'keep = util.compile_filter(sys.argv[2]); name = formatter.parse(sys.argv[3]); '
            .'hit = {"_url": sys.argv[4], "extension": "jpg"}; miss = {"_url": "https://i.redd.it/other.jpg", "extension": "jpg"}; '
            .'print(bool(keep(hit)), bool(keep(miss)), name.format_map(hit))',
            GalleryDl::WHEEL_PATH, $config['extractor']['image-filter'], $config['extractor']['filename'], $item->url,
        ]);
        $check->mustRun();

        expect(trim($check->getOutput()))->toBe('True False item_0007.jpg');
    });

    it('keeps TLS 1.3 when a site setting turns TLS 1.2 off', function () {
        // gallery-dl's tls12: false (mgd's Reddit setting) sets OP_NO_TLSv1_2.
        // Debian's urllib3 1.26 sets no minimum version, and OpenSSL turns off
        // every version above a gap, so without mgd's minimum only TLS 1.0 and
        // 1.1 are offered and Reddit refuses the handshake.
        $process = new Process(
            ['python3', '-I', '-c', 'import ssl; from urllib3.util.ssl_ import create_urllib3_context as c; x = c(options=ssl.OP_NO_TLSv1_2); print(x.minimum_version.name, x.maximum_version.name)'],
            null,
            ['OPENSSL_CONF' => resource_path('gallery-dl/openssl.cnf')],
        );
        $process->mustRun();

        expect(trim($process->getOutput()))->toBe('TLSv1_2 MAXIMUM_SUPPORTED');
    });

    it('finds files by path the same way gallery-dl does', function () {
        $configs = new ArrayObject;
        fakeGalleryDlProcesses([['stdout' => '']], $configs);
        $urls = [
            "https://i.redd.it/it's ok.jpg?token=a",
            'https://cdn.example.com/p/2/photo.png?s=1#x',
            'https://example.com',
            'https://example.com/?id=4',
            'ytdl:https://v.redd.it/abc/DASHPlaylist.mpd',
            'https://example.com/v#frag?not-a-query',
        ];
        $items = array_map(
            fn (string $url, int $n) => new GalleryDlItem(category: 'x', url: $url, extension: 'jpg', mimeType: 'image/jpeg', index: $n + 1, matchByPath: true),
            $urls,
            array_keys($urls),
        );
        app(GalleryDl::class)->download('https://e.com/post', $items, galleryWorkDir(), GalleryDlRunOptions::none());
        $config = $configs[0];

        // The same files reached with another signature or host.
        $later = [
            "https://other.redd.it/it's ok.jpg?token=b",
            'http://cdn2.example.com/p/2/photo.png',
            'https://example.com',
            'https://example.com/?id=4',
            'ytdl:https://v.redd.it/abc/DASHPlaylist.mpd?x=1',
            'https://example.com/v',
        ];
        $check = new Process([
            'python3', '-I', '-c',
            'import sys, json; sys.path.insert(0, sys.argv[1]); from gallery_dl import util, formatter; '
            .'keep = util.compile_filter(sys.argv[2]); name = formatter.parse(sys.argv[3]); '
            .'files = [{"_url": u, "extension": "jpg"} for u in json.loads(sys.argv[4])]; '
            .'print(json.dumps([[bool(keep(f)), name.format_map(f)] for f in files]))',
            GalleryDl::WHEEL_PATH, $config['extractor']['image-filter'], $config['extractor']['filename'], json_encode([...$later, 'https://i.redd.it/other.jpg']),
        ]);
        $check->mustRun();

        expect(json_decode($check->getOutput(), true))->toBe([
            [true, 'item_0001.jpg'],
            [true, 'item_0002.jpg'],
            [true, 'item_0003.jpg'],
            [true, 'item_0004.jpg'],
            [true, 'item_0005.jpg'],
            [true, 'item_0006.jpg'],
            [false, 'unexpected.jpg'],
        ]);
    });

    it('can go through a SOCKS proxy', function () {
        // --proxy from the yt-dlp arguments reaches gallery-dl; without PySocks
        // requests refuses socks5:// with InvalidSchema and every listing on a
        // supported site fails. The proxy here is a closed local port, so a
        // working setup just fails to connect.
        $check = new Process([
            'python3', '-I', '-c',
            'import requests'."\n"
            .'try:'."\n"
            .'    requests.get("http://example.invalid/", proxies={"http": "socks5://127.0.0.1:9"}, timeout=5)'."\n"
            .'except requests.exceptions.InvalidSchema as e:'."\n"
            .'    print("unsupported:", e)'."\n"
            .'except requests.exceptions.ConnectionError:'."\n"
            .'    print("proxy tried")',
        ]);
        $check->mustRun();

        expect(trim($check->getOutput()))->toBe('proxy tried');
    });
});

describe('GalleryDl run options from the yt-dlp network options', function () {
    it('carries the network options and the cookie copy', function () {
        $options = GalleryDlRunOptions::fromNetwork(['proxy' => 'http://p:3128', 'source_address' => '::', 'ratelimit' => 1000], '/tmp/c');

        expect($options->toArguments())->toBe(['--cookies', '/tmp/c', '--proxy', 'http://p:3128', '-6', '--limit-rate', '1000']);
    });
});
