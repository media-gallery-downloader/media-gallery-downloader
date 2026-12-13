<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Video Quality Preferences
    |--------------------------------------------------------------------------
    |
    | Define the preferred video quality and format for downloads.
    | These settings affect yt-dlp downloads.
    |
    */

    'video_quality' => [
        // Maximum resolution preference
        'max_height' => 1080,

        // Preferred format
        'format' => 'mp4',

        // Quality fallback chain
        'format_selector' => 'bestvideo[height<=1080]+bestaudio/best[height<=1080]/bestvideo[height<=720]+bestaudio/best[height<=720]/best',

        // Captions: embedded in the video as well as kept beside it, and the
        // site's own (speech-to-text, translations) when the uploader has
        // none. Which languages, and whether at all: Settings (see
        // YtDlpCaptions).
        'embed_subs' => true,
        'auto_subs' => true,
    ],

    // Per-site cookie files (Settings → Sites), one per site, written 0600.
    'cookies_path' => env('MGD_COOKIES_PATH') ?: storage_path('app/cookies'),

    // Database backups: created, listed, downloaded and pruned here.
    'backups_path' => env('MGD_BACKUPS_PATH') ?: storage_path('app/data/backups'),

    /*
    |--------------------------------------------------------------------------
    | Download Timeouts
    |--------------------------------------------------------------------------
    */

    'transcode' => [
        // VAAPI render node for hardware-accelerated re-encoding (media:reencode
        // --accel=vaapi). Requires /dev/dri passed into the container.
        'vaapi_device' => env('MGD_VAAPI_DEVICE', '/dev/dri/renderD128'),
    ],

    'timeouts' => [
        // One download (a yt-dlp run, or the direct-file fallback): 100 minutes.
        // Throttled CDNs serve around 100 KB/s, so a few hundred MB takes most
        // of an hour. Keep it below the $timeout of the jobs that download
        // (2 hours), so a slow download fails with its own error instead of
        // the worker being killed: tests/Unit/QueueTimeoutsTest.php checks.
        'download' => 6000,
        'metadata' => 120,  // 2 minutes for metadata fetching
        'reencode' => 21600, // 6 hours - re-encoding a large library file is slow

        // How old a temp file or directory is before cleanup deletes it as
        // abandoned: 2.5 hours. A job's temp directory keeps the modification
        // time of the moment the job started, so this has to stay above the
        // longest job $timeout (2 hours), or cleanup deletes a download that
        // is still running.
        'stale_temp' => 9000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Settings
    |--------------------------------------------------------------------------
    */

    'storage' => [
        'disk' => 'public',
        'media_path' => 'media',
        'thumbnail_path' => 'thumbnails',
    ],

    /*
    |--------------------------------------------------------------------------
    | Download Limits & Security
    |--------------------------------------------------------------------------
    |
    | block_private_hosts: refuse direct (HTTP) downloads from URLs that resolve
    |   to private/loopback/link-local/reserved IPs (SSRF protection - e.g. the
    |   cloud metadata endpoint or internal services on the Docker network).
    |   Disable only if you intentionally download from your own LAN.
    | max_download_bytes: hard cap on a single direct download (0 = unlimited).
    | max_archive_bytes: hard cap on total uncompressed size when extracting an
    |   uploaded archive (0 = unlimited) - guards against zip bombs.
    |
    */

    'downloads' => [
        'block_private_hosts' => env('MGD_BLOCK_PRIVATE_HOSTS', true),
        'max_download_bytes' => (int) env('MGD_MAX_DOWNLOAD_BYTES', 0),
        'max_archive_bytes' => (int) env('MGD_MAX_ARCHIVE_BYTES', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Codec Baseline (browser compatibility)
    |--------------------------------------------------------------------------
    |
    | `media:probe-codecs` flags any file whose video/audio codec is NOT in
    | these lists as potentially-incompatible. Tune them to your clients:
    | HEVC (h265) is included by default because modern setups (e.g. Firefox on
    | Windows with the HEVC extension / hardware decode) play it and it's smaller.
    | Remove `hevc` here if you also serve to devices/browsers that can't decode
    | it and want those flagged for re-encoding.
    |
    */

    'codecs' => [
        'baseline_video' => array_filter(array_map('trim', explode(',', (string) env('MGD_BASELINE_VIDEO', 'h264,hevc,vp8,vp9,av1')))),
        'baseline_audio' => array_filter(array_map('trim', explode(',', (string) env('MGD_BASELINE_AUDIO', 'aac,mp3,opus,vorbis,flac')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bulk Import Settings
    |--------------------------------------------------------------------------
    |
    | Configure paths for bulk importing video files from a directory.
    | Place video files in the 'incoming' directory, and they will be
    | automatically imported by the scheduled job. Failed imports are
    | moved to the 'failed' directory with an accompanying .log file.
    |
    */

    'import' => [
        'incoming_path' => env('MGD_IMPORT_INCOMING_PATH', storage_path('app/data/import/incoming')),
        'failed_path' => env('MGD_IMPORT_FAILED_PATH', storage_path('app/data/import/failed')),
        'batch_size' => env('MGD_IMPORT_BATCH_SIZE', 10),  // Number of files to queue at once
    ],
];
