<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

use Illuminate\Http\Response;

/** Sends the video sitemap, or 404 when no records are registered. */
final class VideoSitemapController
{
    public function __invoke(VideoSitemap $sitemap): Response
    {
        $xml = $sitemap->file();

        abort_if($xml === null, 404);

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, follow',
        ]);
    }
}
