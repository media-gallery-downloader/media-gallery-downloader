<?php

namespace App\Services;

use App\Services\GalleryDl\GalleryDl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class UpdaterService
{
    /**
     * Check for updates to yt-dlp and update if needed
     *
     * @return bool True if updated or already up-to-date, false if error
     */
    public function checkAndUpdateYtdlp(): bool
    {
        try {
            Log::info('Checking for yt-dlp updates');

            // Get the current version
            $versionProcess = new Process(['yt-dlp', '--version']);
            $versionProcess->run();

            if (! $versionProcess->isSuccessful()) {
                Log::warning('yt-dlp not found or not working properly. Attempting to install it.');

                return $this->installYtdlp();
            }

            $currentVersion = trim($versionProcess->getOutput());

            // Get the latest version from GitHub API (nightly builds)
            $response = Http::get('https://api.github.com/repos/yt-dlp/yt-dlp-nightly-builds/releases/latest');
            if (! $response->successful()) {
                Log::warning('Failed to check for yt-dlp updates: HTTP '.$response->status());

                return false;
            }

            $latestRelease = $response->json();
            $latestVersion = ltrim($latestRelease['tag_name'] ?? '', 'v');

            if (empty($latestVersion)) {
                Log::warning('Failed to parse latest version from GitHub response');

                return false;
            }

            // Compare versions
            if (version_compare($currentVersion, $latestVersion, '>=')) {
                Log::info("yt-dlp is up to date (version: {$currentVersion})");

                return true; // Already up to date
            }

            Log::info("Updating yt-dlp from version {$currentVersion} to {$latestVersion}");

            return $this->downloadAndInstallYtdlp();
        } catch (\Exception $e) {
            Log::error('Error updating yt-dlp: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Check for updates to Deno and update if needed
     *
     * @return bool True if updated or already up-to-date, false if error
     */
    public function checkAndUpdateDeno(): bool
    {
        try {
            Log::info('Checking for Deno updates');

            // Get the current version
            $versionProcess = new Process(['deno', '--version']);
            $versionProcess->run();

            if (! $versionProcess->isSuccessful()) {
                Log::warning('Deno not found or not working properly. Attempting to install it.');

                return $this->installDeno();
            }

            $output = $versionProcess->getOutput();
            $currentVersion = null;
            if (preg_match('/deno (\S+)/', $output, $matches)) {
                $currentVersion = $matches[1];
            }

            if (! $currentVersion) {
                Log::warning('Could not parse Deno version');

                return false;
            }

            // Get the latest version from GitHub API
            $response = Http::get('https://api.github.com/repos/denoland/deno/releases/latest');
            if (! $response->successful()) {
                Log::warning('Failed to check for Deno updates: HTTP '.$response->status());

                return false;
            }

            $latestRelease = $response->json();
            $latestVersion = ltrim($latestRelease['tag_name'] ?? '', 'v');

            if (empty($latestVersion)) {
                Log::warning('Failed to parse latest Deno version from GitHub response');

                return false;
            }

            // Compare versions
            if (version_compare($currentVersion, $latestVersion, '>=')) {
                Log::info("Deno is up to date (version: {$currentVersion})");

                return true; // Already up to date
            }

            Log::info("Updating Deno from version {$currentVersion} to {$latestVersion}");

            return $this->downloadAndInstallDeno();
        } catch (\Exception $e) {
            Log::error('Error updating Deno: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Install Deno
     *
     * @return bool True if installed successfully, false if error
     */
    private function installDeno(): bool
    {
        try {
            Log::info('Installing Deno...');

            return $this->downloadAndInstallDeno();
        } catch (\Exception $e) {
            Log::error('Error installing Deno: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Install a downloaded binary by overwriting an existing file's contents
     * in place.
     *
     * The runtime "app" user owns the target binaries (e.g. /usr/local/bin/deno
     * and /usr/local/bin/yt-dlp) but NOT their parent directory, which is
     * root-owned. `mv` and creating a brand-new file both require write access
     * to the directory and therefore fail with a permission error. Overwriting
     * the contents of the existing file only requires write access to the file
     * itself, which the app user has.
     */
    protected function installBinaryInPlace(string $sourcePath, string $destPath): bool
    {
        // Ensure the freshly downloaded binary is readable.
        @chmod($sourcePath, 0755);

        // Preferred path: copy contents into the existing file without touching
        // its mode/ownership. This overwrites in place (same inode), so it works
        // even when the parent directory is not writable by the current user.
        $copyProcess = new Process(['cp', '--no-preserve=mode,ownership', $sourcePath, $destPath]);
        $copyProcess->run();

        if (! $copyProcess->isSuccessful()) {
            Log::info('Standard copy failed, attempting direct file write...');

            $contents = @file_get_contents($sourcePath);
            if ($contents === false) {
                Log::warning('Failed to read downloaded binary: '.$sourcePath);

                return false;
            }

            if (@file_put_contents($destPath, $contents) === false) {
                Log::warning("Failed to install {$destPath}: permission denied. The binary may need to be updated manually or the container rebuilt.");

                return false;
            }
        }

        // Ensure the destination remains executable.
        $chmodProcess = new Process(['chmod', 'a+rx', $destPath]);
        $chmodProcess->run();

        if (! $chmodProcess->isSuccessful()) {
            Log::warning('Failed to mark binary executable: '.$chmodProcess->getErrorOutput());
            // Continue anyway; the file may already be executable.
        }

        return true;
    }

    /**
     * CPU part of Deno's Linux release target ("x86_64" or "aarch64") for the
     * given machine hardware name, which defaults to the machine PHP runs on
     * (php_uname('m')). Docker/Go-style names (amd64, arm64) are accepted too.
     *
     * @return string|null Null when Deno publishes no Linux build for it
     */
    public function denoArchitecture(?string $machine = null): ?string
    {
        return match (strtolower(trim($machine ?? php_uname('m')))) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
    }

    /**
     * Download URL of the latest Deno release for the given (default: this)
     * machine, or null when Deno publishes no Linux build for it.
     */
    public function denoDownloadUrl(?string $machine = null): ?string
    {
        $architecture = $this->denoArchitecture($machine);

        if ($architecture === null) {
            return null;
        }

        return "https://github.com/denoland/deno/releases/latest/download/deno-{$architecture}-unknown-linux-gnu.zip";
    }

    /**
     * Download and install the latest version of Deno built for this
     * machine's architecture
     */
    public function downloadAndInstallDeno(): bool
    {
        $downloadUrl = $this->denoDownloadUrl();

        if ($downloadUrl === null) {
            Log::warning('Cannot install Deno: no Linux release build for machine architecture "'.php_uname('m').'"');

            return false;
        }

        $denoPath = '/usr/local/bin/deno';
        $tempDir = storage_path('app/temp');
        $tempZip = $tempDir.'/deno_update_'.uniqid().'.zip';

        // Ensure temp directory exists
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        // Download the new version
        $downloadProcess = new Process([
            'curl',
            '-fsSL',
            $downloadUrl,
            '-o',
            $tempZip,
        ]);

        $downloadProcess->setTimeout(120); // 2 minute timeout
        $downloadProcess->run();

        if (! $downloadProcess->isSuccessful()) {
            Log::warning('Failed to download latest Deno: '.$downloadProcess->getErrorOutput());
            @unlink($tempZip);

            return false;
        }

        // Extract deno binary
        $extractProcess = new Process([
            'unzip',
            '-o',
            $tempZip,
            '-d',
            $tempDir,
        ]);
        $extractProcess->run();

        if (! $extractProcess->isSuccessful()) {
            Log::warning('Failed to extract Deno: '.$extractProcess->getErrorOutput());
            @unlink($tempZip);

            return false;
        }

        // Install the new binary by overwriting the existing file in place.
        // `mv` would fail here because /usr/local/bin is root-owned and not
        // writable by the app user, even though the app user owns the deno file.
        $extractedBinary = $tempDir.'/deno';
        if (! $this->installBinaryInPlace($extractedBinary, $denoPath)) {
            @unlink($tempZip);
            @unlink($extractedBinary);

            return false;
        }

        // Cleanup
        @unlink($tempZip);
        @unlink($extractedBinary);

        // Verify installation
        $verifyProcess = new Process([$denoPath, '--version']);
        $verifyProcess->run();

        if ($verifyProcess->isSuccessful()) {
            $output = $verifyProcess->getOutput();
            if (preg_match('/deno (\S+)/', $output, $matches)) {
                Log::info("Successfully updated Deno to version {$matches[1]}");
            } else {
                Log::info('Successfully updated Deno');
            }

            return true;
        } else {
            Log::warning('Deno was installed but verification failed: '.$verifyProcess->getErrorOutput());

            return false;
        }
    }

    /**
     * Download and install yt-dlp
     *
     * @return bool True if installed successfully, false if error
     */
    private function installYtdlp(): bool
    {
        try {
            Log::info('Installing yt-dlp...');

            $installPath = '/usr/local/bin/yt-dlp';
            $tempFile = storage_path('app/temp/ytdlp_install_'.uniqid());

            // Ensure temp directory exists
            if (! is_dir(dirname($tempFile))) {
                mkdir(dirname($tempFile), 0755, true);
            }

            // Download the latest nightly version
            $downloadProcess = new Process([
                'curl',
                '-fsSL',
                'https://github.com/yt-dlp/yt-dlp-nightly-builds/releases/latest/download/yt-dlp',
                '-o',
                $tempFile,
            ]);

            $downloadProcess->setTimeout(60); // 1 minute timeout
            $downloadProcess->run();

            if (! $downloadProcess->isSuccessful()) {
                Log::warning('Failed to download yt-dlp: '.$downloadProcess->getErrorOutput());
                @unlink($tempFile);

                return false;
            }

            // Install by overwriting the existing binary in place (see
            // installBinaryInPlace for why `mv` fails under the app user).
            if (! $this->installBinaryInPlace($tempFile, $installPath)) {
                @unlink($tempFile);

                return false;
            }

            @unlink($tempFile);

            // Verify installation
            $verifyProcess = new Process([$installPath, '--version']);
            $verifyProcess->run();

            if ($verifyProcess->isSuccessful()) {
                $version = trim($verifyProcess->getOutput());
                Log::info("Successfully installed yt-dlp version {$version}");

                return true;
            } else {
                Log::warning('yt-dlp was installed but verification failed: '.$verifyProcess->getErrorOutput());

                return false;
            }
        } catch (\Exception $e) {
            Log::error('Error installing yt-dlp: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Download and install the latest version of yt-dlp
     */
    public function downloadAndInstallYtdlp(): bool
    {
        // Find yt-dlp location
        $whichProcess = new Process(['which', 'yt-dlp']);
        $whichProcess->run();

        if (! $whichProcess->isSuccessful()) {
            Log::warning('Could not determine yt-dlp path');

            return $this->installYtdlp(); // Try fresh install
        }

        $ytdlpPath = trim($whichProcess->getOutput());
        $tempFile = storage_path('app/temp/ytdlp_update_'.uniqid());

        // Ensure temp directory exists
        if (! is_dir(dirname($tempFile))) {
            mkdir(dirname($tempFile), 0755, true);
        }

        // Download the new nightly version to a temporary file
        $downloadProcess = new Process([
            'curl',
            '-fsSL',
            'https://github.com/yt-dlp/yt-dlp-nightly-builds/releases/latest/download/yt-dlp',
            '-o',
            $tempFile,
        ]);

        $downloadProcess->setTimeout(60); // 1 minute timeout
        $downloadProcess->run();

        if (! $downloadProcess->isSuccessful()) {
            Log::warning('Failed to download latest yt-dlp: '.$downloadProcess->getErrorOutput());
            @unlink($tempFile);

            return false;
        }

        // Install by overwriting the existing binary in place (see
        // installBinaryInPlace for why `mv` fails under the app user).
        if (! $this->installBinaryInPlace($tempFile, $ytdlpPath)) {
            @unlink($tempFile);

            return false;
        }

        @unlink($tempFile);

        Log::info('Successfully updated yt-dlp');

        return true;
    }

    /**
     * The newest gallery-dl wheel on PyPI, where gallery-dl publishes its
     * releases. The image runs gallery-dl from that wheel (see GalleryDl).
     *
     * @return array{version: string, url: string, sha256: string}|null
     */
    public function galleryDlLatestRelease(): ?array
    {
        try {
            $response = Http::timeout(10)->get('https://pypi.org/pypi/gallery-dl/json');
        } catch (\Exception $e) {
            Log::warning('Failed to check for gallery-dl updates: '.$e->getMessage());

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Failed to check for gallery-dl updates: HTTP '.$response->status());

            return null;
        }

        $version = $response->json('info.version');
        foreach ($response->json('urls') ?? [] as $file) {
            if (($file['packagetype'] ?? null) === 'bdist_wheel'
                && empty($file['yanked'])
                && is_string($version) && $version !== ''
                && ! empty($file['url']) && ! empty($file['digests']['sha256'])) {
                return ['version' => $version, 'url' => $file['url'], 'sha256' => $file['digests']['sha256']];
            }
        }

        Log::warning('Failed to find a gallery-dl wheel in the PyPI response');

        return null;
    }

    /**
     * Check for a newer gallery-dl and install it if there is one
     *
     * @return bool True if updated or already up-to-date, false if error
     */
    public function checkAndUpdateGalleryDl(): bool
    {
        try {
            Log::info('Checking for gallery-dl updates');

            $currentVersion = app(GalleryDl::class)->version();
            $release = $this->galleryDlLatestRelease();
            if ($release === null) {
                return false;
            }

            if ($currentVersion === null) {
                Log::warning('gallery-dl not found or not working properly. Attempting to install it.');

                return $this->downloadAndInstallGalleryDl($release);
            }

            if (version_compare($currentVersion, $release['version'], '>=')) {
                Log::info("gallery-dl is up to date (version: {$currentVersion})");

                return true;
            }

            Log::info("Updating gallery-dl from version {$currentVersion} to {$release['version']}");

            return $this->downloadAndInstallGalleryDl($release);
        } catch (\Exception $e) {
            Log::error('Error updating gallery-dl: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Download and install the latest gallery-dl wheel. The download is
     * checked before it replaces anything: its SHA-256 must match the one
     * PyPI publishes, and the wheel must import under this Python and report
     * the release's version, so a broken download or a release this image
     * can't run leaves the working gallery-dl in place.
     *
     * @param  array{version: string, url: string, sha256: string}|null  $release
     */
    public function downloadAndInstallGalleryDl(?array $release = null): bool
    {
        $release ??= $this->galleryDlLatestRelease();
        if ($release === null) {
            return false;
        }

        $tempDir = storage_path('app/temp');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $tempWheel = $tempDir.'/gallerydl_update_'.uniqid().'.whl';

        try {
            if (! $this->downloadFile($release['url'], $tempWheel)) {
                Log::warning('Failed to download gallery-dl '.$release['version']);

                return false;
            }

            if (! hash_equals(strtolower($release['sha256']), (string) hash_file('sha256', $tempWheel))) {
                Log::warning('Refusing gallery-dl '.$release['version'].': its SHA-256 does not match the one PyPI publishes');

                return false;
            }

            $wheelVersion = $this->wheelVersion($tempWheel);
            if ($wheelVersion !== $release['version']) {
                Log::warning('Refusing gallery-dl '.$release['version'].': the downloaded wheel '
                    .($wheelVersion === null ? 'does not run under this Python' : "reports version {$wheelVersion}"));

                return false;
            }

            // Overwrite the wheel's contents in place (see installBinaryInPlace).
            if (! $this->installBinaryInPlace($tempWheel, GalleryDl::WHEEL_PATH)) {
                return false;
            }
        } finally {
            @unlink($tempWheel);
        }

        $installedVersion = app(GalleryDl::class)->version();
        if ($installedVersion !== $release['version']) {
            Log::warning('gallery-dl was installed but verification failed: it reports '.($installedVersion ?? 'nothing'));

            return false;
        }

        Log::info("Successfully updated gallery-dl to version {$installedVersion}");

        return true;
    }

    /** Download a URL to a file. */
    protected function downloadFile(string $url, string $destination): bool
    {
        $process = new Process(['curl', '-fsSL', $url, '-o', $destination]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            Log::warning('Download failed: '.$process->getErrorOutput());

            return false;
        }

        return true;
    }

    /**
     * The version a gallery-dl wheel reports when imported under this
     * machine's Python (the same way the gallery-dl wrapper runs it), or null
     * when it doesn't import.
     */
    protected function wheelVersion(string $wheelPath): ?string
    {
        $process = new Process([
            'python3', '-I', '-c',
            'import sys; sys.path.insert(0, sys.argv[1]); import gallery_dl; print(gallery_dl.version.__version__)',
            $wheelPath,
        ]);
        $process->setTimeout(30);
        $process->run();

        $version = trim($process->getOutput());

        return $process->isSuccessful() && $version !== '' ? $version : null;
    }
}
