<?php

declare(strict_types=1);

use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Models\Chapter;
use Workbench\App\Models\Lesson;

const SITEMAPS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
const VIDEO_SITEMAPS = 'http://www.google.com/schemas/sitemap-video/1.1';

/**
 * Lakeview answers with these Videos, by ID. Their Status Copies keep what it said, as after a check in
 * the panel. The calls of that check are then forgotten, so that a test counts only its own.
 *
 * @param  array<string, array<string, mixed>>  $videos  The attributes of each Video.
 */
function knownVideos(array $videos): MockClient
{
    $answer = static fn (PendingRequest $request) => Lakeview::video(
        $id = basename((string) parse_url($request->getUrl(), PHP_URL_PATH)),
        $videos[$id] ?? [],
        isset($videos[$id]) ? 200 : 404,
    );

    Saloon::fake([GetRequest::class => $answer]);
    foreach (array_keys($videos) as $videoId) {
        app(VideoLibrary::class)->check((string) $videoId);
    }
    MockClient::destroyGlobal();

    return Saloon::fake([GetRequest::class => $answer]);
}

/** The answer of the address, parsed as XML, with `s` for the sitemap and `video` for Google's video tags. */
function sitemap(string $address = '/lakeview-video-sitemap.xml'): DOMXPath
{
    $response = test()->get($address)->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    $document = new DOMDocument;
    expect($document->loadXML((string) $response->getContent()))->toBeTrue();
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('s', SITEMAPS);
    $xpath->registerNamespace('video', VIDEO_SITEMAPS);

    return $xpath;
}

/** @return list<string> The text of each element that the path finds. */
function texts(DOMXPath $xpath, string $path): array
{
    return array_map(static fn (DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query($path) ?: []));
}

/**
 * The tags of each `video:video`, by name, in their order.
 *
 * @return list<array<string, string>>
 */
function videosOf(DOMXPath $xpath): array
{
    $videos = [];

    foreach ($xpath->query('/s:urlset/s:url/video:video') ?: [] as $video) {
        $tags = [];
        foreach ($video->childNodes as $tag) {
            if ($tag instanceof DOMElement) {
                expect($tag->namespaceURI)->toBe(VIDEO_SITEMAPS);
                $tags[$tag->localName] = $tag->textContent;
            }
        }
        $videos[] = $tags;
    }

    return $videos;
}

/** Google's shape: each `url` has a `loc` and at least one `video:video` with the tags that Google needs. */
function expectGoogleShape(DOMXPath $xpath): void
{
    $urls = $xpath->query('/s:urlset/s:url') ?: [];
    expect($urls->length)->toBeGreaterThan(0);

    foreach ($urls as $url) {
        expect($xpath->query('s:loc', $url)?->length)->toBe(1);
        $videos = $xpath->query('video:video', $url) ?: [];
        expect($videos->length)->toBeGreaterThan(0);

        foreach ($videos as $video) {
            foreach (['thumbnail_loc', 'title', 'description'] as $required) {
                expect($xpath->query("video:{$required}", $video)?->length)->toBe(1);
            }
            expect(($xpath->query('video:content_loc | video:player_loc', $video)?->length))->toBeGreaterThan(0);
        }
    }
}

it('answers 404 when no records are registered', function () {
    Saloon::fake([]);

    $this->get('/lakeview-video-sitemap.xml')->assertNotFound();
    $this->get('/lakeview-video-sitemap-1.xml')->assertNotFound();

    Saloon::assertNothingSent();
});

it('lets a service provider register pages before the application has a key', function () {
    // As in a new application, where `php artisan key:generate` starts the providers first.
    config(['app.key' => '']);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(VideoLibrary::class);

    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));

    expect(app(VideoSitemap::class)->hasPages())->toBeTrue();
});

it('lists the page of a registered record with the tags of its listed Video, as the WordPress plugin does', function () {
    knownVideos(['vid-1' => listedVideo(['search_markup' => [
        'video_object' => [...VIDEO_OBJECT, 'contentUrl' => 'https://play.example.test/search/vid-1/video.m3u8'],
        'key_moments' => [],
    ]])]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"), video: 'video_id');

    $sitemap = sitemap();

    expectGoogleShape($sitemap);
    expect(texts($sitemap, '/s:urlset/s:url/s:loc'))->toBe(["http://localhost/lessons/{$lesson->getKey()}"])
        ->and(videosOf($sitemap))->toBe([[
            'thumbnail_loc' => 'https://play.example.test/embed/01JZ0000000000000000000000/poster?g=2',
            'title' => 'Tying a bowline',
            'description' => 'The knot that does not slip.',
            'content_loc' => 'https://play.example.test/search/vid-1/video.m3u8',
            'player_loc' => 'https://play.example.test/embed/01JZ0000000000000000000000',
            'duration' => '253',
            'publication_date' => '2026-12-01T10:00:00+00:00',
        ]]);
    $this->get('/lakeview-video-sitemap.xml')->assertHeader('X-Robots-Tag', 'noindex, follow');
});

it('leaves out a record without a Video, and a Video that is not listed or whose markup Google cannot use', function () {
    $markup = static fn (array $object): array => ['search_markup' => ['video_object' => $object, 'key_moments' => []]];
    $without = static fn (string $part): array => array_diff_key(VIDEO_OBJECT, [$part => true]);
    knownVideos([
        'listed' => listedVideo(),
        'not-listed' => listedVideo(['search_listing' => false, 'search_markup' => null]),
        'no-name' => listedVideo($markup($without('name'))),
        'no-poster' => listedVideo($markup($without('thumbnailUrl'))),
        'no-date' => listedVideo($markup($without('uploadDate'))),
        'no-player' => listedVideo($markup($without('embedUrl'))),
    ]);
    $listed = Lesson::factory()->create(['video_id' => 'listed']);
    foreach ([null, '', 'not-listed', 'no-name', 'no-poster', 'no-date', 'no-player', 'not-in-lakeview'] as $videoId) {
        Lesson::factory()->create(['video_id' => $videoId]);
    }
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));

    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toBe(["http://localhost/lessons/{$listed->getKey()}"]);
});

it('lists the records of each registration, only those of its query, and each page once with all its Videos', function () {
    knownVideos(['vid-1' => listedVideo(), 'vid-2' => listedVideo(['search_markup' => ['video_object' => [...VIDEO_OBJECT, 'name' => 'A reef knot'], 'key_moments' => []]])]);
    $lesson = Lesson::factory()->create(['title' => 'Knots', 'video_id' => 'vid-1', 'trailer_id' => 'vid-2']);
    Lesson::factory()->create(['title' => 'Draft', 'video_id' => 'vid-1']);
    $chapter = Chapter::create(['lesson_id' => $lesson->getKey(), 'video_id' => 'vid-2']);
    VideoSitemap::pages(Lesson::query()->where('title', '!=', 'Draft'), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));
    VideoSitemap::pages(Chapter::query(), fn (Chapter $chapter) => url("/chapters/{$chapter->getKey()}"));
    VideoSitemap::pages(Lesson::query()->where('title', '!=', 'Draft'), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"), video: 'trailer_id');

    $first = sitemap();
    $second = sitemap();

    foreach ([$first, $second] as $sitemap) {
        expect(texts($sitemap, '/s:urlset/s:url/s:loc'))->toBe(["http://localhost/lessons/{$lesson->getKey()}", "http://localhost/chapters/{$chapter->getKey()}"])
            ->and(texts($sitemap, '/s:urlset/s:url/video:video/video:title'))->toBe(['Tying a bowline', 'A reef knot', 'A reef knot']);
    }
});

it('lists a page and its Video once when two registrations give them both', function () {
    knownVideos(['vid-1' => listedVideo()]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1', 'trailer_id' => 'vid-1']);
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"), video: 'trailer_id');

    $sitemap = sitemap();

    expect(texts($sitemap, '/s:urlset/s:url/s:loc'))->toBe(["http://localhost/lessons/{$lesson->getKey()}"])
        ->and(texts($sitemap, '/s:urlset/s:url/video:video/video:title'))->toBe(['Tying a bowline']);
});

/** Registers each lesson, at `/lessons/{id}`. */
function registerLessons(): void
{
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));
}

it('answers from the Status Copies of the last 12 hours, and asks Lakeview nothing', function () {
    knownVideos(['vid-1' => listedVideo(), 'vid-2' => listedVideo(['search_listing' => false, 'search_markup' => null])]);
    Lesson::factory()->create(['video_id' => 'vid-1']);
    Lesson::factory()->create(['video_id' => 'vid-2']);
    registerLessons();
    $this->travel(11)->hours();

    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount(1);
    Saloon::assertNothingSent();
});

it('asks Lakeview after the answer is sent when the Status Copy is missing or old, and lists the Video from a later request', function (?array $copy, int $first) {
    if ($copy !== null) {
        StatusCopy::create(['video_id' => 'vid-1', 'status' => 'ready', 'title' => 'Tying a bowline', ...$copy]);
    }
    $lakeview = Saloon::fake([GetRequest::class => Lakeview::video('vid-1', listedVideo(['title' => 'Asked']))]);
    Lesson::factory()->create(['video_id' => 'vid-1']);
    registerLessons();

    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount($first);
    $lakeview->assertSentCount(1);
    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount(1);
    $lakeview->assertSentCount(1);
})->with([
    'no copy' => [null, 0],
    'from before the Search markup' => [['checked_at' => now(), 'search_listing' => null], 0],
    'checked 13 hours ago' => [['checked_at' => now()->subHours(13), 'search_listing' => false], 0],
    'listed, checked 13 hours ago' => [['checked_at' => now()->subHours(13), 'search_listing' => true, 'search_markup' => ['video_object' => VIDEO_OBJECT, 'key_moments' => []]], 1],
]);

it('leaves out a page at the next request after a check finds the switch "Show in search results" off', function () {
    knownVideos(['vid-1' => listedVideo()]);
    Lesson::factory()->create(['video_id' => 'vid-1']);
    registerLessons();
    $this->travel(13)->hours();
    $lakeview = Saloon::fake([GetRequest::class => Lakeview::video('vid-1', listedVideo(['search_listing' => false, 'search_markup' => null]))]);

    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount(1);
    $lakeview->assertSentCount(1);
    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toBe([]);
});

it('asks Lakeview about 50 Videos at most after one answer, those that waited longest first, and about the rest after the next', function () {
    $videos = [];
    foreach (range(1, 51) as $number) {
        $videos[sprintf('vid-%02d', $number)] = listedVideo();
    }
    $lakeview = knownVideos($videos);
    StatusCopy::query()->update(['checked_at' => now()->subDay()]);
    StatusCopy::query()->whereKey('vid-01')->update(['checked_at' => now()->subHours(13)]);
    foreach (array_keys($videos) as $videoId) {
        Lesson::factory()->create(['video_id' => $videoId]);
    }
    registerLessons();

    sitemap();
    $asked = [];
    $lakeview->assertSentCount(50);
    foreach ($lakeview->getRecordedResponses() as $response) {
        $asked[] = basename((string) parse_url($response->getPendingRequest()->getUrl(), PHP_URL_PATH));
    }
    expect($asked)->not->toContain('vid-01');

    sitemap();
    $lakeview->assertSentCount(51);
    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount(51);
    $lakeview->assertSentCount(51);
});

it('is an index of numbered files past the limit of addresses in one file, as the WordPress plugin does', function () {
    knownVideos(['vid-1' => listedVideo()]);
    $lessons = Lesson::factory()->count(3)->create(['video_id' => 'vid-1'])
        ->map(fn (Lesson $lesson): string => "http://localhost/lessons/{$lesson->getKey()}")->all();
    app()->instance(VideoSitemap::class, app()->make(VideoSitemap::class, ['urlsPerFile' => 2]));
    registerLessons();

    $index = sitemap();
    $first = sitemap('/lakeview-video-sitemap-1.xml');
    $second = sitemap('/lakeview-video-sitemap-2.xml');

    expect(texts($index, '/s:sitemapindex/s:sitemap/s:loc'))->toBe(['http://localhost/lakeview-video-sitemap-1.xml', 'http://localhost/lakeview-video-sitemap-2.xml'])
        ->and(texts($first, '/s:urlset/s:url/s:loc'))->toBe(array_slice($lessons, 0, 2))
        ->and(texts($second, '/s:urlset/s:url/s:loc'))->toBe(array_slice($lessons, 2));
    expectGoogleShape($first);
    expectGoogleShape($second);
    foreach (['3', '0', '01'] as $number) {
        $this->get("/lakeview-video-sitemap-{$number}.xml")->assertNotFound();
    }
});

it('has no numbered files within the limit', function () {
    knownVideos(['vid-1' => listedVideo()]);
    Lesson::factory()->count(2)->create(['video_id' => 'vid-1']);
    app()->instance(VideoSitemap::class, app()->make(VideoSitemap::class, ['urlsPerFile' => 2]));
    registerLessons();

    expect(texts(sitemap(), '/s:urlset/s:url/s:loc'))->toHaveCount(2);
    $this->get('/lakeview-video-sitemap-1.xml')->assertNotFound();
});

it('writes the tags of a Video as Google takes them, as the WordPress plugin does', function (array $object, string $tag, ?string $value) {
    knownVideos(['vid-1' => listedVideo(['search_markup' => ['video_object' => $object, 'key_moments' => []]])]);
    Lesson::factory()->create(['video_id' => 'vid-1']);
    registerLessons();

    $sitemap = sitemap();

    expect($sitemap->query('//s:loc')?->length)->toBe(1)
        ->and(videosOf($sitemap)[0][$tag] ?? null)->toBe($value);
})->with([
    'a title that is text, not XML' => [
        [...VIDEO_OBJECT, 'name' => "Tom & Ann's </video:title><loc>https://evil.example.com</loc> \"x\""],
        'title',
        "Tom & Ann's </video:title><loc>https://evil.example.com</loc> \"x\"",
    ],
    'a character that XML cannot hold' => [[...VIDEO_OBJECT, 'name' => "Bread\x0B and butter"], 'title', 'Bread and butter'],
    'no description' => [array_diff_key(VIDEO_OBJECT, ['description' => true]), 'description', 'Tying a bowline'],
    'a long description' => [[...VIDEO_OBJECT, 'description' => str_repeat('é', 3000)], 'description', str_repeat('é', 2048)],
    'a file address' => [[...VIDEO_OBJECT, 'contentUrl' => 'https://play.example.test/search/vid-1/video.m3u8?a=1&b=2'], 'content_loc', 'https://play.example.test/search/vid-1/video.m3u8?a=1&b=2'],
    'no file address' => [VIDEO_OBJECT, 'content_loc', null],
    'an empty file address' => [[...VIDEO_OBJECT, 'contentUrl' => ''], 'content_loc', null],
    'exactly 8 hours' => [[...VIDEO_OBJECT, 'duration' => 'PT8H'], 'duration', '28800'],
    'over 8 hours' => [[...VIDEO_OBJECT, 'duration' => 'PT8H0M1S'], 'duration', null],
    'no length' => [[...VIDEO_OBJECT, 'duration' => 'PT0S'], 'duration', null],
    'not a length' => [[...VIDEO_OBJECT, 'duration' => 'four minutes'], 'duration', null],
]);
