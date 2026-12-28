<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Lakeview\Filament\Forms\LakeviewVideo;
use Lakeview\Filament\Library\UploadProblem;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Filament\Tests\TestCase;
use Lakeview\Sdk\Requests\Uploads\CancelRequest;
use Lakeview\Sdk\Requests\Uploads\CreateSessionRequest;
use Lakeview\Sdk\Requests\Uploads\FinalizeRequest;
use Lakeview\Sdk\Requests\Uploads\GetRequest as GetSessionRequest;
use Lakeview\Sdk\Requests\Uploads\ResumeSessionRequest;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Lakeview\Sdk\Requests\Videos\UpdateRequest;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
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
        UpdateRequest::class => Lakeview::video('vid-1'),
    ]);

    $page = Livewire::test(EditLesson::class, ['record' => $lesson->getKey()]);
    $started = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]);

    expect($started)->toMatchArray(['ok' => true, 'partSize' => 4, 'parts' => [
        ['number' => 1, 'url' => 'https://storage.example.test/1'],
        ['number' => 2, 'url' => 'https://storage.example.test/2'],
    ]]);

    expect(callField($page, 'finishUpload', ['reference' => $started['reference']]))->toBe(['ok' => true, 'videoId' => 'vid-1']);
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
            ->and(callField($page, 'resumeUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
            ->and(callField($page, 'findUnfinishedUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
            ->and(callField($page, 'cancelUpload', ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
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
            ->and(callField($page, 'resumeUpload', ['reference' => 'any']))->toBeNull()
            ->and(callField($page, 'findUnfinishedUpload', ['reference' => 'any']))->toBeNull()
            ->and(callField($page, 'cancelUpload', ['reference' => 'any']))->toBeNull()
            ->and(callField($page, 'finishUpload', ['reference' => 'any']))->toBeNull();
    });

    Saloon::assertNothingSent();
});

it('refuses every upload call from a person who can only view', function () {
    signIn(User::factory()->viewer()->create());
    Saloon::fake([]);

    $page = Livewire::test(ViewLesson::class, ['record' => Lesson::factory()->create()->getKey()]);

    expect(callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))->toMatchArray(['ok' => false, 'reason' => 'refused'])
        ->and(callField($page, 'resumeUpload', ['reference' => 'any']))->toMatchArray(['ok' => false, 'reason' => 'refused'])
        ->and(callField($page, 'findUnfinishedUpload', ['reference' => 'any']))->toMatchArray(['ok' => false, 'reason' => 'refused'])
        ->and(callField($page, 'cancelUpload', ['reference' => 'any']))->toMatchArray(['ok' => false, 'reason' => 'refused'])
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

it('refuses a changed reference', function (string $method, mixed $reference) {
    signIn();
    Saloon::fake([]);

    expect(callField(editLesson(), $method, ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused']);

    Saloon::assertNothingSent();
})->with(['finishUpload', 'resumeUpload', 'cancelUpload', 'findUnfinishedUpload'])->with([
    'an ID that is not sealed' => ['u-1'],
    'nothing' => [null],
    'a list' => [['u-1']],
    'other sealed content' => [fn () => encrypt('u-1')],
]);

it('refuses the reference of another person', function (string $method) {
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201)]);
    signIn();
    $reference = startedUpload();

    signIn();

    expect(callField(editLesson(), $method, ['reference' => $reference]))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    Saloon::assertSentCount(1);
})->with(['finishUpload', 'resumeUpload', 'cancelUpload', 'findUnfinishedUpload']);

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

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toBe(['ok' => true, 'videoId' => 'vid-1']);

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

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toBe(['ok' => true, 'videoId' => 'vid-1']);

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

it('refuses a file that Lakeview cannot take, before it calls Lakeview', function (string $name, int $size, string $message) {
    signIn();
    Saloon::fake([]);

    expect(callField(editLesson(), 'startUpload', ['name' => $name, 'size' => $size]))
        ->toBe(['ok' => false, 'reason' => 'not_accepted', 'message' => $message]);

    Saloon::assertNothingSent();
})->with([
    'a document' => ['notes.pdf', 8, "Lakeview doesn't accept this file type. Use MP4, MOV, MKV, WebM or TS."],
    'no file ending' => ['lesson', 8, "Lakeview doesn't accept this file type. Use MP4, MOV, MKV, WebM or TS."],
    'an empty file' => ['lesson.mp4', 0, 'This file is empty.'],
]);

it('tells the editor why Lakeview refuses a file', function (MockResponse $answer, string $message) {
    signIn();
    Saloon::fake([CreateSessionRequest::class => $answer]);

    expect(callField(editLesson(), 'startUpload', ['name' => 'lesson.mp4', 'size' => 8]))
        ->toBe(['ok' => false, 'reason' => 'not_accepted', 'message' => $message]);
})->with([
    'too large' => [
        fn () => Lakeview::error(422, 'validation_failed', 'File exceeds your plan limit of 500 MB.'),
        'File exceeds your plan limit of 500 MB.',
    ],
    'no storage left' => [
        fn () => Lakeview::error(402, 'storage_quota_exceeded', 'Storage quota exceeded.'),
        'Your Lakeview plan has no room for this video.',
    ],
    'no processing left' => [
        fn () => Lakeview::error(402, 'allowance_exceeded', 'Allowance exceeded.'),
        'Your Lakeview plan has no room for this video.',
    ],
]);

it('gives new addresses for the parts that storage does not have', function () {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 3, status: 201),
        ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 3, stored: [1, 3]),
    ]);

    expect(callField(editLesson(), 'resumeUpload', ['reference' => startedUpload()]))
        ->toBe(['ok' => true, 'partSize' => 4, 'parts' => [['number' => 2, 'url' => 'https://storage.example.test/2']]]);
});

it('gives no parts to send when Lakeview has the whole file', function (string $status) {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::error(409, 'conflict'),
        GetSessionRequest::class => Lakeview::session(['status' => $status, 'video_id' => 'vid-1']),
    ]);

    expect(callField(editLesson(), 'resumeUpload', ['reference' => startedUpload()]))->toBe(['ok' => true, 'partSize' => 4, 'parts' => []]);
})->with(['completed', 'finalizing']);

it('tells the browser that an upload ended', function (array $answers) {
    signIn();
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201), ...$answers]);

    expect(callField(editLesson(), 'resumeUpload', ['reference' => startedUpload()]))->toMatchArray(['ok' => false, 'reason' => 'ended']);
})->with([
    'too old' => [[ResumeSessionRequest::class => Lakeview::error(404, 'resource_not_found')]],
    'cancelled' => [[
        ResumeSessionRequest::class => Lakeview::error(409, 'conflict'),
        GetSessionRequest::class => Lakeview::session(['status' => 'cancelled']),
    ]],
]);

it('names the file of an Unfinished Upload to the person who started it', function (MockResponse $answer) {
    signIn();
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201), GetSessionRequest::class => $answer]);
    $file = ['name' => 'lesson.mp4', 'size' => 8, 'lastChanged' => 1_700_000_000_000];
    $reference = callField(editLesson(), 'startUpload', $file)['reference'];

    expect(callField(editLesson(), 'findUnfinishedUpload', ['reference' => $reference]))->toBe(['ok' => true, 'file' => $file]);
})->with([
    'parts are missing' => [Lakeview::session(['status' => 'uploading'])],
    'Lakeview made the Video, but the answer was lost' => [Lakeview::session(['status' => 'completed', 'video_id' => 'vid-1'])],
    'Lakeview does not answer' => [Lakeview::error(503, 'service_unavailable')],
]);

it('says that an Unfinished Upload is too old before I look for the file', function (MockResponse $answer) {
    signIn();
    Saloon::fake([CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201), GetSessionRequest::class => $answer]);
    $reference = startedUpload();

    expect(callField(editLesson(), 'findUnfinishedUpload', ['reference' => $reference]))->toBe(['ok' => false, 'reason' => 'ended']);
})->with([
    'gone' => [Lakeview::error(404, 'resource_not_found')],
    'failed' => [Lakeview::session(['status' => 'failed'])],
    'cancelled' => [Lakeview::session(['status' => 'cancelled'])],
]);

it('cancels the Upload Session', function (MockResponse $answer) {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        CancelRequest::class => $answer,
    ]);

    expect(callField(editLesson(), 'cancelUpload', ['reference' => startedUpload()]))->toBe(['ok' => true]);

    Saloon::assertSent(CancelRequest::class);
})->with([
    'it is open' => [fn () => Lakeview::session(['status' => 'cancelled'])],
    'it is gone' => [fn () => Lakeview::error(404, 'resource_not_found')],
    'it is over' => [fn () => Lakeview::error(409, 'conflict')],
]);

it('tells the developer, and not the editor, that storage refuses the site', function () {
    signIn();
    $cause = 'Storage does not allow uploads from http://localhost. Ask Lakeview to add this address to the CORS rules of its storage.';
    Exceptions::fake();
    $page = editLesson();

    config(['app.debug' => false]);
    expect(callField($page, 'explainRefusedSite'))->toBe(['ok' => false, 'reason' => 'unavailable', 'message' => "Video uploads aren't available right now."]);
    config(['app.debug' => true]);
    expect(callField($page, 'explainRefusedSite'))->toMatchArray(['cause' => $cause]);

    Exceptions::assertReported(fn (UploadProblem $problem) => $problem->getMessage() === $cause);
});

it('does not save while an upload runs', function () {
    signIn();
    $lesson = Lesson::factory()->create(['title' => 'Old title']);
    Saloon::fake([]);

    $page = editLesson($lesson)
        ->fillForm(['title' => 'New title'])
        ->set('data.video_id_is_uploading', true)
        ->call('save')
        ->assertHasFormErrors(['video_id' => 'The video is still uploading. Save again when the whole file is sent.']);
    expect($lesson->refresh()->title)->toBe('Old title');

    $page->set('data.video_id_is_uploading', false)->call('save')->assertHasNoFormErrors();
    expect($lesson->refresh()->title)->toBe('New title');
});

it('does not save while an upload runs in an item of a Repeater', function () {
    signIn();
    $lesson = Lesson::factory()->create(['clips' => [['video_id' => 'vid-1'], ['video_id' => null]]]);
    Saloon::fake([]);
    $page = editLesson($lesson);
    $second = array_keys($page->get('data.clips'))[1];

    $page->set("data.clips.{$second}.video_id_is_uploading", true)->call('save')->assertHasFormErrors(["clips.{$second}.video_id"]);
    $page->set("data.clips.{$second}.video_id_is_uploading", false)->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh()->clips)->toEqual([['title' => null, 'video_id' => 'vid-1'], ['title' => null, 'video_id' => null]]);
});
