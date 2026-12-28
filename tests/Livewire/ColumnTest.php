<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Sdk\Lakeview as Sdk;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Filament\Resources\Lessons\Pages\ListLessons;
use Workbench\App\Models\Lesson;

/** @param  array<string, mixed>  $attributes */
function copyOf(string $videoId, string $status, array $attributes = []): StatusCopy
{
    return StatusCopy::create(['video_id' => $videoId, 'status' => $status, 'checked_at' => now(), ...$attributes]);
}

function listLessons(?string ...$videoIds): Testable
{
    foreach ($videoIds as $videoId) {
        Lesson::factory()->create(['video_id' => $videoId]);
    }

    return Livewire::test(ListLessons::class);
}

/**
 * Sends the one call that the page makes after the table shows.
 *
 * @return array<string, string> The new content of each cell that was checked, by Video ID.
 */
function checkTable(Testable $page): array
{
    $page->call('callTableColumnMethod', 'video_id', (string) Lesson::value('id'), 'checkVideos');

    return array_column($page->effects['returns'][0], 'html', 'id');
}

/** @return list<string> The Videos that Lakeview was asked for. */
function askedFor(): array
{
    return array_map(
        fn ($response) => basename($response->getPendingRequest()->getUrl()),
        Saloon::mockClient()->getRecordedResponses(),
    );
}

it('shows the poster from the Status Copy, without a call to Lakeview', function () {
    signIn();
    Saloon::fake([]);
    copyOf('vid-1', 'ready', ['title' => 'Known title', 'poster_url' => 'https://player.invalid/embed/vid-1/poster']);

    listLessons('vid-1')->assertSeeHtml('src="https://player.invalid/embed/vid-1/poster"')->assertSee('Known title');

    Saloon::assertNothingSent();
});

it('shows a label for a Video that is not ready', function (string $status, string $label) {
    signIn();
    Saloon::fake([]);
    copyOf('vid-1', $status);

    listLessons('vid-1')->assertSee($label)->assertDontSeeHtml('<img');
})->with([
    ['pending', 'Processing'],
    ['uploading', 'Processing'],
    ['processing', 'Processing'],
    ['failed', 'Failed'],
    ['cancelled', 'Failed'],
    ['rejected', 'Over a limit'],
    ['archived', 'Archived'],
    ['missing', 'Not in Lakeview'],
]);

it('shows a placeholder for a lesson without a Video, and a neutral label for a Video that was never checked', function () {
    signIn();
    Saloon::fake([]);

    listLessons(null)->assertSee('No video')->assertDontSee('Not checked yet');
    listLessons('vid-imported')->assertSee('Not checked yet');
    Saloon::assertNothingSent();
});

it('does not make more queries for more rows', function () {
    signIn();
    Saloon::fake([]);
    $count = function (int $from, int $to): int {
        foreach (range($from, $to) as $number) {
            copyOf("vid-{$number}", 'ready', ['title' => "Video {$number}"]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = listLessons(...array_map(fn (int $number) => "vid-{$number}", range($from, $to)));
        $page->assertSee("Video {$to}");

        // Without the queries that make the lessons.
        return count(array_filter(DB::getQueryLog(), fn (array $query) => str_starts_with($query['query'], 'select')));
    };

    expect($count(1, 2))->toBe($count(3, 10));
});

it('checks the Videos that are not final, and gives their cells new content', function () {
    signIn();
    $this->freezeSecond();
    copyOf('vid-final', 'ready');
    copyOf('vid-changes', 'processing', ['title' => 'Old title']);
    copyOf('vid-gone', 'processing', ['title' => 'Last title', 'checked_at' => now()->subDay()]);
    Saloon::fake([
        '*/videos/vid-changes' => Lakeview::video('vid-changes', ['status' => 'ready', 'title' => 'New title', 'duration' => 238, 'thumbnail_url' => 'https://storage.example.test/signed']),
        '*/videos/vid-imported' => Lakeview::video('vid-imported', ['status' => 'failed']),
        '*/videos/vid-gone' => Lakeview::error(404, 'resource_not_found'),
    ]);

    $cells = checkTable($page = listLessons('vid-final', 'vid-changes', 'vid-changes', null, 'vid-imported', 'vid-gone', '../uploads'));

    expect($cells)->toHaveKeys(['vid-changes', 'vid-imported', 'vid-gone'])->toHaveCount(3)
        ->and($cells['vid-changes'])->toContain('https://player.invalid/embed/vid-changes/poster', 'New title')->not->toContain('Processing')
        ->and($cells['vid-imported'])->toContain('Failed')
        ->and($cells['vid-gone'])->toContain('Not in Lakeview')
        ->and(askedFor())->toEqualCanonicalizing(['vid-changes', 'vid-imported', 'vid-gone'])
        ->and(StatusCopy::find('vid-gone'))->status->toBe('missing')->title->toBe('Last title')->checked_at->equalTo(now())->toBeTrue()
        ->and(StatusCopy::find('vid-changes')->only(['status', 'title', 'duration']))->toBe(['status' => 'ready', 'title' => 'New title', 'duration' => 238]);
    // The answer has only the cells, so the check never draws the table again.
    expect($page->effects)->not->toHaveKey('html');
});

it('checks at most 10 Videos, and those that waited longest first', function () {
    signIn();
    foreach (range(1, 12) as $number) {
        copyOf("vid-{$number}", 'processing', ['checked_at' => now()->subMinutes($number)]);
    }
    Saloon::fake([GetRequest::class => fn (PendingRequest $request) => Lakeview::video(basename($request->getUrl()))]);
    $page = listLessons(...array_map(fn (int $number) => "vid-{$number}", range(1, 12)))->set('tableRecordsPerPage', 25);

    checkTable($page);

    expect(askedFor())->toHaveCount(10)->not->toContain('vid-1', 'vid-2');
});

it('asks for nothing when each status is final', function () {
    signIn();
    Saloon::fake([]);
    copyOf('vid-1', 'ready');

    expect(checkTable(listLessons('vid-1', null)))->toBe([]);

    Saloon::assertNothingSent();
});

it('makes no more queries for a check of more Videos', function () {
    signIn();
    Saloon::fake([GetRequest::class => fn (PendingRequest $request) => Lakeview::video(basename($request->getUrl()))]);
    $count = function (string ...$videoIds): int {
        $page = listLessons(...$videoIds);
        DB::flushQueryLog();
        DB::enableQueryLog();
        checkTable($page);

        return count(DB::getQueryLog());
    };

    expect($count('vid-1'))->toBe($count(...array_map(fn (int $number) => "vid-{$number}", range(2, 9))));
});

it('keeps the Status Copy when Lakeview does not answer', function (MockResponse $answer) {
    signIn();
    Exceptions::fake();
    $copy = copyOf('vid-1', 'processing');
    Saloon::fake(['*/videos/vid-1' => $answer, '*/videos/vid-2' => Lakeview::video('vid-2', ['status' => 'failed'])]);

    expect(checkTable(listLessons('vid-1', 'vid-2')))->toHaveKeys(['vid-2'])->toHaveCount(1);

    expect(StatusCopy::find('vid-1')->getAttributes())->toBe($copy->fresh()->getAttributes());
    Exceptions::assertNothingReported();
})->with([
    'an error in Lakeview' => [fn () => Lakeview::error(500, 'server_error')],
    'too many calls' => [fn () => Lakeview::error(429, 'rate_limited')],
    'no connection' => [fn () => MockResponse::make()->throw(fn (PendingRequest $request) => new FatalRequestException(new Exception('No route to host'), $request))],
    'an answer that is not from Lakeview' => [fn () => MockResponse::make('<h1>Down for a moment</h1>')],
]);

it('tells the developer once when the setup is broken, and the table stays', function () {
    signIn();
    Exceptions::fake();
    Saloon::fake([GetRequest::class => Lakeview::error(401, 'unauthenticated')]);

    expect(checkTable(listLessons('vid-1', 'vid-2')))->toBe([]);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), 'Lakeview refused the token.'));
});

it('works without the table of the Status Copy', function () {
    signIn();
    Schema::drop('lakeview_status_copies');
    Exceptions::fake();
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'failed'])]);

    $page = listLessons('vid-1')->assertSee('Not checked yet');

    expect(checkTable($page)['vid-1'])->toContain('Failed');
    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), 'php artisan vendor:publish --tag=lakeview-filament-migrations'));
});

it('keeps the table when the token has a line break, and tells the developer', function () {
    signIn();
    config(['lakeview-sdk.token' => "lkv_secret\nvalue"]);
    app()->forgetInstance(Sdk::class);
    Exceptions::fake();
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1')]);

    expect(checkTable(listLessons('vid-1')))->toBe([]);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), 'has a space or a line break in it') && ! str_contains((string) $problem, 'lkv_secret'));
});
