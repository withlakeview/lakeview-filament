<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Lessons\Pages;

use Filament\Resources\Pages\CreateRecord;
use Workbench\App\Filament\Resources\Lessons\LessonResource;

class CreateLesson extends CreateRecord
{
    protected static string $resource = LessonResource::class;
}
