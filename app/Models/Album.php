<?php

namespace App\Models;

use App\Support\ColumnText;
use Database\Factories\AlbumFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Tags\HasTags;
use Spatie\Tags\Tag;

/**
 * One gallery post saved as a set of media items, shown as one gallery tile.
 *
 * @property int $id
 * @property string $title
 * @property string $source
 * @property string|null $site_key
 * @property int $expected_count
 * @property int|null $cover_media_id
 * @property-read Collection<int, Media> $items
 * @property-read Collection<int, Tag> $tags
 */
class Album extends Model
{
    /** @use HasFactory<AlbumFactory> */
    use HasFactory, HasTags;

    protected $fillable = [
        'title',
        'source',
        'site_key',
        'expected_count',
        'cover_media_id',
    ];

    protected $casts = [
        'expected_count' => 'integer',
        'cover_media_id' => 'integer',
    ];

    /**
     * A title longer than its column is cut to fit (a long post title).
     *
     * @return Attribute<string, string>
     */
    protected function title(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => ColumnText::fit((string) $value));
    }

    /**
     * @return HasMany<Media, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Media::class)->orderBy('position');
    }

    /**
     * @return BelongsTo<Media, $this>
     */
    public function coverMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'cover_media_id');
    }

    /**
     * @return HasOne<Media, $this>
     */
    public function firstItem(): HasOne
    {
        return $this->hasOne(Media::class)->oldestOfMany('position');
    }

    /**
     * The chosen cover item, else the first item. From the loaded items when
     * there are some, else from the cover relations (what the gallery
     * listing loads, so a tile needs none of the items).
     */
    public function cover(): ?Media
    {
        if ($this->relationLoaded('items')) {
            if ($this->cover_media_id) {
                $cover = $this->items->firstWhere('id', $this->cover_media_id);

                if ($cover) {
                    return $cover;
                }
            }

            return $this->items->first();
        }

        $cover = $this->cover_media_id ? $this->coverMedia : null;

        return $cover !== null && $cover->album_id === $this->id ? $cover : $this->firstItem;
    }

    /**
     * The album saved from a post: by its site key, or, for a post gallery-dl
     * gives no ID, by its post URL among albums without one.
     */
    public static function findForPost(?string $siteKey, string $source): ?self
    {
        return $siteKey !== null
            ? self::where('site_key', $siteKey)->first()
            : self::whereNull('site_key')->where('source', $source)->first();
    }

    /**
     * From the listing's items_count when it gave one, else the items.
     */
    public function itemCount(): int
    {
        return array_key_exists('items_count', $this->attributes)
            ? (int) $this->attributes['items_count']
            : $this->items->count();
    }

    /**
     * From the listing's video_count when it gave one, else the items.
     */
    public function videoCount(): int
    {
        return array_key_exists('video_count', $this->attributes)
            ? (int) $this->attributes['video_count']
            : $this->items->filter(fn (Media $item) => $item->isVideo())->count();
    }

    public function totalSize(): int
    {
        return (int) $this->items->sum('size');
    }

    public function isPartial(): bool
    {
        return $this->itemCount() < $this->expected_count;
    }

    #[\Override]
    protected static function booted(): void
    {
        // Each item is deleted through its model so its file and thumbnail go too.
        static::deleting(function (Album $album) {
            $album->items()->get()->each(fn (Media $item) => $item->delete());
        });
    }
}
