<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Models\Lesson;

const VIDEO_OBJECT = [
    '@context' => 'https://schema.org',
    '@type' => 'VideoObject',
    'name' => 'Tying a bowline',
    'description' => 'The knot that does not slip.',
    'thumbnailUrl' => 'https://play.example.test/embed/01JZ0000000000000000000000/poster?g=2',
    'uploadDate' => '2026-12-01T10:00:00+00:00',
    'duration' => 'PT4M13S',
    'embedUrl' => 'https://play.example.test/embed/01JZ0000000000000000000000',
];

/** @param  array<string, mixed>  $attributes */
function listedVideo(array $attributes = []): array
{
    return [
        'status' => 'ready',
        'title' => 'Tying a bowline',
        'duration' => 253,
        'resolution_width' => 1920,
        'resolution_height' => 1080,
        'search_listing' => true,
        'search_markup' => [
            'video_object' => VIDEO_OBJECT,
            'key_moments' => [
                ['name' => 'The loop', 'start_offset' => 0, 'end_offset' => 90],
                ['name' => 'The rabbit', 'start_offset' => 90, 'end_offset' => 253],
            ],
        ],
        ...$attributes,
    ];
}

/** Lakeview answers once with this Video, and the Status Copy keeps the answer, as after a check in the panel. */
function knownVideo(array $attributes): void
{
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', $attributes)]);
    app(VideoLibrary::class)->check('vid-1');
}

/** @return list<array<string, mixed>> The content of each JSON-LD block of the page. */
function jsonLdOf(string $html): array
{
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $blocks);

    return array_map(static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $blocks[1]);
}

it('prints the player and the Search markup of a listed Video, with a Clip for each key moment', function () {
    knownVideo(listedVideo());
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $html = $this->get("/lessons/{$lesson->getKey()}?ref=mail")->assertOk()->getContent();

    expect($html)->toContain('<iframe')->toContain('src="https://player.invalid/embed/vid-1"')
        ->and(jsonLdOf($html))->toBe([[...VIDEO_OBJECT, 'hasPart' => [
            [
                '@type' => 'Clip',
                'name' => 'The loop',
                'startOffset' => 0,
                'endOffset' => 90,
                'url' => "http://localhost/lessons/{$lesson->getKey()}?ref=mail&lakeview_t=0",
            ],
            [
                '@type' => 'Clip',
                'name' => 'The rabbit',
                'startOffset' => 90,
                'endOffset' => 253,
                'url' => "http://localhost/lessons/{$lesson->getKey()}?ref=mail&lakeview_t=90",
            ],
        ]]]);
});

it('prints only the player for a Video that is not listed', function () {
    knownVideo(listedVideo(['search_listing' => false, 'search_markup' => null]));
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $html = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();

    expect($html)->toContain('src="https://player.invalid/embed/vid-1"')
        ->and(jsonLdOf($html))->toBe([]);
});

it('prints only the player for a Video without a Status Copy, and asks Lakeview after the page is sent', function () {
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', listedVideo())]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $first = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();
    $second = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();

    expect($first)->toContain('src="https://player.invalid/embed/vid-1"')
        ->and(jsonLdOf($first))->toBe([])
        ->and(jsonLdOf($second)[0]['name'])->toBe('Tying a bowline');
    Saloon::assertSentCount(1);
});

it('writes the Search markup so that a title cannot end the script element', function () {
    $title = 'Knots</script><script>alert(1)</script>';
    knownVideo(listedVideo(['search_markup' => ['video_object' => [...VIDEO_OBJECT, 'name' => $title], 'key_moments' => []]]));
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $html = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)')
        ->and(jsonLdOf($html))->toBe([[...VIDEO_OBJECT, 'name' => $title]]);
});

it('starts the player at the time in the address of the page', function (string $query, string $src) {
    knownVideo(listedVideo());
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $html = $this->get("/lessons/{$lesson->getKey()}{$query}")->assertOk()->getContent();

    expect($html)->toContain("src=\"{$src}\"");
})->with([
    ['?lakeview_t=90', 'https://player.invalid/embed/vid-1?start=90'],
    ['?ref=mail&lakeview_t=90', 'https://player.invalid/embed/vid-1?start=90'],
    ['?lakeview_t=0', 'https://player.invalid/embed/vid-1'],
    ['?lakeview_t=ninety', 'https://player.invalid/embed/vid-1'],
    ['?lakeview_t[]=90', 'https://player.invalid/embed/vid-1'],
    ['?t=90', 'https://player.invalid/embed/vid-1'],
]);

it('asks Lakeview again after the page is sent, when the Status Copy is old', function (array $copy) {
    StatusCopy::create(['video_id' => 'vid-1', 'status' => 'ready', 'title' => 'Tying a bowline', ...$copy]);
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', listedVideo())]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $first = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();
    $second = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();

    expect(jsonLdOf($first))->toBe([])->and(jsonLdOf($second))->toHaveCount(1);
})->with([
    'from before the Search markup' => [['checked_at' => now(), 'search_listing' => null]],
    'checked 13 hours ago' => [['checked_at' => now()->subHours(13), 'search_listing' => false]],
]);

it('does not ask Lakeview for a Status Copy of the last 12 hours', function () {
    knownVideo(listedVideo());
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);
    $this->travel(11)->hours();

    $this->get("/lessons/{$lesson->getKey()}")->assertOk();

    Saloon::assertSentCount(1);
});

it('asks a Lakeview that does not answer at most once a minute for a Video', function () {
    Saloon::fake([GetRequest::class => Lakeview::error(503, 'service_unavailable')]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $this->get("/lessons/{$lesson->getKey()}")->assertOk();
    $this->get("/lessons/{$lesson->getKey()}")->assertOk();
    Saloon::assertSentCount(1);

    $this->travel(61)->seconds();
    $this->get("/lessons/{$lesson->getKey()}")->assertOk();
    Saloon::assertSentCount(2);
});

it('prints nothing for a lesson without a Video', function () {
    Saloon::fake([]);
    $lesson = Lesson::factory()->create(['video_id' => null]);

    expect($this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent())->not->toContain('<iframe');
    Saloon::assertNothingSent();
});

it('gives the player the shape of the Video', function (array $size, string $ratio) {
    knownVideo(listedVideo($size));
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    expect($this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent())->toContain("aspect-ratio: {$ratio}");
})->with([
    'upright' => [['resolution_width' => 1080, 'resolution_height' => 1920], '1080 / 1920'],
    'not known yet' => [['resolution_width' => null, 'resolution_height' => null], '16 / 9'],
]);

it('shows the player on a site that did not run the new migration yet, and says how to add it', function () {
    Exceptions::fake();
    Schema::drop('lakeview_status_copies');
    (require __DIR__.'/../../database/migrations/2026_12_28_000000_create_lakeview_status_copies_table.php')->up();
    DB::table('lakeview_status_copies')->insert(['video_id' => 'vid-1', 'status' => 'ready', 'title' => 'Tying a bowline', 'checked_at' => now()]);
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', listedVideo())]);
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $html = $this->get("/lessons/{$lesson->getKey()}")->assertOk()->getContent();

    expect($html)->toContain('src="https://player.invalid/embed/vid-1"')
        ->and(jsonLdOf($html))->toBe([]);
    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), 'If its table or a column is missing, run: php artisan vendor:publish --tag=lakeview-filament-migrations && php artisan migrate'));
});
