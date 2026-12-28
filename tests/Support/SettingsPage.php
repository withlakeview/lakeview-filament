<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests\Support;

use Filament\Forms\Components\Repeater;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Schema;
use Lakeview\Filament\Forms\LakeviewVideo;

/** A form without a record, as an application has for its settings. */
class SettingsPage extends Page
{
    /** @var array<string, mixed> What the application keeps. */
    public static array $saved = [];

    /** @var ?array<string, mixed> */
    public ?array $data = [];

    public bool $isDisabled = false;

    public function mount(): void
    {
        $this->form->fill(self::$saved);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->disabled($this->isDisabled)->components([
            LakeviewVideo::make('video_id'),
            Repeater::make('playlist')->simple(LakeviewVideo::make('video_id')),
            Repeater::make('clips')->schema([LakeviewVideo::make('video_id')]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    public function save(): void
    {
        self::$saved = $this->form->getState();
    }
}
