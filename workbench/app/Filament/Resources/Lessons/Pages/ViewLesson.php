<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Lessons\Pages;

use Filament\Resources\Pages\ViewRecord;
use Workbench\App\Filament\Resources\Lessons\LessonResource;

class ViewLesson extends ViewRecord
{
    protected static string $resource = LessonResource::class;
}
