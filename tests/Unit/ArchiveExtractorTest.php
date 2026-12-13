<?php

use App\Services\Upload\ArchiveExtractor;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

describe('ArchiveExtractor size guard', function () {
    beforeEach(function () {
        $this->workDir = sys_get_temp_dir().'/mgd_archive_'.uniqid();
        mkdir($this->workDir, 0755, true);
    });

    afterEach(function () {
        if (is_dir($this->workDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->workDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->workDir);
        }
    });

    it('rejects a zip whose uncompressed contents exceed the cap', function () {
        $zipPath = $this->workDir.'/big.zip';
        $extractDir = $this->workDir.'/out';
        mkdir($extractDir);

        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('big.bin', str_repeat('A', 50_000)); // 50 KB uncompressed
        $zip->close();

        config(['mgd.downloads.max_archive_bytes' => 1_000]); // 1 KB cap

        expect(fn () => (new ArchiveExtractor)->extract($zipPath, $extractDir))
            ->toThrow(Exception::class, 'maximum allowed uncompressed size');
    })->skip(! class_exists(ZipArchive::class), 'ext-zip not available');

    it('allows a zip within the cap (or when unlimited)', function () {
        $zipPath = $this->workDir.'/ok.zip';
        $extractDir = $this->workDir.'/out';
        mkdir($extractDir);

        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('small.txt', 'hello');
        $zip->close();

        config(['mgd.downloads.max_archive_bytes' => 0]); // unlimited

        (new ArchiveExtractor)->extract($zipPath, $extractDir);

        expect(file_exists($extractDir.'/small.txt'))->toBeTrue();
    })->skip(! class_exists(ZipArchive::class), 'ext-zip not available');
});

// unar keeps symlinks that point outside the extraction folder, and it picks
// the format from the contents, so a tar renamed .rar takes the unar path.
describe('ArchiveExtractor symlinks', function () {
    beforeEach(function () {
        $this->workDir = sys_get_temp_dir().'/mgd_archive_'.uniqid();
        $this->outside = $this->workDir.'/outside';
        $this->source = $this->workDir.'/source';
        $this->extractDir = $this->workDir.'/out';
        mkdir($this->outside, 0755, true);
        mkdir($this->source);
        mkdir($this->extractDir);
        file_put_contents($this->outside.'/secret.env', 'APP_KEY=secret');
        file_put_contents($this->source.'/video.mp4', 'video');
        symlink($this->outside, $this->source.'/folder');
        symlink('../../outside/secret.env', $this->source.'/stolen.mp4');
        $this->archive = $this->workDir.'/upload.rar';
    });

    afterEach(function () {
        // Laravel's deleteDirectory() removes a symlink without following it.
        File::deleteDirectory($this->workDir);
    });

    $tar = function (string ...$args): void {
        $process = new Process(['tar', ...$args]);
        $process->mustRun();
    };

    $linksIn = function (string $dir): array {
        $links = [];
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink()) {
                $links[] = substr($item->getPathname(), strlen($dir) + 1);
            }
        }

        return $links;
    };

    $missingTools = fn () => (new ExecutableFinder)->find('unar') === null
        || (new ExecutableFinder)->find('tar') === null;

    it('drops the symlinks an archive brings and keeps its files', function () use ($tar, $linksIn) {
        $tar('-cf', $this->archive, '-C', $this->source, 'video.mp4', 'folder', 'stolen.mp4');

        (new ArchiveExtractor)->extract($this->archive, $this->extractDir);

        expect($linksIn($this->extractDir))->toBe([])
            ->and(file_get_contents($this->extractDir.'/video.mp4'))->toBe('video')
            ->and(file_get_contents($this->outside.'/secret.env'))->toBe('APP_KEY=secret');
    })->skip($missingTools, 'unar or tar not installed');

    it('drops them when the extraction fails too', function () use ($tar, $linksIn) {
        // A file under the linked folder makes unar give up part way.
        mkdir($this->workDir.'/more/folder', 0755, true);
        file_put_contents($this->workDir.'/more/folder/escape.txt', 'escaped');
        $tar('-cf', $this->archive, '-C', $this->source, 'folder', 'stolen.mp4');
        $tar('-rf', $this->archive, '-C', $this->workDir.'/more', 'folder/escape.txt');

        expect(fn () => (new ArchiveExtractor)->extract($this->archive, $this->extractDir))
            ->toThrow(Exception::class, 'Failed to extract RAR archive');

        expect($linksIn($this->extractDir))->toBe([])
            ->and(file_exists($this->outside.'/escape.txt'))->toBeFalse();
    })->skip($missingTools, 'unar or tar not installed');
});
