<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests;

use Lakeview\Filament\Tests\Support\StandIn;
use Lakeview\Sdk\Lakeview;
use Saloon\Config;

abstract class BrowserTestCase extends TestCase
{
    protected StandIn $standIn;

    private static bool $hasAssets = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$hasAssets) {
            $this->artisan('filament:assets')->assertSuccessful();
            self::$hasAssets = true;
        }

        Config::allowStrayRequests();
        $this->standIn();
    }

    /** @param  array<string, mixed>  $settings  See `defaults` in `Support/stand-in.mjs`. */
    public function standIn(array $settings = []): StandIn
    {
        $this->standIn = StandIn::start($settings);

        config([
            'lakeview-sdk.base_url' => $this->standIn->url.'/api/v1',
            'lakeview-filament.player_url' => $this->standIn->url,
        ]);
        app()->forgetInstance(Lakeview::class);

        return $this->standIn;
    }
}
