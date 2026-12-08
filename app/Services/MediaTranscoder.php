<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Re-encodes a video to a target codec (H.264 or HEVC) + AAC audio, in a
 * faststarted mp4. Supports software (libx264/libx265), VAAPI (Intel/AMD) and
 * NVENC (NVIDIA) hardware encoding. Used by `media:reencode` for compatibility
 * re-encodes (non-baseline codec -> h264) and size-optimisation (h264 -> hevc).
 */
class MediaTranscoder
{
    /**
     * Transcode $inputPath into $outputPath (mp4). Returns false on failure
     * (and removes any partial output).
     *
     * @param  string  $targetVideo  'h264' | 'hevc'
     * @param  string  $accel  'none' | 'vaapi' | 'nvenc'
     */
    public function transcode(string $inputPath, string $outputPath, string $targetVideo, string $accel = 'none', ?int $crf = null): bool
    {
        $process = new Process($this->command($inputPath, $outputPath, $targetVideo, $accel, $crf));
        $process->setTimeout((float) config('mgd.timeouts.reencode', 21600));
        $process->run();

        if (! $process->isSuccessful() || ! is_file($outputPath) || filesize($outputPath) === 0) {
            @unlink($outputPath);
            Log::warning('Transcode failed', [
                'input' => $inputPath,
                'codec' => $targetVideo,
                'accel' => $accel,
                'error' => substr($process->getErrorOutput(), -2000),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Build the ffmpeg argv for the requested target and acceleration.
     *
     * @return list<string>
     */
    public function command(string $input, string $output, string $targetVideo, string $accel, ?int $crf): array
    {
        // One quality value (lower = better/larger) with the same per-codec
        // default on every path: -crf (software), -cq (NVENC) and
        // -global_quality (VAAPI).
        $quality = (string) ($crf ?? ($targetVideo === 'hevc' ? 26 : 21));

        if ($accel === 'vaapi') {
            $device = (string) config('mgd.transcode.vaapi_device', '/dev/dri/renderD128');
            $encoder = $targetVideo === 'hevc' ? 'hevc_vaapi' : 'h264_vaapi';

            return array_merge([
                'ffmpeg', '-y',
                '-hwaccel', 'vaapi', '-hwaccel_device', $device, '-hwaccel_output_format', 'vaapi',
                '-i', $input,
                '-map', '0:v:0?', '-map', '0:a:0?',
                '-vf', 'format=nv12|vaapi,hwupload',
                // The CRF value is passed 1:1 as the VAAPI quality. With no
                // -rc_mode or -qp, ffmpeg picks ICQ (the driver's CRF-like
                // constant-quality mode, which Intel's iHD driver has) and
                // falls back to CQP with QP = this value where the driver
                // has no ICQ (e.g. AMD's Mesa driver). The 0-51 scale is the
                // same, but the result isn't: on Intel, ICQ at a given number
                // gave roughly libx264/libx265's file size at that CRF with
                // somewhat lower quality, while CQP at the same number gave
                // files up to ~1.7x larger. See docs/CONFIGURATION.md.
                '-c:v', $encoder, '-global_quality', $quality,
            ], $this->tail($targetVideo, $output));
        }

        if ($accel === 'nvenc') {
            $encoder = $targetVideo === 'hevc' ? 'hevc_nvenc' : 'h264_nvenc';

            return array_merge([
                // Decode on the GPU (NVDEC) too: 15-85% faster than CPU decode
                // at 1080p. The frames are copied back to system memory (no
                // -hwaccel_output_format cuda), so ffmpeg still falls back to
                // CPU decoding for input NVDEC can't handle (e.g. H.264
                // 10-bit/4:2:2/4:4:4, ProRes), still autorotates phone video,
                // and -pix_fmt yuv420p still gives 8-bit 4:2:0. Keeping the
                // frames on the GPU was only up to ~20% faster again, but failed
                // on those inputs and when the decoder restarted mid-stream,
                // and ignored the rotation.
                'ffmpeg', '-y', '-hwaccel', 'cuda', '-i', $input,
                '-map', '0:v:0?', '-map', '0:a:0?',
                '-c:v', $encoder, '-preset', 'p5', '-rc', 'vbr', '-cq', $quality, '-pix_fmt', 'yuv420p',
            ], $this->tail($targetVideo, $output));
        }

        // Software encode.
        $encoder = $targetVideo === 'hevc' ? 'libx265' : 'libx264';

        return array_merge([
            'ffmpeg', '-y', '-i', $input,
            '-map', '0:v:0?', '-map', '0:a:0?',
            '-c:v', $encoder, '-crf', $quality, '-preset', 'medium', '-pix_fmt', 'yuv420p',
        ], $this->tail($targetVideo, $output));
    }

    /**
     * Shared output tail: HEVC-in-mp4 tag (broad player compatibility), AAC
     * audio, faststart, then the output path.
     *
     * @return list<string>
     */
    private function tail(string $targetVideo, string $output): array
    {
        $args = [];
        if ($targetVideo === 'hevc') {
            $args[] = '-tag:v';
            $args[] = 'hvc1';
        }

        return array_merge($args, [
            '-c:a', 'aac', '-b:a', '192k',
            '-movflags', '+faststart',
            $output,
        ]);
    }
}
