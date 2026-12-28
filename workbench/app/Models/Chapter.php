<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property ?string $title
 * @property ?string $video_id
 */
class Chapter extends Model
{
    protected $guarded = [];
}
