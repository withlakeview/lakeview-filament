<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Lakeview\Filament\Sitemap\VideoSitemapController;

// No middleware group: the sitemap needs no session and sets no cookie.
Route::get('lakeview-video-sitemap.xml', VideoSitemapController::class)
    ->name(VideoSitemap::ROUTE);

// The numbered files of a sitemap with more addresses than one file can hold.
Route::get('lakeview-video-sitemap-{number}.xml', VideoSitemapController::class)
    ->whereNumber('number')
    ->name(VideoSitemap::FILE_ROUTE);
