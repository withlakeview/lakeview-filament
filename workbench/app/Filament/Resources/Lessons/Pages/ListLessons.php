<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Lessons\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Workbench\App\Filament\Resources\Lessons\LessonResource;

class ListLessons extends ListRecords
{
    protected static string $resource = LessonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
