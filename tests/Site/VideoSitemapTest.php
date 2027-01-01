<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Models\Lesson;

it('answers on a site with no Filament panel', function () {
    knownVideos(['vid-1' => listedVideo()]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));

    $sitemap = sitemap();

    expect(Filament::getPanels())->toBe([]);
    expectGoogleShape($sitemap);
    expect(texts($sitemap, '/s:urlset/s:url/s:loc'))->toBe(["http://localhost/lessons/{$lesson->getKey()}"]);
    Saloon::assertNothingSent();
});
