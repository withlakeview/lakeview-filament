<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

use Illuminate\Http\Response;

/** Sends a file of the video sitemap, or 404 when no records are registered or there is no such file. */
final class VideoSitemapController
{
    public function __invoke(VideoSitemap $sitemap, ?string $number = null): Response
    {
        $xml = $sitemap->file($number);

        abort_if($xml === null, 404);

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, follow',
        ]);
    }
}
