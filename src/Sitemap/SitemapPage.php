<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

/**
 * A Sitemap Page: the address of a public page, and the ID of the Video that it shows.
 *
 * @internal
 */
final readonly class SitemapPage
{
    public function __construct(
        public string $address,
        public string $videoId,
    ) {}
}
