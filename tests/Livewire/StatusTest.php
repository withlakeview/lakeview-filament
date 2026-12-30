<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lakeview\Filament\Forms\LakeviewVideo;
use Lakeview\Filament\LakeviewFilamentServiceProvider;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Filament\Tests\Support\SettingsPage;
use Lakeview\Sdk\Lakeview as Sdk;
use Lakeview\Sdk\Requests\Uploads\CreateSessionRequest;
use Lakeview\Sdk\Requests\Uploads\FinalizeRequest;
use Lakeview\Sdk\Requests\Uploads\ResumeSessionRequest;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Lakeview\Sdk\Requests\Videos\ListRequest;
use Livewire\Livewire;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Filament\Resources\Lessons\Pages\ViewLesson;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

function lessonWith(?string $videoId): Lesson
{
    return Lesson::factory()->create(['video_id' => $videoId]);
}

/** @param  array<string, mixed>  $attributes */
function statusCopy(array $attributes = []): StatusCopy
{
    return StatusCopy::create([
        'video_id' => 'vid-1',
        'status' => 'ready',
        'title' => 'Tying a bowline',
        'duration' => 238,
        'poster_url' => 'https://player.invalid/embed/vid-1/poster',
        'checked_at' => now()->subDay(),
        ...$attributes,
    ]);
}

it('asks Lakeview for the Attached Video and keeps the answer as the Status Copy', function () {
    signIn();
    $this->freezeSecond();
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', [
        'status' => 'ready',
        'title' => 'Tying a bowline',
        'duration' => 238,
        'thumbnail_url' => 'https://storage.example.test/signed?g=2',
    ])]);

    expect(callField(editLesson(lessonWith('vid-1')), 'checkVideo'))->toBe(['ok' => true, 'video' => [
        'id' => 'vid-1',
        'group' => 'ready',
        'title' => 'Tying a bowline',
        'length' => '3:58',
        'posterUrl' => 'https://player.invalid/embed/vid-1/poster',
        'isFinal' => true,
    ]]);

    $copy = StatusCopy::sole();
    expect($copy->only(['video_id', 'status', 'title', 'duration', 'poster_url']))->toBe([
        'video_id' => 'vid-1',
        'status' => 'ready',
        'title' => 'Tying a bowline',
        'duration' => 238,
        'poster_url' => 'https://player.invalid/embed/vid-1/poster',
    ])->and($copy->checked_at->equalTo(now()))->toBeTrue();
});

it('writes the length as a person reads it', function (?int $seconds, ?string $length) {
    signIn();
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'ready', 'duration' => $seconds])]);

    expect(callField(editLesson(lessonWith('vid-1')), 'checkVideo')['video']['length'])->toBe($length);
})->with([[null, null], [7, '0:07'], [3723, '1:02:03']]);

it('knows when a status is final', function (string $status, string $group, bool $isFinal) {
    signIn();
    statusCopy(['status' => 'processing']);
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => $status])]);

    expect(callField(editLesson(lessonWith('vid-1')), 'checkVideo')['video'])->toMatchArray(['group' => $group, 'isFinal' => $isFinal, 'posterUrl' => null])
        ->and(StatusCopy::sole()->status)->toBe($status);
})->with([
    ['pending', 'preparing', false],
    ['uploading', 'preparing', false],
    ['processing', 'preparing', false],
    ['ready', 'ready', true],
    ['failed', 'failed', true],
    ['cancelled', 'failed', true],
    ['rejected', 'rejected', true],
    ['archived', 'archived', true],
    ['a new status of Lakeview', 'unknown', true],
]);

it('marks a Video that is no longer in Lakeview', function () {
    signIn();
    statusCopy();
    Saloon::fake([GetRequest::class => Lakeview::error(404, 'resource_not_found')]);

    expect(callField(editLesson(lessonWith('vid-1')), 'checkVideo')['video'])->toMatchArray(['group' => 'missing', 'isFinal' => true]);
    expect(StatusCopy::sole())->status->toBe('missing')->poster_url->toBeNull();
});

it('writes the Status Copy after an upload', function () {
    signIn();
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 2, status: 201),
        ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 2, stored: [1, 2]),
        FinalizeRequest::class => Lakeview::video('vid-1', status: 201),
    ]);
    $page = editLesson();
    $reference = callField($page, 'startUpload', ['name' => 'lesson.mp4', 'size' => 8])['reference'];

    expect(callField($page, 'finishUpload', ['reference' => $reference]))->toBe(['ok' => true, 'videoId' => 'vid-1']);

    expect(StatusCopy::sole())->video_id->toBe('vid-1')->status->toBe('processing')->title->toBe('lesson');
});

it('opens the form with the Status Copy, before it asks Lakeview', function () {
    signIn();
    statusCopy(['title' => 'Known title']);
    Saloon::fake([]);

    editLesson(lessonWith('vid-1'))->assertSeeHtml('Known title');

    Saloon::assertNothingSent();
});

it('keeps the Status Copy when Lakeview does not answer', function (MockResponse $answer) {
    signIn();
    Exceptions::fake();
    $copy = statusCopy(['status' => 'processing']);
    Saloon::fake([GetRequest::class => $answer]);

    expect(callField(editLesson(lessonWith('vid-1')), 'checkVideo'))->toBe(['ok' => false, 'reason' => 'not_yet']);

    expect(StatusCopy::sole()->getAttributes())->toBe($copy->fresh()->getAttributes());
    // The page asks again by itself, so one try is enough, and the log would fill.
    expect(count(Saloon::mockClient()->getRecordedResponses()))->toBeLessThan(2);
    Exceptions::assertNothingReported();
})->with([
    'an error in Lakeview' => [fn () => Lakeview::error(500, 'server_error')],
    'too many calls' => [fn () => Lakeview::error(429, 'rate_limited')],
    'no connection' => [fn () => MockResponse::make()->throw(fn (PendingRequest $request) => new FatalRequestException(new Exception('No route to host'), $request))],
]);

it('tells the developer the cause and the fix when the setup is broken', function (?string $token, MockResponse $answer, array $texts) {
    signIn();
    config(['lakeview-sdk.token' => $token]);
    app()->forgetInstance(Sdk::class);
    Exceptions::fake();
    Saloon::fake([GetRequest::class => $answer, CreateSessionRequest::class => $answer]);
    $page = editLesson(lessonWith('vid-1'));

    foreach ([['checkVideo', []], ['startUpload', ['name' => 'lesson.mp4', 'size' => 8]]] as [$method, $arguments]) {
        config(['app.debug' => false]);
        expect(callField($page, $method, $arguments))->toBe(['ok' => false, 'reason' => 'unavailable', 'message' => UNAVAILABLE]);

        config(['app.debug' => true]);
        expect(callField($page, $method, $arguments)['cause'])->toContain(...$texts);
    }

    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), $texts[0]) && str_contains($problem->getMessage(), $texts[1]));
    Exceptions::assertReportedCount(4);
    $page->fillForm(['title' => 'New title'])->call('save')->assertHasNoFormErrors();
})->with([
    'no token' => [null, fn () => Lakeview::error(401, 'unauthenticated'), ['There is no Lakeview token.', 'LAKEVIEW_SDK_TOKEN']],
    'a refused token' => ['lkv_old', fn () => Lakeview::error(401, 'unauthenticated'), ['Lakeview refused the token.', 'LAKEVIEW_SDK_TOKEN']],
    'a token without an ability' => ['lkv_small', fn () => Lakeview::error(403, 'missing_ability', 'This token needs videos:read.'), ['This token needs videos:read.', 'videos:read, videos:write, uploads:read and uploads:write']],
    'another address than the one of the API' => ['lkv_1', fn () => MockResponse::make('<h1>Not found</h1>', 404), ['Lakeview answered 404', 'LAKEVIEW_SDK_BASE_URL']],
]);

it('takes the Video off the record and does not delete it in Lakeview', function () {
    signIn();
    $lesson = lessonWith('vid-1');
    Saloon::fake([]);
    $page = editLesson($lesson);

    expect(callField($page, 'detachVideo'))->toBe(['ok' => true]);
    expect($lesson->refresh()->video_id)->toBe('vid-1');
    $page->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh()->video_id)->toBeNull();
    Saloon::assertNothingSent();
});

it('tells the form of the developer that the Video was removed', function () {
    signIn();
    Saloon::fake([]);

    LakeviewVideo::configureUsing(
        fn (LakeviewVideo $field) => $field->afterStateUpdated(fn (callable $set, ?string $state) => $set('title', $state ?? 'No video')),
        during: fn () => tap(editLesson(lessonWith('vid-1')), fn ($page) => callField($page, 'detachVideo'))->assertSchemaStateSet(['title' => 'No video']),
    );
});

it('lets a person who can only view see the status, and change nothing', function () {
    signIn(User::factory()->viewer()->create());
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'ready'])]);
    $page = Livewire::test(ViewLesson::class, ['record' => ($lesson = lessonWith('vid-1'))->getKey()]);

    expect(callField($page, 'checkVideo')['video'])->toMatchArray(['id' => 'vid-1', 'group' => 'ready'])
        ->and(callField($page, 'detachVideo'))->toMatchArray(['ok' => false, 'reason' => 'refused']);

    $page->assertDontSeeHtml(['Replace', 'Remove', 'type="file"'])->assertSchemaStateSet(['video_id' => 'vid-1']);
    expect($lesson->refresh()->video_id)->toBe('vid-1');
});

it('does not show another Video of the library to a person who can only view', function () {
    signIn(User::factory()->viewer()->create());
    statusCopy(['video_id' => 'vid-secret', 'title' => 'Secret title']);
    Saloon::fake([]);

    $page = Livewire::test(ViewLesson::class, ['record' => lessonWith('vid-1')->getKey()])->set('data.video_id', 'vid-secret');

    expect(callField($page, 'checkVideo'))->toMatchArray(['ok' => false, 'reason' => 'refused']);
    $page->assertDontSeeHtml('Secret title');
    Saloon::assertNothingSent();
});

it('lets a person who can only view see each Video of a form without a record, and no other one', function () {
    signIn(User::factory()->viewer()->create());
    SettingsPage::$saved = ['video_id' => 'vid-1', 'playlist' => ['vid-1']];
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'ready'])]);
    $page = Livewire::test(SettingsPage::class, ['isDisabled' => true]);
    $item = array_key_first($page->get('data.playlist'));

    expect(callField($page, 'checkVideo')['video'])->toMatchArray(['id' => 'vid-1'])
        ->and(callField($page, 'checkVideo', field: "form.playlist.{$item}.video_id")['video'])->toMatchArray(['id' => 'vid-1']);

    $page->set('data.video_id', 'vid-secret')->call('save');
    expect(callField($page, 'checkVideo'))->toMatchArray(['ok' => false, 'reason' => 'refused']);
});

it('refuses to remove the Video of a disabled or a hidden field', function () {
    signIn();
    $lesson = lessonWith('vid-1');
    Saloon::fake([]);

    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->disabled(), during: function () use ($lesson) {
        $page = editLesson($lesson);
        expect(callField($page, 'detachVideo'))->toMatchArray(['ok' => false, 'reason' => 'refused']);
        $page->set('data.video_id', null)->call('save')->assertHasNoFormErrors();
    });
    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->hidden(), during: function () use ($lesson) {
        $page = editLesson($lesson);
        expect(callField($page, 'detachVideo'))->toBeNull()->and(callField($page, 'checkVideo'))->toBeNull();
    });

    expect($lesson->refresh()->video_id)->toBe('vid-1');
    Saloon::assertNothingSent();
});

it('works without the table of the Status Copy, and tells the developer how to add it', function () {
    signIn();
    Schema::drop('lakeview_status_copies');
    Exceptions::fake();
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'ready'])]);
    $page = editLesson($lesson = lessonWith('vid-1'));

    expect(callField($page, 'checkVideo')['video'])->toMatchArray(['group' => 'ready']);
    $page->fillForm(['title' => 'New title'])->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh()->title)->toBe('New title');
    Exceptions::assertReported(fn (BrokenSetup $problem) => str_contains($problem->getMessage(), 'php artisan vendor:publish --tag=lakeview-filament-migrations'));
});

it('publishes the migration of the Status Copy', function () {
    $files = ServiceProvider::pathsToPublish(LakeviewFilamentServiceProvider::class, 'lakeview-filament-migrations');

    expect($files)->toHaveCount(2)
        ->and(array_key_first($files))->toBeFile()
        ->and(array_values($files)[0])->toEndWith('_create_lakeview_status_copies_table.php')
        ->and(array_values($files)[1])->toEndWith('_add_search_markup_to_lakeview_status_copies_table.php');
});

it('says that the setup is broken when the token has a line break, and never shows the token', function () {
    signIn();
    config(['lakeview-sdk.token' => "lkv_secret\nvalue", 'app.debug' => true]);
    app()->forgetInstance(Sdk::class);
    Exceptions::fake();
    Saloon::fake([
        GetRequest::class => Lakeview::video(),
        ListRequest::class => Lakeview::videos([]),
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 1, status: 201),
    ]);
    $page = editLesson(lessonWith('vid-1'));

    foreach ([['checkVideo', []], ['startUpload', ['name' => 'lesson.mp4', 'size' => 8]], ['listVideos', []]] as [$method, $arguments]) {
        $answer = callField($page, $method, $arguments);
        expect($answer)->toMatchArray(['ok' => false, 'reason' => 'unavailable', 'message' => UNAVAILABLE])
            ->and($answer['cause'])->toContain('The Lakeview token has a space or a line break in it.', 'LAKEVIEW_SDK_TOKEN')->not->toContain('lkv_secret');
    }
    $page->fillForm(['video_id' => 'vid-2'])->call('save')->assertHasFormErrors(['video_id' => UNAVAILABLE]);

    Saloon::assertNothingSent();
    Exceptions::assertReportedCount(4);
    Exceptions::assertReported(fn (BrokenSetup $problem) => ! str_contains((string) $problem, 'lkv_secret'));
});
