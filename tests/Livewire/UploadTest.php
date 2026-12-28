<?php

declare(strict_types=1);

use Lakeview\Filament\Forms\LakeviewVideo;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Filament\Tests\TestCase;
use Lakeview\Sdk\Requests\Uploads\CreateSessionRequest;
use Lakeview\Sdk\Requests\Uploads\FinalizeRequest;
use Lakeview\Sdk\Requests\Uploads\GetRequest as GetSessionRequest;
use Lakeview\Sdk\Requests\Uploads\ResumeSessionRequest;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Livewire\Livewire;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Filament\Resources\Lessons\Pages\EditLesson;
use Workbench\App\Filament\Resources\Lessons\Pages\ViewLesson;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

it('turns a file into an Attached Video', function () {
    signIn();
    $lesson = Lesson::factory()->create();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 2, stored: [1, 2]),
        FinalizeRequest::class => Lakeview::video('vid-1', status: 201),
        GetRequest::class => Lakeview::video('vid-1'),
    ]);

    $page = Livewire::test(EditLesson::class, ['record' => $lesson->getKey()]);
    $started = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]);

    expect($started)->toMatchArray(['ok' => true, 'partSize' => 4, 'parts' => [
        ['number' => 1, 'url' => 'https://storage.example.test/1'],
        ['number' => 2, 'url' => 'https://storage.example.test/2'],
    ]]);

    expect(callField($page, 'finishUpload', ['reference' => $started['reference']]))->toBe(['ok' => true]);
    $page->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh()->video_id)->toBe('vid-1');
});

/** Starts an upload as the signed-in person, and gives the sealed reference. */
function startedUpload(): string
{
    return callField(editLesson(), 'startUpload', ['name' => 'lesson.mp4', 'size' => 8])['reference'];
}

it('refuses every upload call for a disabled field', function () {
    signIn();
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201)]);
    $reference = startedUpload();

    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->disabled(), during: function () use ($reference) {
        $page = editLesson();

        expect(callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
            ->and(callField($page, 'finishUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    });

    Saloon::assertSentCount(1);
});

it('refuses every upload call for a hidden field', function () {
    signIn();
    Saloon::fake([]);

    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->hidden(), during: function () {
        $page = editLesson();

        expect(callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))->toBeNull()
            ->and(callField($page, 'finishUpload', ['reference' => 'any']))->toBeNull();
    });

    Saloon::assertNothingSent();
});

it('refuses every upload call from a person who can only view', function () {
    signIn(User::factory()->viewer()->create());
    Saloon::fake([]);

    $page = Livewire::test(ViewLesson::class, ['record' => Lesson::factory()->create()->getKey()]);

    expect(callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
        ->and(callField($page, 'finishUpload', ['reference' => 'any']))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    editLesson()->assertForbidden();
    Saloon::assertNothingSent();
});

it('refuses an upload call on a view page, also when the field itself is enabled', function () {
    signIn(User::factory()->viewer()->create());
    Saloon::fake([]);

    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->disabled(false), during: function () {
        $page = Livewire::test(ViewLesson::class, ['record' => Lesson::factory()->create()->getKey()]);

        expect(callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    });

    Saloon::assertNothingSent();
});

it('refuses a changed reference', function (mixed $reference) {
    signIn();
    Saloon::fake([]);

    expect(callField(editLesson(), 'finishUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused']);

    Saloon::assertNothingSent();
})->with([
    'an ID that is not sealed' => ['u-1'],
    'nothing' => [null],
    'a list' => [['u-1']],
    'other sealed content' => [fn () => encrypt('u-1')],
]);

it('refuses the reference of another person', function () {
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201)]);
    signIn();
    $reference = startedUpload();

    signIn();

    expect(callField(editLesson(), 'finishUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    Saloon::assertSentCount(1);
});

it('refuses a file without a name or a size', function (mixed $name, mixed $size) {
    signIn();
    Saloon::fake([]);

    expect(callField(editLesson(), 'startUpload', ['name' => $name, 'size' => $size]))->toMatchArray(['ok' => false]);

    Saloon::assertNothingSent();
})->with([
    'no name' => ['', 8],
    'a list as the name' => [['lesson.mp4'], 8],
    'an empty file' => ['lesson.mp4', 0],
    'a word as the size' => ['lesson.mp4', 'large'],
]);

it('uses the Video that Lakeview made when the answer to finalize is lost', function () {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 2, stored: [1, 2]),
        FinalizeRequest::class => Lakeview::error(500, 'server_error'),
        GetSessionRequest::class => Lakeview::session(['status' => 'completed', 'video_id' => 'vid-1']),
    ]);
    $page = editLesson();
    $reference = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8])['reference'];

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toBe(['ok' => true]);

    $page->assertSchemaStateSet(['video_id' => 'vid-1']);
    Saloon::mockClient()->assertSentCount(1, CreateSessionRequest::class);
});

it('gives the same Video when the browser asks to finish again', function () {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::error(409, 'conflict'),
        GetSessionRequest::class => Lakeview::session(['status' => 'completed', 'video_id' => 'vid-1']),
    ]);
    $page = editLesson();
    $reference = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8])['reference'];

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toBe(['ok' => true]);

    $page->assertSchemaStateSet(['video_id' => 'vid-1']);
    Saloon::assertNotSent(FinalizeRequest::class);
});

it('tells the browser why there is no Video', function (array $answers, string $reason) {
    signIn();
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201), ...$answers]);
    $page = editLesson();
    $reference = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8])['reference'];

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => $reason]);

    $page->assertSchemaStateSet(['video_id' => null]);
})->with([
    'a part is missing' => [[ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 2, stored: [1])], 'not_yet'],
    'Lakeview is still busy' => [[
        ResumeSessionRequest::class => Lakeview::error(409, 'conflict'),
        GetSessionRequest::class => Lakeview::session(['status' => 'finalizing']),
    ], 'not_yet'],
    'Lakeview is not available' => [[ResumeSessionRequest::class => Lakeview::error(500, 'server_error')], 'not_yet'],
    'the upload failed' => [[
        ResumeSessionRequest::class => Lakeview::error(409, 'conflict'),
        GetSessionRequest::class => Lakeview::session(['status' => 'failed']),
    ], 'ended'],
    'the upload is too old' => [[ResumeSessionRequest::class => Lakeview::error(404, 'resource_not_found')], 'ended'],
    'the token is refused' => [[ResumeSessionRequest::class => Lakeview::error(401, 'unauthenticated')], 'unavailable'],
]);

it('keeps the token out of the page and out of the answers', function () {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::error(401, 'unauthenticated'),
    ]);
    $page = editLesson();
    $started = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]);
    $finished = callField($page, 'finishUpload', ['reference' => $started['reference']]);

    expect($page->html().json_encode([$started, $finished, $page->snapshot]))->not->toContain(TestCase::TOKEN);
});
