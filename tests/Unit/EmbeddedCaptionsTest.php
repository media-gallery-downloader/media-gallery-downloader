<?php

use App\Models\CaptionSource;
use App\Services\EmbeddedCaptions;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * An ffprobe stream entry for a subtitle track.
 *
 * @param  array<string, string>  $tags
 */
function subtitleStream(int $index, string $codec, array $tags = [], bool $forced = false): array
{
    return ['index' => $index, 'codec_name' => $codec, 'disposition' => ['forced' => (int) $forced], 'tags' => $tags];
}

describe('EmbeddedCaptions::tracks', function () {
    it('takes each text caption track, with its language and title', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'mov_text', ['language' => 'eng', 'handler_name' => 'English']),
            subtitleStream(3, 'subrip', ['language' => 'deu', 'title' => 'Deutsch']),
        ]]);

        expect($tracks)->toBe([
            ['index' => 2, 'language' => 'en', 'label' => 'English'],
            ['index' => 3, 'language' => 'de', 'label' => 'Deutsch'],
        ]);
    });

    it('skips picture-based subtitle tracks', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'hdmv_pgs_subtitle', ['language' => 'eng']),
            subtitleStream(3, 'dvd_subtitle', ['language' => 'fra']),
            subtitleStream(4, 'dvb_subtitle', ['language' => 'deu']),
            subtitleStream(5, 'webvtt', ['language' => 'spa']),
        ]]);

        expect(array_column($tracks, 'language'))->toBe(['es']);
    });

    it('reads the bibliographic language codes Matroska files often use', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'ass', ['language' => 'ger']),
            subtitleStream(3, 'ssa', ['language' => 'fre']),
            subtitleStream(4, 'subrip', ['language' => 'chi']),
        ]]);

        expect(array_column($tracks, 'language'))->toBe(['de', 'fr', 'zh']);
    });

    it('calls a track without a language undetermined', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'mov_text', ['language' => 'und']),
            subtitleStream(3, 'subrip'),
        ]]);

        expect(array_column($tracks, 'language'))->toBe(['und']);
    });

    it('leaves out the names muxers give tracks that have none', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'mov_text', ['language' => 'eng', 'handler_name' => 'SubtitleHandler']),
            subtitleStream(3, 'mov_text', ['language' => 'deu', 'handler_name' => 'Core Media Text']),
        ]]);

        expect(array_column($tracks, 'label'))->toBe([null, null]);
    });

    it('takes one track per language, preferring one that is not forced', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'subrip', ['language' => 'eng', 'title' => 'Signs'], forced: true),
            subtitleStream(3, 'subrip', ['language' => 'eng', 'title' => 'Full']),
            subtitleStream(4, 'subrip', ['language' => 'eng', 'title' => 'SDH']),
        ]]);

        expect($tracks)->toBe([['index' => 3, 'language' => 'en', 'label' => 'Full']]);
    });

    it('takes a forced track when it is the only one in its language', function () {
        $tracks = EmbeddedCaptions::tracks(['streams' => [
            subtitleStream(2, 'subrip', ['language' => 'eng'], forced: true),
        ]]);

        expect(array_column($tracks, 'index'))->toBe([2]);
    });

    it('takes nothing from a probe without streams', function () {
        expect(EmbeddedCaptions::tracks([]))->toBe([]);
    });
});

describe('EmbeddedCaptions::extract', function () {
    beforeEach(function () {
        $this->dir = storage_path('framework/testing/embedded-'.uniqid());
        File::ensureDirectoryExists($this->dir.'/out');
    });

    afterEach(fn () => File::deleteDirectory($this->dir));

    it('copies each text caption track out to a WebVTT file', function () {
        videoWithCaptions($this->dir.'/clip.mp4', [['eng', 'English', 'Hello there'], ['deu', 'Deutsch', 'Guten Tag']]);

        $captions = EmbeddedCaptions::extract($this->dir.'/clip.mp4', $this->dir.'/out');

        expect($captions)->toHaveCount(2)
            ->and($captions[0]->language)->toBe('en')
            ->and($captions[0]->label)->toBe('English')
            ->and($captions[0]->source)->toBe(CaptionSource::Embedded)
            ->and(file_get_contents($captions[0]->file))->toStartWith('WEBVTT')->toContain('Hello there')
            ->and($captions[1]->language)->toBe('de')
            ->and(file_get_contents($captions[1]->file))->toContain('Guten Tag')
            ->and(dirname($captions[1]->file))->toBe($this->dir.'/out');
    })->skip(! @is_executable(trim((string) shell_exec('command -v ffmpeg'))), 'ffmpeg not available');

    it('finds nothing in a video without caption tracks', function () {
        (new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=duration=1:size=64x48:rate=5', '-c:v', 'mpeg4', $this->dir.'/plain.mp4']))->mustRun();

        expect(EmbeddedCaptions::extract($this->dir.'/plain.mp4', $this->dir.'/out'))->toBe([]);
    })->skip(! @is_executable(trim((string) shell_exec('command -v ffmpeg'))), 'ffmpeg not available');

    it('finds nothing in a file ffprobe cannot read', function () {
        file_put_contents($this->dir.'/broken.mp4', 'not a video');

        expect(EmbeddedCaptions::extract($this->dir.'/broken.mp4', $this->dir.'/out'))->toBe([]);
    });
});
