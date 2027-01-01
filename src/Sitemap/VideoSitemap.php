<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Lakeview\Filament\Library\VideoLibrary;

/**
 * The video sitemap at `/lakeview-video-sitemap.xml`: the pages of the site that show a listed Video,
 * with the tags that Google reads. It is made from the Sitemap Pages and their Status Copies, and has
 * the same tags as the sitemap of Lakeview's WordPress plugin.
 */
final class VideoSitemap
{
    /** The name of the route of the address that Google gets. */
    public const string ROUTE = 'lakeview-filament.video-sitemap';

    /** The name of the route of a numbered file. */
    public const string FILE_ROUTE = 'lakeview-filament.video-sitemap.file';

    /** How many records one query reads, so that a site with many records has them in its memory. */
    private const int RECORDS_AT_ONCE = 500;

    /** @var list<array{records: Builder<covariant Model>, url: Closure, video: string}> The address of a page is a `Closure(TModel): string`. */
    private array $registrations = [];

    /**
     * The sitemap gets the library of Videos only when it answers. A service provider registers its
     * pages at each start of the application, also before the application has a key.
     *
     * @param  int  $urlsPerFile  Google takes 50,000 addresses in one file at most. Only the tests need another number.
     */
    public function __construct(
        private readonly int $urlsPerFile = 50_000,
    ) {}

    /**
     * Adds a kind of record to the sitemap. Call it in a service provider, once for each kind of
     * record that shows a Video. For a page with a second Video, call it again with
     * the other attribute: the page is then in the sitemap once, with both Videos. A record with an
     * empty Video ID is left out.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records  The records that have a public page.
     * @param  Closure(TModel): string  $url  The address of the page of a record.
     * @param  string  $video  The attribute with the ID of the Attached Video.
     */
    public static function pages(Builder $records, Closure $url, string $video = 'video_id'): void
    {
        // In the `register` method of a provider, this package can be not registered yet.
        app()->singletonIf(self::class);
        app(self::class)->registrations[] = ['records' => $records, 'url' => $url, 'video' => $video];
    }

    /** True when the developer registered a kind of record, so that the sitemap answers. */
    public function hasPages(): bool
    {
        return $this->registrations !== [];
    }

    /**
     * The XML of a file of the sitemap. Past the limit of addresses in one file, the sitemap is split
     * into numbered files, and the address that Google gets is then the index of those.
     *
     * @param  ?string  $number  The number of a file, or null for the address that Google gets.
     * @return ?string Null when no records are registered, or there is no such file.
     */
    public function file(?string $number = null): ?string
    {
        if (! $this->hasPages()) {
            return null;
        }

        $pages = $this->listedPages();
        $files = (int) ceil(count($pages) / $this->urlsPerFile);

        if ($number === null) {
            return $files > 1 ? self::index($files) : self::urlset($pages);
        }

        $file = (int) $number;

        // Only `1` and on, and not `01`, so that each file has one address.
        if ($files < 2 || $file < 1 || $file > $files || (string) $file !== $number) {
            return null;
        }

        return self::urlset(array_slice($pages, ($file - 1) * $this->urlsPerFile, $this->urlsPerFile, true));
    }

    private static function index(int $files): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach (range(1, $files) as $file) {
            $xml .= "\t<sitemap>\n\t\t<loc>".self::text(route(self::FILE_ROUTE, ['number' => $file]))."</loc>\n\t</sitemap>\n";
        }

        return $xml."</sitemapindex>\n";
    }

    /** @param  array<string, array<string, array<string, mixed>>>  $pages */
    private static function urlset(array $pages): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">'."\n";

        foreach ($pages as $loc => $videos) {
            $xml .= "\t<url>\n\t\t<loc>".self::text($loc)."</loc>\n";
            foreach ($videos as $video) {
                $xml .= self::entry($video);
            }
            $xml .= "\t</url>\n";
        }

        return $xml."</urlset>\n";
    }

    /** @return array<string, array<string, array<string, mixed>>> The `VideoObject` of each listed Video, by its ID, by the address of its page. */
    private function listedPages(): array
    {
        $shown = [];

        foreach ($this->registrations as $registration) {
            $model = $registration['records']->getModel();

            // By the key, and not by the order of the query, so that each file keeps its records.
            foreach ((clone $registration['records'])->reorder()->lazyById(self::RECORDS_AT_ONCE, $model->getQualifiedKeyName(), $model->getKeyName()) as $record) {
                $videoId = $record->getAttribute($registration['video']);

                if (is_string($videoId) && $videoId !== '') {
                    $shown[] = [URL::to(($registration['url'])($record)), $videoId];
                }
            }
        }

        $copiesOf = app(VideoLibrary::class)->readerForSitemap();
        $pages = [];

        foreach (array_chunk($shown, self::RECORDS_AT_ONCE) as $chunk) {
            $copies = $copiesOf(array_column($chunk, 1));

            foreach ($chunk as [$loc, $videoId]) {
                $video = $copies[$videoId]->search_markup['video_object'] ?? null;

                if ($video !== null && self::canBeListed($video)) {
                    // Two registrations can give the same page with the same Video.
                    $pages[$loc][$videoId] = $video;
                }
            }
        }

        return $pages;
    }

    /**
     * Google takes no Video without its title, poster, date, and the address of its player or file.
     *
     * @param  array<string, mixed>  $video
     */
    private static function canBeListed(array $video): bool
    {
        $isText = static fn (string $part): bool => is_string($video[$part] ?? null) && $video[$part] !== '';

        return $isText('name') && $isText('thumbnailUrl') && $isText('uploadDate') && ($isText('embedUrl') || $isText('contentUrl'));
    }

    /**
     * One `video:video`, with the tags that Google reads, in the order of its namespace.
     *
     * @param  array<string, mixed>  $video
     */
    private static function entry(array $video): string
    {
        $seconds = self::seconds($video['duration'] ?? null);
        $file = $video['contentUrl'] ?? null;
        $description = $video['description'] ?? null;

        $tags = [
            'thumbnail_loc' => $video['thumbnailUrl'],
            'title' => $video['name'],
            // Google needs a description, and takes none longer than this.
            'description' => mb_substr(is_string($description) && $description !== '' ? $description : $video['name'], 0, 2048),
            // Markup from an older Lakeview has no file address. The player address is then enough.
            'content_loc' => is_string($file) && $file !== '' ? $file : null,
            'player_loc' => $video['embedUrl'] ?? null,
            // Google takes no Video that is longer than 8 hours, and takes it without its length.
            'duration' => $seconds !== null && $seconds > 0 && $seconds <= 8 * 3600 ? $seconds : null,
            'publication_date' => $video['uploadDate'],
        ];

        $xml = "\t\t<video:video>\n";
        foreach ($tags as $name => $value) {
            if (is_string($value) || is_int($value)) {
                $xml .= "\t\t\t<video:{$name}>".self::text((string) $value)."</video:{$name}>\n";
            }
        }

        return $xml."\t\t</video:video>\n";
    }

    /** The seconds of an ISO 8601 duration such as `PT4M13S`, or null when it is not one. */
    private static function seconds(mixed $duration): ?int
    {
        if (! is_string($duration) || preg_match('/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/D', $duration, $found) !== 1) {
            return null;
        }

        return 3600 * (int) ($found[1] ?? 0) + 60 * (int) ($found[2] ?? 0) + (int) ($found[3] ?? 0);
    }

    /** A text for an XML element. XML cannot hold most control characters, and a broken character becomes U+FFFD. */
    private static function text(string $text): string
    {
        $text = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }
}
