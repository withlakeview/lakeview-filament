<?php

declare(strict_types=1);

namespace Workbench\App\Filament\Resources\Lessons;

use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Lakeview\Filament\Forms\LakeviewVideo;
use Lakeview\Filament\Tables\LakeviewVideoColumn;
use Workbench\App\Models\Lesson;

class LessonResource extends Resource
{
    protected static ?string $model = Lesson::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('title')->required(),
            LakeviewVideo::make('video_id')->label('Video'),
            Repeater::make('clips')
                ->schema([LakeviewVideo::make('video_id')->label('Video')])
                ->defaultItems(0)
                ->addActionLabel('Add a clip'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([LakeviewVideoColumn::make('video_id')->label('Video'), TextColumn::make('title')])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLessons::route('/'),
            'create' => Pages\CreateLesson::route('/create'),
            'view' => Pages\ViewLesson::route('/{record}'),
            'edit' => Pages\EditLesson::route('/{record}/edit'),
        ];
    }
}
