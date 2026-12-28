<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Workbench\App\Policies\LessonPolicy;
use Workbench\Database\Factories\LessonFactory;

/**
 * @property string $title
 * @property ?string $video_id
 * @property ?list<array{title?: ?string, video_id: ?string}> $clips
 * @property ?string $trailer_title
 * @property ?string $trailer_id
 */
#[UsePolicy(LessonPolicy::class)]
class Lesson extends Model
{
    /** @use HasFactory<LessonFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @return HasMany<Chapter, $this> */
    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class);
    }

    protected static function newFactory(): LessonFactory
    {
        return LessonFactory::new();
    }

    protected function casts(): array
    {
        return ['clips' => 'array'];
    }
}
