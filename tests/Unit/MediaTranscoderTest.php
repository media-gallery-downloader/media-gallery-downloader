<?php

use App\Services\MediaTranscoder;

function cmd(string $target, string $accel, ?int $crf = null): array
{
    return (new MediaTranscoder)->command('in.mkv', 'out.mp4', $target, $accel, $crf);
}

/**
 * The value that follows $flag in an ffmpeg argv, or null when the flag is
 * absent.
 *
 * @param  list<string>  $argv
 */
function transcoderOption(array $argv, string $flag): ?string
{
    $i = array_search($flag, $argv, true);

    return $i === false ? null : ($argv[$i + 1] ?? null);
}

describe('MediaTranscoder::command', function () {
    it('software h264 uses libx264 + crf, faststart, no hvc1 tag', function () {
        $c = cmd('h264', 'none', 21);

        expect($c)->toContain('libx264')
            ->and($c)->toContain('-crf')->toContain('21')
            ->and($c)->toContain('+faststart')
            ->and($c)->not->toContain('hvc1');
    });

    it('software hevc uses libx265 + hvc1 tag', function () {
        $c = cmd('hevc', 'none');

        expect($c)->toContain('libx265')->toContain('-tag:v')->toContain('hvc1');
    });

    it('vaapi uses the vaapi encoder, hwupload filter and device', function () {
        $c = cmd('h264', 'vaapi');

        expect($c)->toContain('h264_vaapi')
            ->and($c)->toContain('-hwaccel')->toContain('vaapi')
            ->and($c)->toContain('format=nv12|vaapi,hwupload');
    });

    it('vaapi passes --crf as the encoder quality and leaves the rate-control mode to ffmpeg', function () {
        $c = cmd('hevc', 'vaapi', 24);

        expect(transcoderOption($c, '-global_quality'))->toBe('24')
            // An output option: it has to follow the input.
            ->and(array_search('-global_quality', $c, true))->toBeGreaterThan(array_search('-i', $c, true))
            // -rc_mode or -qp would pin CQP and stop ffmpeg picking the
            // driver's ICQ mode.
            ->and($c)->not->toContain('-rc_mode')
            ->and($c)->not->toContain('-qp');
    });

    it('uses the same per-codec quality default on every path when --crf is not given', function (string $accel, string $flag) {
        expect(transcoderOption(cmd('hevc', $accel), $flag))->toBe('26')
            ->and(transcoderOption(cmd('h264', $accel), $flag))->toBe('21');
    })->with([
        'software' => ['none', '-crf'],
        'nvenc' => ['nvenc', '-cq'],
        'vaapi' => ['vaapi', '-global_quality'],
    ]);

    it('nvenc uses the nvenc encoder + cq quality', function () {
        $c = cmd('hevc', 'nvenc', 24);

        expect($c)->toContain('hevc_nvenc')
            ->and($c)->toContain('-cq')->toContain('24')
            ->and($c)->toContain('hvc1');
    });

});
