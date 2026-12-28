<?php

declare(strict_types=1);

use Lakeview\Filament\Forms\LakeviewVideo;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Lakeview\Sdk\Requests\Videos\ListRequest;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Filament\Resources\Lessons\Pages\ViewLesson;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

it('lists one page of the Videos that are ready', function () {
    signIn();
    Saloon::fake([ListRequest::class => Lakeview::videos([
        'vid-2' => ['title' => 'Night sailing', 'duration' => 665, 'thumbnail_url' => 'https://signed.example.test/poster'],
        'vid-1' => ['title' => 'Tying a bowline', 'duration' => null],
    ], lastPage: 3)]);

    $answer = callField(editLesson(), 'listVideos', ['search' => ' sail ', 'page' => 2]);

    expect($answer)->toMatchArray(['ok' => true, 'hasMore' => true])
        ->and($answer['videos'][0])->toMatchArray([
            'id' => 'vid-2',
            'title' => 'Night sailing',
            'length' => '11:05',
            'posterUrl' => 'https://player.invalid/embed/vid-2/poster',
        ])
        ->and($answer['videos'][1])->toMatchArray(['id' => 'vid-1', 'title' => 'Tying a bowline', 'length' => null, 'posterUrl' => null]);
    Saloon::assertSentCount(1);
    Saloon::assertSent(fn (Request $request): bool => $request->query()->all() === ['filter[search]' => 'sail', 'filter[status]' => 'ready', 'page' => 2]);
});

it('has no more Videos after the last page, and searches nothing for an empty text', function () {
    signIn();
    Saloon::fake([ListRequest::class => Lakeview::videos([], lastPage: 1)]);

    expect(callField(editLesson(), 'listVideos', ['search' => '  ', 'page' => -4]))->toBe(['ok' => true, 'videos' => [], 'hasMore' => false]);

    Saloon::assertSent(fn (Request $request): bool => $request->query()->all() === ['filter[status]' => 'ready', 'page' => 1]);
});

it('tells the window why there is no list', function (MockResponse $answer, array $expected) {
    signIn();
    Saloon::fake([ListRequest::class => $answer]);

    expect(callField(editLesson(), 'listVideos'))->toMatchArray(['ok' => false, ...$expected]);
})->with([
    'an error in Lakeview' => [Lakeview::error(503, 'service_unavailable'), ['reason' => 'not_yet']],
    'a refused token' => [Lakeview::error(401, 'unauthenticated'), ['reason' => 'unavailable', 'message' => UNAVAILABLE]],
]);

it('attaches a chosen Video, and the saved lesson has it', function () {
    signIn();
    $lesson = Lesson::factory()->create(['video_id' => 'vid-old']);
    Saloon::fake([GetRequest::class => Lakeview::video('vid-1', ['status' => 'ready', 'title' => 'Night sailing'])]);
    $page = editLesson($lesson);

    $answer = callField($page, 'chooseVideo', ['videoId' => 'vid-1']);
    $page->call('save')->assertHasNoFormErrors();

    expect($answer['ok'])->toBeTrue()
        ->and($answer['video'])->toMatchArray(['id' => 'vid-1', 'status' => 'ready', 'title' => 'Night sailing'])
        ->and($lesson->refresh()->video_id)->toBe('vid-1');
});

it('does not attach a Video that is not ready any more', function (mixed $videoId, MockResponse $answer) {
    signIn();
    Saloon::fake([GetRequest::class => $answer]);
    $page = editLesson(Lesson::factory()->create(['video_id' => 'vid-old']));

    expect(callField($page, 'chooseVideo', ['videoId' => $videoId]))
        ->toBe(['ok' => false, 'reason' => 'not_accepted', 'message' => "This video isn't ready any more. Choose another one."]);
    $page->assertFormSet(['video_id' => 'vid-old']);
})->with([
    'processing again' => ['vid-1', Lakeview::video('vid-1', ['status' => 'processing'])],
    'archived' => ['vid-1', Lakeview::video('vid-1', ['status' => 'archived'])],
    'deleted' => ['vid-1', Lakeview::error(404, 'resource_not_found')],
    'not an ID' => [['vid-1'], Lakeview::error(404, 'resource_not_found')],
]);

it('refuses the calls of the chooser when the developer hides it', function () {
    signIn();
    Saloon::fake([]);

    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->chooser(false), during: function () {
        $page = editLesson()->assertDontSee('Choose from Lakeview');

        expect(callField($page, 'listVideos'))->toBe(['ok' => false, 'reason' => 'refused'])
            ->and(callField($page, 'chooseVideo', ['videoId' => 'vid-1']))->toBe(['ok' => false, 'reason' => 'refused']);
        $page->assertFormSet(['video_id' => null]);
    });

    Saloon::assertNothingSent();
});

it('refuses the calls of the chooser for a person who can only view, and for a hidden field', function () {
    $lesson = Lesson::factory()->create();
    Saloon::fake([]);

    signIn();
    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->hidden(), during: function () {
        expect(callField(editLesson(), 'listVideos'))->toBeNull()
            ->and(callField(editLesson(), 'chooseVideo', ['videoId' => 'vid-1']))->toBeNull();
    });

    signIn(User::factory()->viewer()->create());
    $page = Livewire::test(ViewLesson::class, ['record' => $lesson->getKey()])->assertDontSee('Choose from Lakeview');
    expect(callField($page, 'listVideos'))->toBe(['ok' => false, 'reason' => 'refused'])
        ->and(callField($page, 'chooseVideo', ['videoId' => 'vid-1']))->toBe(['ok' => false, 'reason' => 'refused']);

    Saloon::assertNothingSent();
});
