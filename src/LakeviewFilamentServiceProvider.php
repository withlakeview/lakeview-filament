<?php

declare(strict_types=1);

namespace Lakeview\Filament;

use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Lakeview\Filament\Commands\SetupCommand;
use Lakeview\Filament\Forms\PageNotes;
use Lakeview\Filament\Library\VideoLibrary;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LakeviewFilamentServiceProvider extends PackageServiceProvider
{
    /** The tag that publishes the migration. */
    public const string MIGRATIONS = 'lakeview-filament-migrations';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('lakeview-filament')
            ->hasConfigFile()
            ->hasViews()
            ->hasMigration('create_lakeview_status_copies_table')
            ->hasCommand(SetupCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->when(VideoLibrary::class)->needs('$playerUrl')
            ->give(static fn (): string => rtrim((string) config('lakeview-filament.player_url'), '/'));
        $this->app->when(VideoLibrary::class)->needs('$howToAddTable')
            ->give('php artisan vendor:publish --tag='.self::MIGRATIONS.' && php artisan migrate');
    }

    public function packageBooted(): void
    {
        PageNotes::register();

        FilamentAsset::register([
            AlpineComponent::make('video-field', __DIR__.'/../dist/video-field.js'),
            AlpineComponent::make('video-column', __DIR__.'/../dist/video-column.js'),
            Css::make('lakeview', __DIR__.'/../dist/lakeview.css'),
        ], package: 'lakeview/filament');
    }
}
