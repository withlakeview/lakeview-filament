<?php

declare(strict_types=1);

use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Tests\Support\StandIn;
use Lakeview\Sdk\Lakeview;
use Pest\Browser\Execution;
use Pest\Browser\Playwright\Playwright;
use Workbench\App\Models\Lesson;

/** Makes a lesson for each Video, with a Status Copy that says "processing". */
function lessonsInProcess(int $from, int $to): void
{
    foreach (range($from, $to) as $number) {
        Lesson::factory()->create(['title' => "Lesson {$number}", 'video_id' => "vid-{$number}"]);
        StatusCopy::create(['video_id' => "vid-{$number}", 'status' => 'processing', 'checked_at' => now()]);
    }
}

/** @return array<string, list<array<string, mixed>>> For the setting `videos` of the stand-in. */
function failedVideos(int $count): array
{
    return array_fill_keys(array_map(fn (int $number) => "vid-{$number}", range(1, $count)), [['status' => 'failed']]);
}

/** @return list<string> */
function callsForVideos(StandIn $standIn): array
{
    return array_values(array_filter($standIn->calls(), fn (string $call) => $call === 'GET /videos/:id'));
}

/**
 * Waits until the stand-in has this number of checks of a Video, for as long as the assertions
 * of a page wait. The panel of a test runs in the process of the test, so a call that the page
 * starts after it shows gets to Lakeview only while the test waits.
 */
function expectChecks(StandIn $standIn, int $count): void
{
    $end = microtime(true) + Playwright::timeout() / 1000;

    // Each look at the stand-in uses a new connection, so the test looks 10 times a second.
    while (count(callsForVideos($standIn)) < $count && microtime(true) < $end) {
        Execution::instance()->wait(0.1);
    }

    expect(callsForVideos($standIn))->toHaveCount($count);
}

it('changes the labels by itself after the table shows, and a click opens the lesson', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'ready', 'title' => 'Tying a bowline']], 'vid-2' => [['status' => 'failed']]]]);
    lessonsInProcess(1, 2);
    $imported = Lesson::factory()->create(['title' => 'Imported', 'video_id' => 'vid-3']);

    $page = visit('/admin/lessons');

    $page->assertSee('Failed')->assertSee('Not in Lakeview')->assertDontSee('Processing')->assertDontSee('Not checked yet')
        ->assertPresent('.lakeview-video-cell img')
        ->assertAttribute('.lakeview-video-cell img', 'src', "{$this->standIn->url}/embed/vid-1/poster");
    $page->wait(1);
    expect(callsForVideos($this->standIn))->toHaveCount(3);

    $page->click('.fi-ta-row:last-child .lakeview-video-cell-poster')->assertPathIs("/admin/lessons/{$imported->getKey()}");
});

it('checks the Videos of the next page when I go there', function () {
    signIn();
    $this->standIn(['videos' => failedVideos(12)]);
    lessonsInProcess(1, 12);

    $page = visit('/admin/lessons')->assertSee('Lesson 10')->assertSee('Failed')->assertDontSee('Processing');
    expectChecks($this->standIn, 10);

    $page->click('.fi-pagination-items [rel="next"]')->assertSee('Lesson 12')->assertSee('Failed')->assertDontSee('Processing');
    expectChecks($this->standIn, 12);
});

it('asks for all Videos at the same time, and gives up on a slow Lakeview', function () {
    signIn();
    lessonsInProcess(1, 10);

    $this->standIn(['videos' => failedVideos(10), 'checkDelay' => 1000]);
    $start = microtime(true);
    visit('/admin/lessons')->assertSee('Lesson 10')->assertSee('Failed')->assertDontSee('Processing');
    expect(microtime(true) - $start)->toBeLessThan(4);

    StatusCopy::query()->update(['status' => 'processing']);
    $this->standIn(['videos' => failedVideos(10), 'checkDelay' => 20_000]);
    $start = microtime(true);
    $page = visit('/admin/lessons')->assertSee('Processing')->assertDontSee('Failed');
    // The panel of a test answers one request at a time, so this click waits for the check.
    $page->wait(1)->click('.fi-ta-row:first-child .lakeview-video-cell-poster')->assertSee('View Lesson');
    // Lakeview needs 20 seconds to answer. The limit leaves time for a busy computer.
    expect(microtime(true) - $start)->toBeGreaterThan(4)->toBeLessThan(15);
    // The table asks once for each of its 10 Videos, and the page of the lesson asks once for its own.
    expectChecks($this->standIn, 11);
});

it('opens and works when Lakeview cannot be reached', function () {
    signIn();
    config(['lakeview-sdk.base_url' => 'http://127.0.0.1:1/api/v1']);
    app()->forgetInstance(Lakeview::class);
    lessonsInProcess(1, 11);
    StatusCopy::find('vid-1')->update(['status' => 'ready', 'title' => 'Known title']);

    $page = visit('/admin/lessons')->assertSee('Known title')->assertSee('Processing');
    $page->wait(1)->assertSee('Processing')->assertNoJavaScriptErrors()
        ->click('.fi-pagination-items [rel="next"]')->assertSee('Lesson 11')->assertSee('Processing');
});

it('does not bring the old table back with a late answer, or hold the table in Livewire 4', function () {
    signIn();
    $this->standIn(['videos' => failedVideos(12)]);
    lessonsInProcess(1, 12);
    $page = visit('/admin/lessons')->assertSee('Failed');
    delayAnswers($page, 'checkVideos', 2500);

    $page->click('.fi-pagination-items [rel="next"]')->assertSee('Lesson 12')->assertSee('Processing');
    // The check of this page is on its way now.
    $page->wait(0.5);
    $start = microtime(true);
    $page->click('.fi-pagination-items [rel="prev"]')->assertSee('Lesson 10');
    expect(microtime(true) - $start)->toBeLessThan(hasLivewire4() ? 2 : 4);

    $page->wait(4)->assertSee('Showing 1 to 10');
});

it('shows the next page when I go there at the moment that the check starts', function () {
    signIn();
    $this->standIn(['videos' => failedVideos(12)]);
    lessonsInProcess(1, 12);
    $page = visit('/admin/lessons')->assertSee('Failed');
    // Livewire sends two calls that start together as one.
    $page->script(<<<'JS'
        (() => {
            const isCheck = ({ params }) => params[2] === 'checkVideos'
            const goBack = () => document.querySelector('.fi-pagination-items [rel="prev"] button').click()
            const stop = Livewire.interceptAction
                ? Livewire.interceptAction(({ action }) => isCheck(action) && (stop(), queueMicrotask(goBack)))
                : Livewire.hook('commit.pooling', ({ commits }) =>
                    [...commits].some(({ calls }) => calls.some(isCheck)) && (stop(), goBack()))
        })()
    JS);

    $page->click('.fi-pagination-items [rel="next"]')->wait(1)->assertSee('Showing 1 to 10')->assertDontSee('Processing');
});
