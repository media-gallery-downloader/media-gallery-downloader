<?php

namespace App\Models;

use App\Support\ColumnText;
use App\Support\MediaFilename;
use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Tags\HasTags;
use Spatie\Tags\Tag;

/**
 * @property-read Collection<int, Tag> $tags
 */
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasFactory, HasTags;

    protected $fillable = [
        'name',
        'mime_type',
        'size',
        'file_name',
        'path',
        'url',
        'source',
        'thumbnail_path',
        'album_id',
        'position',
    ];

    protected $casts = [
        'album_id' => 'integer',
        'position' => 'integer',
    ];

    /**
     * @return BelongsTo<Album, $this>
     */
    public function album(): BelongsTo
    {
        return $this->belongsTo(Album::class);
    }

    /**
     * A name longer than its column is cut to fit (a long post title).
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => ColumnText::fit((string) $value));
    }

    /**
     * Media that isn't part of an album.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeStandalone(Builder $query): Builder
    {
        return $query->whereNull('album_id');
    }

    public function isVideo(): bool
    {
        return str_starts_with((string) $this->mime_type, 'video/');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    /**
     * Get thumbnail URL
     */
    public function getThumbnailUrlAttribute(): ?string
    {
        if ($this->thumbnail_path) {
            return MediaFilename::urlFor($this->thumbnail_path);
        }

        return null;
    }

    /**
     * Check if media needs a thumbnail
     */
    public function needsThumbnail(): bool
    {
        return $this->isVideo() || $this->isImage();
    }

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::deleting(function (Media $media) {
            // Delete the main file
            if ($media->path && Storage::disk('public')->exists($media->path)) {
                Storage::disk('public')->delete($media->path);
            }

            // Delete the thumbnail
            if ($media->thumbnail_path && Storage::disk('public')->exists($media->thumbnail_path)) {
                Storage::disk('public')->delete($media->thumbnail_path);
            }
        });
    }
}
