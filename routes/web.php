<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lakeview\Filament\Sitemap\VideoSitemapController;

// No middleware group: the sitemap needs no session and sets no cookie.
Route::get('lakeview-video-sitemap.xml', VideoSitemapController::class)
    ->name('lakeview-filament.video-sitemap');
