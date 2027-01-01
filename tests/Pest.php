<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lakeview\Filament\Tests\BrowserTestCase;
use Lakeview\Filament\Tests\Support\StandIn;
use Lakeview\Filament\Tests\TestCase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Filament\Resources\Lessons\Pages\EditLesson;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

const PREPARING = 'Lakeview is preparing your video. You can save now.';
const NOT_FINISHED = "The upload didn't finish. Try it again.";
const READY = ['vid-1' => [['status' => 'ready', 'title' => 'Tying a bowline', 'duration' => 238]]];
const UNAVAILABLE = "Video uploads aren't available right now.";

/** The `VideoObject` of the Search markup, as Lakeview gives it for a listed Video. */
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

/**
 * A Video that is ready, with "Show in search results" on, as Lakeview gives it.
 *
 * @param  array<string, mixed>  $attributes
 */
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

pest()->extend(TestCase::class)->in('Livewire', 'Page');
pest()->extend(BrowserTestCase::class)->in('Browser');
pest()->browser()->timeout(10_000);

function signIn(?User $user = null): User
{
    $user ??= User::factory()->create();
    test()->actingAs($user);

    return $user;
}

/**
 * Calls a method on the video field as the browser does, and gives the answer. Null means that Filament refused the call.
 *
 * @param  array<string, mixed>  $arguments
 * @return ?array<string, mixed>
 */
function callField(Testable $page, string $method, array $arguments = [], string $field = 'form.video_id'): ?array
{
    $page->call('callSchemaComponentMethod', $field, $method, $arguments);

    return $page->effects['returns'][0];
}

/** Makes the table as the first version of the package did, with one Status Copy in it, for vid-1. */
function tableOfFirstVersion(): void
{
    Schema::drop('lakeview_status_copies');
    (require __DIR__.'/../database/migrations/2026_12_28_000000_create_lakeview_status_copies_table.php')->up();
    DB::table('lakeview_status_copies')->insert(['video_id' => 'vid-1', 'status' => 'ready', 'title' => 'Tying a bowline', 'checked_at' => now()]);
}

function editLesson(?Lesson $lesson = null): Testable
{
    return Livewire::test(EditLesson::class, ['record' => ($lesson ?? Lesson::factory()->create())->getKey()]);
}

/** Opens the form of a lesson in the browser, and waits until the video field is there. */
function openLesson(Lesson $lesson): AwaitableWebpage
{
    return visit("/admin/lessons/{$lesson->getKey()}/edit")->assertPresent('[id="form.video_id"]');
}

/** Drops a file on the video field, as a person does from a folder. `$lastChanged` is in milliseconds. */
function dropFile(AwaitableWebpage $page, string $name, int $size, string $fieldId = 'form.video_id', int $lastChanged = 1_700_000_000_000): void
{
    $page->script(<<<JS
        (async () => {
            const field = document.getElementById('{$fieldId}').closest('[x-data^="lakeviewVideo"]')
            for (let tries = 0; typeof Alpine.\$data(field).send !== 'function'; tries++) {
                if (tries === 100) throw new Error('The video field did not start.')
                await new Promise((resolve) => setTimeout(resolve, 50))
            }
            const dataTransfer = new DataTransfer()
            dataTransfer.items.add(new File(['a'.repeat({$size})], '{$name}', { lastModified: {$lastChanged} }))
            field.dispatchEvent(new DragEvent('drop', { dataTransfer, bubbles: true, cancelable: true }))
        })()
    JS);
}

/** Stands in for the file window of the browser, which then gives this file. */
function pickFile(AwaitableWebpage $page, string $name): void
{
    $page->script(<<<JS
        document.getElementById('form.video_id').addEventListener('click', (event) => {
            event.preventDefault()
            const files = new DataTransfer()
            files.items.add(new File(['aaaaaaaaaa'], '{$name}'))
            event.target.files = files.files
            event.target.dispatchEvent(new Event('change', { bubbles: true }))
        })
    JS);
}

/**
 * Keeps back each answer to a request that names this method. The delay is in the browser,
 * because the panel of a test answers one request at a time.
 */
function delayAnswers(AwaitableWebpage $page, string $method, int $milliseconds): void
{
    $page->script(<<<JS
        (() => {
            const send = window.fetch
            window.fetch = async (url, options) => {
                const response = await send(url, options)
                if (String(options?.body).includes('{$method}')) await new Promise((resolve) => setTimeout(resolve, {$milliseconds}))
                return response
            }
        })()
    JS);
}

/** Uses the menu of the Replace button. */
function replaceWith(AwaitableWebpage $page, string $choice): void
{
    $page->press('Replace')->click(".fi-dropdown-panel:visible .fi-dropdown-list-item:has-text('{$choice}')");
}

/** Makes the waits between two tries short. */
function shortenWaits(AwaitableWebpage $page): void
{
    $page->script('(() => { const wait = window.setTimeout; window.setTimeout = (run, time, ...rest) => wait(run, time / 20, ...rest) })()');
}

/** @return list<int> How many times each part reached storage, in the order of the parts. */
function timesSent(StandIn $standIn): array
{
    $times = array_count_values(array_column($standIn->parts(), 'number'));
    ksort($times);

    return array_values($times);
}

/** In Livewire 3, under Filament 4, the calls of a page wait for each other. In Livewire 4, a check runs next to them. */
function hasLivewire4(): bool
{
    return version_compare((string) InstalledVersions::getVersion('livewire/livewire'), '4', '>=');
}
