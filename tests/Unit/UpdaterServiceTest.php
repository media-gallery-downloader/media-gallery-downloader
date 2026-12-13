<?php

use App\Services\GalleryDl\GalleryDl;
use App\Services\UpdaterService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

describe('UpdaterService', function () {
    describe('checkAndUpdateYtdlp', function () {
        it('returns a boolean', function () {
            $service = new UpdaterService;

            // This will check the actual yt-dlp installation
            $result = $service->checkAndUpdateYtdlp();

            // Result depends on whether yt-dlp is installed and has network
            expect($result)->toBeBool();
        });
    });

    describe('installBinaryInPlace', function () {
        it('overwrites an existing binary in place instead of replacing the file', function () {
            // Regression guard for the deno (and yt-dlp) update permission bug:
            // the install MUST overwrite the existing file's contents (same
            // inode) rather than mv/replace it, because the parent directory is
            // not writable by the app user in production.
            $dir = sys_get_temp_dir().'/mgd_updater_'.uniqid();
            mkdir($dir, 0755, true);

            $source = $dir.'/new-binary';
            $dest = $dir.'/installed-binary';
            file_put_contents($source, "#!/bin/sh\necho new\n");
            file_put_contents($dest, "#!/bin/sh\necho old\n");
            chmod($dest, 0755);

            $originalInode = fileinode($dest);

            $service = new UpdaterService;
            $method = new ReflectionMethod($service, 'installBinaryInPlace');
            $method->setAccessible(true);

            $result = $method->invoke($service, $source, $dest);

            expect($result)->toBeTrue()
                ->and(file_get_contents($dest))->toBe("#!/bin/sh\necho new\n")
                ->and(fileinode($dest))->toBe($originalInode) // overwritten in place, not mv'd
                ->and(is_executable($dest))->toBeTrue();

            @unlink($source);
            @unlink($dest);
            @rmdir($dir);
        })->skip(! str_contains(strtolower(PHP_OS), 'linux') && PHP_OS !== 'Darwin', 'Requires a POSIX filesystem');
    });

    // The image ships for linux/amd64 and linux/arm64, so the in-app Deno
    // updater must fetch the build matching the machine it runs on.
    describe('denoArchitecture', function () {
        it('maps the machine name to the Deno release architecture', function (string $machine, string $expected) {
            expect((new UpdaterService)->denoArchitecture($machine))->toBe($expected);
        })->with([
            'x86_64' => ['x86_64', 'x86_64'],
            'amd64' => ['amd64', 'x86_64'],
            'AMD64' => ['AMD64', 'x86_64'],
            'aarch64' => ['aarch64', 'aarch64'],
            'arm64' => ['arm64', 'aarch64'],
            'padded aarch64' => [" aarch64\n", 'aarch64'],
        ]);

        it('returns null when Deno has no Linux build for the machine', function (string $machine) {
            expect((new UpdaterService)->denoArchitecture($machine))->toBeNull();
        })->with(['armv7l', 'i686', 'riscv64', 's390x', 'ppc64le', '']);

        it('defaults to the machine PHP is running on', function () {
            $service = new UpdaterService;

            expect($service->denoArchitecture())->toBe($service->denoArchitecture(php_uname('m')));
        });
    });

    describe('denoDownloadUrl', function () {
        it('points at the latest release asset for the architecture', function (string $machine, string $asset) {
            expect((new UpdaterService)->denoDownloadUrl($machine))
                ->toBe('https://github.com/denoland/deno/releases/latest/download/'.$asset);
        })->with([
            'amd64' => ['x86_64', 'deno-x86_64-unknown-linux-gnu.zip'],
            'arm64' => ['aarch64', 'deno-aarch64-unknown-linux-gnu.zip'],
        ]);

        it('returns null when Deno has no Linux build for the machine', function () {
            expect((new UpdaterService)->denoDownloadUrl('armv7l'))->toBeNull();
        });
    });

    describe('gallery-dl', function () {
        $pypi = fn (string $version = '1.32.23', string $sha = 'abc123') => [
            'info' => ['version' => $version],
            'urls' => [
                ['packagetype' => 'sdist', 'url' => "https://files.example/gallery_dl-{$version}.tar.gz", 'digests' => ['sha256' => 'sdist-sha']],
                ['packagetype' => 'bdist_wheel', 'url' => "https://files.example/gallery_dl-{$version}-py3-none-any.whl", 'digests' => ['sha256' => $sha]],
            ],
        ];

        it('reads the latest gallery-dl wheel from PyPI', function () use ($pypi) {
            Http::fake(['pypi.org/pypi/gallery-dl/json' => Http::response($pypi())]);

            expect((new UpdaterService)->galleryDlLatestRelease())->toBe([
                'version' => '1.32.23',
                'url' => 'https://files.example/gallery_dl-1.32.23-py3-none-any.whl',
                'sha256' => 'abc123',
            ]);
        });

        it('has no release when PyPI does not answer', function () {
            Http::fake(['pypi.org/*' => Http::response('', 503)]);

            expect((new UpdaterService)->galleryDlLatestRelease())->toBeNull();
        });

        it('refuses a gallery-dl download whose checksum does not match', function () use ($pypi) {
            Http::fake(['pypi.org/pypi/gallery-dl/json' => Http::response($pypi(sha: str_repeat('0', 64)))]);
            $service = new class extends UpdaterService
            {
                public bool $installed = false;

                protected function downloadFile(string $url, string $destination): bool
                {
                    return file_put_contents($destination, 'not the published wheel') !== false;
                }

                protected function installBinaryInPlace(string $sourcePath, string $destPath): bool
                {
                    $this->installed = true;

                    return true;
                }
            };

            expect($service->downloadAndInstallGalleryDl())->toBeFalse()
                ->and($service->installed)->toBeFalse()
                ->and(glob(storage_path('app/temp/gallerydl_update_*')))->toBe([]);
        });

        it('refuses a wheel that does not run here', function () use ($pypi) {
            $content = 'pretend wheel';
            Http::fake(['pypi.org/pypi/gallery-dl/json' => Http::response($pypi(sha: hash('sha256', $content)))]);
            $service = new class extends UpdaterService
            {
                public bool $installed = false;

                protected function downloadFile(string $url, string $destination): bool
                {
                    return file_put_contents($destination, 'pretend wheel') !== false;
                }

                // What the downloaded wheel reports when imported: nothing (it
                // failed to import under this Python).
                protected function wheelVersion(string $wheelPath): ?string
                {
                    return null;
                }

                protected function installBinaryInPlace(string $sourcePath, string $destPath): bool
                {
                    $this->installed = true;

                    return true;
                }
            };

            expect($service->downloadAndInstallGalleryDl())->toBeFalse()
                ->and($service->installed)->toBeFalse();
        });

        it('reports gallery-dl as current without downloading when it is', function () use ($pypi) {
            Http::fake(['pypi.org/pypi/gallery-dl/json' => Http::response($pypi('1.32.22'))]);
            app()->instance(GalleryDl::class, new GalleryDl(
                fn (array $command): Process => new Process([PHP_BINARY, '-r', 'echo "1.32.22\n";'])
            ));
            $service = new class extends UpdaterService
            {
                public bool $downloaded = false;

                protected function downloadFile(string $url, string $destination): bool
                {
                    $this->downloaded = true;

                    return false;
                }
            };

            expect($service->checkAndUpdateGalleryDl())->toBeTrue()
                ->and($service->downloaded)->toBeFalse();
        });
    });

    describe('downloadAndInstallDeno', function () {
        it('fails without downloading anything on an unsupported architecture', function () {
            Log::spy();

            $service = new class extends UpdaterService
            {
                public function denoArchitecture(?string $machine = null): ?string
                {
                    return null;
                }
            };

            expect($service->downloadAndInstallDeno())->toBeFalse();

            Log::shouldHaveReceived('warning')
                ->once()
                ->withArgs(fn (string $message) => str_contains($message, 'no Linux release build for machine architecture'));
        });
    });
});
