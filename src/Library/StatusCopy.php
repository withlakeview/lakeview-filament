<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last status of a Video that Lakeview told us. Only `VideoLibrary` writes it.
 *
 * @property string $video_id
 * @property string $status A status of Lakeview, or `MISSING`.
 * @property ?string $title
 * @property ?int $duration In seconds.
 * @property ?string $poster_url An address that lasts and needs no token. Null while there is no poster.
 * @property ?int $width In pixels. Null until Lakeview knows the shape of the picture.
 * @property ?int $height In pixels.
 * @property ?bool $search_listing The switch "Show in search results" in Lakeview. Null when the copy is from before this column.
 * @property ?SearchMarkup $search_markup As Lakeview gives it. Null when the Video is not listed or cannot play.
 * @property Carbon $checked_at
 *
 * @phpstan-type SearchMarkup array{video_object: array<string, mixed>, key_moments: list<array{name: string, start_offset: int, end_offset: int}>}
 */
class StatusCopy extends Model
{
    /** The Video is no longer in Lakeview. This is not a status of Lakeview. */
    public const string MISSING = 'missing';

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'lakeview_status_copies';

    protected $primaryKey = 'video_id';

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * What a person can do with the Video. Several statuses of Lakeview mean the same for them.
     *
     * @return 'preparing'|'ready'|'failed'|'rejected'|'archived'|'missing'|'unknown'
     */
    public function group(): string
    {
        return match ($this->status) {
            'pending', 'uploading', 'processing' => 'preparing',
            'failed', 'cancelled' => 'failed',
            'ready', 'rejected', 'archived', self::MISSING => $this->status,
            default => 'unknown',
        };
    }

    /** A status that is not final changes without a person who does something. */
    public function isFinal(): bool
    {
        return $this->group() !== 'preparing';
    }

    /** For example `3:58` or `1:02:03`. */
    public function length(): ?string
    {
        if ($this->duration === null) {
            return null;
        }

        $minutes = intdiv($this->duration, 60);
        $seconds = $this->duration % 60;

        return $minutes < 60
            ? sprintf('%d:%02d', $minutes, $seconds)
            : sprintf('%d:%02d:%02d', intdiv($minutes, 60), $minutes % 60, $seconds);
    }

    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'search_listing' => 'boolean',
            'search_markup' => 'array',
            'checked_at' => 'datetime',
        ];
    }
}
