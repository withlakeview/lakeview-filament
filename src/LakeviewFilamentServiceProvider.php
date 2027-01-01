<?php

declare(strict_types=1);

namespace Lakeview\Filament;

use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\Blade;
use Lakeview\Filament\Commands\SetupCommand;
use Lakeview\Filament\Forms\PageNotes;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Filament\Sitemap\VideoSitemap;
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
            ->hasMigrations([
                '2026_12_28_000000_create_lakeview_status_copies_table',
                '2026_12_30_000000_add_search_markup_to_lakeview_status_copies_table',
            ])
            ->hasRoute('web')
            ->hasCommand(SetupCommand::class);
    }

    public function packageRegistered(): void
    {
        $this->app->when(VideoLibrary::class)->needs('$playerUrl')
            ->give(static fn (): string => rtrim((string) config('lakeview-filament.player_url'), '/'));
        $this->app->when(VideoLibrary::class)->needs('$howToAddTable')
            ->give('php artisan vendor:publish --tag='.self::MIGRATIONS.' && php artisan migrate');

        // One list of Sitemap Pages for the application, which `VideoSitemap::pages()` adds to. A
        // provider that Laravel registers before this one can have made it already.
        $this->app->singletonIf(VideoSitemap::class);
    }

    public function packageBooted(): void
    {
        PageNotes::register();

        // `<x-lakeview::video :id="..." />` on a public page.
        Blade::componentNamespace('Lakeview\\Filament\\View\\Components', 'lakeview');

        FilamentAsset::register([
            AlpineComponent::make('video-field', __DIR__.'/../dist/video-field.js'),
            AlpineComponent::make('video-column', __DIR__.'/../dist/video-column.js'),
            Css::make('lakeview', __DIR__.'/../dist/lakeview.css'),
        ], package: 'lakeview/filament');
    }
}
