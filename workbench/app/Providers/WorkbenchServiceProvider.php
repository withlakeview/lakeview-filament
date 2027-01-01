<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Workbench\App\Models\Lesson;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The tests register their own Sitemap Pages, and some need none.
        if ($this->app->runningUnitTests()) {
            return;
        }

        // The example of the README, "The video sitemap": the public page of each lesson.
        VideoSitemap::pages(
            Lesson::query(),
            fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"),
            video: 'video_id',
        );
    }
}
