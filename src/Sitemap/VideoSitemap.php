<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\LazyCollection;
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

    /** How many Status Copies one query reads. */
    private const int COPIES_AT_ONCE = 500;

    /** How long the division of a large sitemap into numbered files is kept. */
    private const int FILES_SECONDS = 3600;

    /** @var list<RegisteredPages<covariant Model>> */
    private array $registrations = [];

    /**
     * The sitemap gets the library of Videos only when it answers. A service provider registers its
     * pages at each start of the application, also before the application has a key.
     *
     * @param  int  $pagesPerFile  Google takes 50,000 pages in one file at most. A file holds this many records, so this many Sitemap Pages at most. Only the tests need another number.
     */
    public function __construct(
        private readonly int $pagesPerFile = 50_000,
    ) {}

    /**
     * Adds a kind of record to the sitemap. Call it in a service provider, once for each kind of
     * record that shows a Video. For a page with a second Video, call it again with the other
     * attribute: the page is then in the sitemap once, with both Videos. A record with an empty
     * Video ID is left out.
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
        app(self::class)->registrations[] = new RegisteredPages($records, $url, $video);
    }

    /** True when the developer registered a kind of record, so that the sitemap answers. */
    public function hasPages(): bool
    {
        return $this->registrations !== [];
    }

    /**
     * The XML of a file of the sitemap. Past the limit of records in one file, the sitemap is split
     * into numbered files, and the address that Google gets is then the index of those. A numbered
     * file reads only its own records, and the Status Copies of their Videos.
     *
     * @param  ?string  $number  The number of a file, or null for the address that Google gets.
     * @return ?string Null when no records are registered, or there is no such file.
     */
    public function file(?string $number = null): ?string
    {
        if (! $this->hasPages()) {
            return null;
        }

        $files = $this->numberedFiles();

        if ($number === null) {
            return $files === [] ? $this->urlset($this->allPages()) : self::index(count($files));
        }

        $file = (int) $number;

        // Only `1` and on, and not `01`, so that each file has one address.
        if ($file < 1 || $file > count($files) || (string) $file !== $number) {
            return null;
        }

        [$registration, $from] = $files[$file - 1];
        $next = $files[$file] ?? null;
        $to = $next !== null && $next[0] === $registration ? $next[1] : null;

        return $this->urlset($this->registrations[$registration]->pages($from, $to, $this->pagesPerFile));
    }

    /**
     * Where each numbered file starts: the number of its registration, and the key of its first
     * record. Each file holds the records of one registration. Finding the starts reads the keys
     * of all records, so it is kept for an hour. A record added in that time is in the last file
     * of its registration. Empty when one file holds all records.
     *
     * @return list<array{int, int|string}>
     */
    private function numberedFiles(): array
    {
        $signature = md5(serialize([$this->pagesPerFile, ...array_map(static fn (RegisteredPages $pages): string => $pages->signature(), $this->registrations)]));

        return Cache::remember("lakeview-filament:sitemap-files:{$signature}", self::FILES_SECONDS, function (): array {
            $records = array_sum(array_map(static fn (RegisteredPages $pages): int => $pages->count(), $this->registrations));

            if ($records <= $this->pagesPerFile) {
                return [];
            }

            $files = [];

            foreach ($this->registrations as $registration => $pages) {
                foreach ($pages->fileStarts($this->pagesPerFile) as $start) {
                    $files[] = [$registration, $start];
                }
            }

            return $files;
        });
    }

    /** @return LazyCollection<int, SitemapPage> The Sitemap Pages of all registrations, for a sitemap of one file. */
    private function allPages(): LazyCollection
    {
        return LazyCollection::make(function () {
            foreach ($this->registrations as $pages) {
                foreach ($pages->pages(null, null, $this->pagesPerFile) as $page) {
                    yield $page;
                }
            }
        })->take($this->pagesPerFile);
    }

    private static function index(int $files): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach (range(1, $files) as $file) {
            $xml .= "\t<sitemap>\n\t\t<loc>".self::text(route(self::FILE_ROUTE, ['number' => $file]))."</loc>\n\t</sitemap>\n";
        }

        return $xml."</sitemapindex>\n";
    }

    /**
     * The file of these Sitemap Pages, with the listed Videos only. It reads the Status Copies a
     * chunk at a time, and keeps only the XML of the listed Videos.
     *
     * @param  LazyCollection<int, SitemapPage>  $pages
     */
    private function urlset(LazyCollection $pages): string
    {
        $copiesOf = app(VideoLibrary::class)->readerForSitemap();
        // The XML of each listed Video, by its ID, by the address of its page.
        $videos = [];

        foreach ($pages->chunk(self::COPIES_AT_ONCE) as $chunk) {
            $copies = $copiesOf(array_values($chunk->map(static fn (SitemapPage $page): string => $page->videoId)->all()));

            foreach ($chunk as $page) {
                $video = $copies[$page->videoId]->search_markup['video_object'] ?? null;

                if ($video !== null && self::canBeListed($video)) {
                    // Two registrations can give the same page with the same Video.
                    $videos[$page->address][$page->videoId] ??= self::videoElement($video);
                }
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">'."\n";

        foreach ($videos as $address => $elements) {
            $xml .= "\t<url>\n\t\t<loc>".self::text($address)."</loc>\n".implode('', $elements)."\t</url>\n";
        }

        return $xml."</urlset>\n";
    }

    /**
     * Google takes no Video without its title, poster, date, and the address of its player or file.
     *
     * @param  array<string, mixed>  $video
     */
    private static function canBeListed(array $video): bool
    {
        return self::isText($video['name'] ?? null) && self::isText($video['thumbnailUrl'] ?? null) && self::isText($video['uploadDate'] ?? null)
            && (self::isText($video['embedUrl'] ?? null) || self::isText($video['contentUrl'] ?? null));
    }

    /** @phpstan-assert-if-true non-empty-string $value */
    private static function isText(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * One `video:video`, with the tags that Google reads, in the order of its namespace.
     *
     * @param  array<string, mixed>  $video
     */
    private static function videoElement(array $video): string
    {
        $seconds = self::seconds($video['duration'] ?? null);
        $file = $video['contentUrl'] ?? null;
        $description = $video['description'] ?? null;
        $name = $video['name'] ?? null;

        $tags = [
            'thumbnail_loc' => $video['thumbnailUrl'],
            'title' => $name,
            // Google needs a description, and takes none longer than this.
            'description' => mb_substr(self::isText($description) ? $description : $name, 0, 2048),
            // Markup from an older Lakeview has no file address. The player address is then enough.
            'content_loc' => self::isText($file) ? $file : null,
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
