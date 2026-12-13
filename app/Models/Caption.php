<?php

namespace App\Models;

use App\Support\MediaFilename;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One caption track of a video: a WebVTT file on the public disk beside the
 * video, named like it (`<video name>.<language>.vtt`). The track is also
 * embedded in the video, but browsers only show captions from a file of
 * their own.
 *
 * @property string $language yt-dlp's code for it: "en", "de-orig", …
 * @property string|null $label the site's name for it: "English", …
 * @property CaptionSource $source
 * @property string $path
 * @property-read string $url
 */
class Caption extends Model
{
    protected $fillable = [
        'language',
        'label',
        'source',
        'path',
    ];

    protected $casts = [
        'source' => CaptionSource::class,
    ];

    /**
     * @return BelongsTo<Media, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function getUrlAttribute(): string
    {
        return MediaFilename::urlFor($this->path);
    }
}
