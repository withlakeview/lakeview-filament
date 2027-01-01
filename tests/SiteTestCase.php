<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lakeview\Filament\LakeviewFilamentServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Saloon\Config;

use function Orchestra\Testbench\default_migration_path;

/** An application with this package and Filament installed, but with no panel, as a site that shows Videos only on its public pages. */
abstract class SiteTestCase extends Orchestra
{
    use RefreshDatabase;

    protected $enablesPackageDiscoveries = true;

    protected function setUp(): void
    {
        parent::setUp();

        Config::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [LakeviewFilamentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('lakeview-sdk.base_url', 'https://lakeview.invalid/api/v1');
        $app['config']->set('lakeview-sdk.token', TestCase::TOKEN);
        $app['config']->set('lakeview-filament.player_url', 'https://player.invalid');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([default_migration_path(), __DIR__.'/../database/migrations', __DIR__.'/../workbench/database/migrations']);
    }
}
