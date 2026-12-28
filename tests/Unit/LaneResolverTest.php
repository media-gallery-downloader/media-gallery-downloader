<?php

use App\Services\Line\LaneResolver;
use App\Services\Line\SiteLimits;
use App\Services\Sites\SiteResolver;
use App\Settings\MaintenanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('uses the defaults for a link no site covers', function () {
    $lane = (new LaneResolver)->forUrl('https://www.vimeo.com/1');
    expect($lane->key)->toBe('host:vimeo.com')->and($lane->name)->toBe('vimeo.com')
        ->and($lane->limits)->toEqual(new SiteLimits(1, 10, 100));
});

it('puts short links and subdomains of an unlisted site on one lane', function (string $url) {
    expect((new LaneResolver)->forUrl($url)->key)->toBe('host:youtube.com');
})->with(['https://youtu.be/a', 'https://www.youtube.com/watch?v=a', 'https://music.youtube.com/watch?v=a']);

it('puts a subdomain of a short-link domain on the main domain\'s lane', function () {
    expect((new LaneResolver)->forUrl('https://i.redd.it/a.jpg')->key)->toBe('host:reddit.com');
});

it('gives a link without a host a lane too', function (string $url) {
    $lane = (new LaneResolver)->forUrl($url);
    expect($lane->key)->toBe('host:')->and($lane->name)->toBe('');
})->with(['not a url', '', 'http:///nothing']);

it('uses a site\'s own limits, and the default for each one left empty', function () {
    $site = makeSite('YouTube', ['youtube.com'], ['simultaneous_downloads' => 2]);
    $lane = (new LaneResolver)->forUrl('https://youtube.com/watch?v=a');
    expect($lane->key)->toBe("site:{$site->id}")->and($lane->name)->toBe('YouTube')
        ->and($lane->limits)->toEqual(new SiteLimits(2, 10, 100));
});

it('picks a wait between the two ends', function () {
    $waits = array_map(fn () => (new SiteLimits(1, 10, 12))->randomWait(), range(1, 200));
    expect(array_values(array_unique($waits)))->toEqualCanonicalizing([10, 11, 12]);
});

it('gives a fixed wait when both ends are the same', fn () => expect((new SiteLimits(1, 7, 7))->randomWait())->toBe(7));

it('takes the larger end as the longest wait when they are the wrong way round', function () {
    expect((new SiteLimits(1, 9, 3))->randomWait())->toBe(9);
});

it('puts a short link on the lane of the site that covers the main domain', function () {
    $site = makeSite('YouTube', ['youtube.com']);

    expect((new LaneResolver)->forUrl('https://youtu.be/a')->key)->toBe("site:{$site->id}");
});

it('does not give the main domain to a site that lists only a short-link domain', function () {
    makeSite('Short links', ['youtu.be']);

    expect((new LaneResolver)->forUrl('https://youtube.com/watch?v=a')->key)->toBe('host:youtube.com');
});

it('keeps a host that is not a valid domain on its own lane', function () {
    $lane = (new LaneResolver)->forUrl('https://My_Videos.example.com/1');

    expect($lane->key)->toBe('host:my_videos.example.com')->and($lane->name)->toBe('my_videos.example.com');
});

it('takes each of a site\'s own limits from its own column', function () {
    $site = makeSite('YouTube', ['youtube.com'], ['simultaneous_downloads' => 3, 'wait_min' => 5, 'wait_max' => 30]);

    expect(SiteLimits::for($site))->toEqual(new SiteLimits(3, 5, 30));
});

it('follows the default settings', function () {
    $settings = app(MaintenanceSettings::class);
    $settings->download_simultaneous = 4;
    $settings->download_wait_min = 20;
    $settings->download_wait_max = 40;
    $settings->save();

    expect(SiteLimits::for(null))->toEqual(new SiteLimits(4, 20, 40));
});

it('looks for the site of each host once', function () {
    $site = makeSite('Clips', ['clips.example']);
    $this->partialMock(SiteResolver::class, fn ($sites) => $sites->shouldReceive('match')->times(3)->passthru());
    $resolver = new LaneResolver;

    $keys = array_map(fn (string $url): string => $resolver->forUrl($url)->key, [
        'https://clips.example/1', 'https://CLIPS.example/2', 'http://clips.example:8080/3',
        'https://new.clips.example/1',
        'https://other.example/1', 'https://other.example/2',
    ]);

    expect($keys)->toBe([...array_fill(0, 4, "site:{$site->id}"), 'host:other.example', 'host:other.example']);
});
