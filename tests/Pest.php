<?php

declare(strict_types=1);

use Lakeview\Filament\Tests\BrowserTestCase;
use Lakeview\Filament\Tests\TestCase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Filament\Resources\Lessons\Pages\EditLesson;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

pest()->extend(TestCase::class)->in('Livewire');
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

function editLesson(?Lesson $lesson = null): Testable
{
    return Livewire::test(EditLesson::class, ['record' => ($lesson ?? Lesson::factory()->create())->getKey()]);
}

/** Opens the form of a lesson in the browser, and waits until the video field is there. */
function openLesson(Lesson $lesson): AwaitableWebpage
{
    return visit("/admin/lessons/{$lesson->getKey()}/edit")->assertPresent('[id="form.video_id"]');
}

/** Drops a file on the video field, as a person does from a folder. */
function dropFile(AwaitableWebpage $page, string $name, int $size, string $fieldId = 'form.video_id'): void
{
    $page->script(<<<JS
        (async () => {
            const field = document.getElementById('{$fieldId}').closest('[x-data^="lakeviewVideo"]')
            for (let tries = 0; typeof Alpine.\$data(field).send !== 'function'; tries++) {
                if (tries === 100) throw new Error('The video field did not start.')
                await new Promise((resolve) => setTimeout(resolve, 50))
            }
            const dataTransfer = new DataTransfer()
            dataTransfer.items.add(new File(['a'.repeat({$size})], '{$name}'))
            field.dispatchEvent(new DragEvent('drop', { dataTransfer, bubbles: true, cancelable: true }))
        })()
    JS);
}
