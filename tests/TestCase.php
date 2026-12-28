<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;
use Saloon\Config;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;
    use WithWorkbench;

    public const string TOKEN = 'lkv_secret_token';

    protected $enablesPackageDiscoveries = true;

    protected function setUp(): void
    {
        parent::setUp();

        Config::preventStrayRequests();
        Sleep::fake();
    }

    protected function defineEnvironment($app): void
    {
        // The demo's `.env` can hold a real token and address. No test may use them.
        $app['config']->set('lakeview-sdk.base_url', 'https://lakeview.invalid/api/v1');
        $app['config']->set('lakeview-sdk.token', self::TOKEN);
        $app['config']->set('lakeview-filament.player_url', 'https://player.invalid');
    }
}
