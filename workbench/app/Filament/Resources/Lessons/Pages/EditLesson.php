<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Lessons\Pages;

use Filament\Resources\Pages\EditRecord;
use Workbench\App\Filament\Resources\Lessons\LessonResource;

class EditLesson extends EditRecord
{
    protected static string $resource = LessonResource::class;
}
