<?php

namespace Tests;

use App\Services\GalleryDl\GalleryDl;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Symfony\Component\Process\Process;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every download asks gallery-dl first. Unless a test fakes it
        // (fakeGalleryDlProcesses()), gallery-dl reports each URL as
        // unsupported, so downloads take the yt-dlp path and no test reaches
        // a real site through gallery-dl.
        $this->app->instance(GalleryDl::class, new GalleryDl(
            fn (array $command): Process => new Process([PHP_BINARY, '-r', 'exit(64);'])
        ));
    }
}
