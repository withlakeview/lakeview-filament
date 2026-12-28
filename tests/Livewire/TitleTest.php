<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Sdk\LakeviewException;
use Lakeview\Sdk\Requests\Uploads\CreateSessionRequest;
use Lakeview\Sdk\Requests\Uploads\FinalizeRequest;
use Lakeview\Sdk\Requests\Uploads\ResumeSessionRequest;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Lakeview\Sdk\Requests\Videos\UpdateRequest;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Filament\Resources\Lessons\Pages\CreateLesson;
use Workbench\App\Models\Lesson;

const PRESENT = ['title' => 'IMG_0042', 'tags' => ['knots', 'beginners'], 'description' => 'Filmed in May.', 'orientation' => 'portrait', 'status' => 'ready'];

/** Lakeview gives each upload the next of these IDs. */
function fakeLakeview(string ...$videoIds): void
{
    Saloon::fake([
        CreateSessionRequest::class => Lakeview::sessionWithParts(total: 1, status: 201),
        ResumeSessionRequest::class => Lakeview::sessionWithParts(total: 1, stored: [1]),
        FinalizeRequest::class => function () use (&$videoIds): MockResponse {
            return Lakeview::video(array_shift($videoIds), PRESENT, 201);
        },
        GetRequest::class => fn (PendingRequest $request): MockResponse => Lakeview::video(basename($request->getUrl()), PRESENT),
        UpdateRequest::class => fn (PendingRequest $request): MockResponse => Lakeview::video(basename($request->getUrl()), $request->body()->all()),
    ]);
}

function upload(Testable $page, string $field = 'form.video_id'): string
{
    $started = callField($page, 'startUpload', ['name' => 'IMG_0042.mp4', 'size' => 4], $field);

    return callField($page, 'finishUpload', ['reference' => $started['reference']], $field)['videoId'];
}

/** @return list<array{string, string}> The ID and the new title of each change, in their order. */
function renames(): array
{
    return collect(Saloon::mockClient()->getRecordedResponses())
        ->map->getPendingRequest()
        ->filter(fn (PendingRequest $request): bool => $request->getRequest() instanceof UpdateRequest)
        ->map(fn (PendingRequest $request): array => [basename($request->getUrl()), $request->body()->all()['title']])
        ->values()->all();
}

it('gives an uploaded Video the title of the lesson at the first save, and keeps the rest of its details', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson($lesson = Lesson::factory()->create());
    upload($page);

    $page->fillForm(['title' => 'Tying a knot'])->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([['vid-1', 'Tying a knot']])
        ->and($lesson->refresh()->video_id)->toBe('vid-1')
        ->and(StatusCopy::sole()->title)->toBe('Tying a knot');
    Saloon::assertSent(fn (UpdateRequest $request): bool => $request->body()->all() === [
        'title' => 'Tying a knot', 'tags' => ['knots', 'beginners'], 'description' => 'Filmed in May.', 'orientation' => 'portrait',
    ]);
    $page->assertDispatched('lakeview-video-renamed', id: 'vid-1', title: 'Tying a knot');

    $page->fillForm(['title' => 'Another title'])->call('save')->assertHasNoFormErrors();
    expect(renames())->toHaveCount(1);
});

it('gives the title when the lesson is created', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = Livewire::test(CreateLesson::class);
    upload($page);

    $page->fillForm(['title' => 'Tying a knot'])->call('create')->assertHasNoFormErrors();

    expect(renames())->toBe([['vid-1', 'Tying a knot']])->and(Lesson::sole()->video_id)->toBe('vid-1');
});

it('changes no title when a save is refused, and then the first good save counts', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson();
    upload($page);

    $page->fillForm(['title' => ''])->call('save')->assertHasFormErrors(['title']);
    expect(renames())->toBe([]);

    $page->fillForm(['title' => 'Tying a knot'])->call('save')->assertHasNoFormErrors();
    expect(renames())->toBe([['vid-1', 'Tying a knot']]);
});

it('changes nothing for an empty value, also at a later save', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson(Lesson::factory()->create());
    upload($page, 'form.trailer_id');

    $page->fillForm(['trailer_title' => ' '])->call('save')->assertHasNoFormErrors();
    $page->fillForm(['trailer_title' => 'A trailer'])->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([]);
});

it('cuts a title that is too long for Lakeview', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson();
    upload($page, 'form.trailer_id');

    $page->fillForm(['trailer_title' => str_repeat('é', 300)])->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([['vid-1', str_repeat('é', 255)]]);
});

it('never renames a chosen Video, also after an upload in the same form', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson($lesson = Lesson::factory()->create());

    upload($page);
    callField($page, 'chooseVideo', ['videoId' => 'vid-2']);
    $page->call('save')->assertHasNoFormErrors();
    callField($page, 'chooseVideo', ['videoId' => 'vid-1']);
    $page->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([])->and($lesson->refresh()->video_id)->toBe('vid-1');
});

it('does not believe a mark that the browser changed', function (string $mark) {
    signIn();
    fakeLakeview();

    editLesson()->set('data.video_id', 'vid-2')->set('data.video_id_new_upload', $mark)->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([]);
})->with(['vid-2', fn (): string => encrypt('vid-2')]);

it('saves the lesson and writes to the log when the title cannot change', function () {
    Exceptions::fake();
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson($lesson = Lesson::factory()->create());
    upload($page);
    Saloon::fake([
        GetRequest::class => Lakeview::video('vid-1', PRESENT),
        UpdateRequest::class => Lakeview::error(503, 'service_unavailable'),
    ]);

    $page->fillForm(['title' => 'Tying a knot'])->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh())->video_id->toBe('vid-1')->title->toBe('Tying a knot');
    Exceptions::assertReported(LakeviewException::class);
});

it('gives each Video of a form its own title', function () {
    signIn();
    fakeLakeview('vid-lesson', 'vid-trailer', 'vid-first', 'vid-second');
    $page = editLesson($lesson = Lesson::factory()->create());
    $page->set('data.chapters', ['a' => ['title' => 'First'], 'b' => ['title' => 'Second']]);
    upload($page);
    upload($page, 'form.trailer_id');
    upload($page, 'form.chapters.a.video_id');
    upload($page, 'form.chapters.b.video_id');
    // Moves the second chapter to the top.
    $page->set('data.chapters', array_reverse($page->get('data.chapters'), true));

    $page->fillForm(['title' => 'A lesson', 'trailer_title' => 'A trailer'])->call('save')->assertHasNoFormErrors();
    $page->call('save')->assertHasNoFormErrors();

    expect(renames())->toEqualCanonicalizing([['vid-lesson', 'A lesson'], ['vid-trailer', 'A trailer'], ['vid-first', 'First'], ['vid-second', 'Second']])
        ->and($lesson->refresh())->video_id->toBe('vid-lesson')->trailer_id->toBe('vid-trailer')
        ->and($lesson->chapters()->pluck('video_id', 'title')->all())->toEqual(['First' => 'vid-first', 'Second' => 'vid-second']);
});

it('does not rename the Video of a cloned item, and saves no mark in the JSON of a Repeater', function () {
    signIn();
    fakeLakeview('vid-1');
    $page = editLesson($lesson = Lesson::factory()->create());
    $page->set('data.clips', ['a' => ['title' => 'Original', 'video_id' => null]]);
    upload($page, 'form.clips.a.video_id');
    $page->set('data.clips.b', ['title' => 'Copy', ...array_diff_key($page->get('data.clips.a'), ['title' => true])]);

    $page->call('save')->assertHasNoFormErrors();

    expect(renames())->toBe([['vid-1', 'Original']])
        ->and($lesson->refresh()->clips)->toBe([['title' => 'Original', 'video_id' => 'vid-1'], ['title' => 'Copy', 'video_id' => 'vid-1']]);
});
