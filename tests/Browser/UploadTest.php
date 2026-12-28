<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Lakeview\Filament\Tests\TestCase;
use Workbench\App\Models\Lesson;

const PREPARING = 'Lakeview is preparing your video. You can save now.';

it('sends a dropped file to storage, and the saved lesson has its Video ID', function () {
    signIn();
    $lesson = Lesson::factory()->create();
    $answers = '';
    Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$answers) {
        $answers .= $event->response->headers.$event->response->getContent();
    });

    $page = openLesson($lesson);
    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    [$videoId] = $this->standIn->videoIds();
    expect($lesson->refresh()->video_id)->toBe($videoId)
        ->and(array_column($this->standIn->parts(), 'size', 'number'))->toEqual([1 => 4, 2 => 4, 3 => 2])
        ->and(array_filter(array_column($this->standIn->parts(), 'authorization')))->toBe([])
        ->and($answers)->toContain('startUpload')->not->toContain(TestCase::TOKEN);
});

it('keeps each request to the panel small for a file of 5,000 parts', function () {
    signIn();
    $this->standIn(['partSize' => 1]);
    $lesson = Lesson::factory()->create();
    $requests = [];
    Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$requests) {
        $requests[] = $event->request->getContent();
    });

    $page = openLesson($lesson);
    dropFile($page, 'lesson.mp4', 5000);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBe($this->standIn->videoIds()[0])
        ->and($this->standIn->parts())->toHaveCount(5000)
        ->and(implode($requests))->toContain('finishUpload')->not->toContain('etag', 'X-Amz-Signature')
        // Livewire's limit is 1 MB for a request.
        ->and(max(array_map(strlen(...), $requests)))->toBeLessThan(1024 * 1024);
});

it('makes one Video when the answer to finalize is lost', function () {
    signIn();
    $this->standIn(['losesFinalizeAnswer' => true]);
    $lesson = Lesson::factory()->create();

    $page = openLesson($lesson);
    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    expect($this->standIn->videoIds())->toBe([$lesson->refresh()->video_id])
        ->and(array_count_values($this->standIn->calls())['POST /uploads'])->toBe(1);
});

it('makes one Video when the answer of the panel is lost', function () {
    signIn();
    $lesson = Lesson::factory()->create();
    $page = openLesson($lesson);
    $page->script(<<<'JS'
        const send = window.fetch
        let isLost = false
        window.fetch = async (url, options) => {
            const response = await send(url, options)
            if (! isLost && String(options?.body).includes('finishUpload')) {
                isLost = true
                throw new TypeError('Failed to fetch')
            }
            return response
        }
    JS);

    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    expect($this->standIn->videoIds())->toBe([$lesson->refresh()->video_id])
        ->and(array_count_values($this->standIn->calls())['POST /uploads'])->toBe(1);
});

it('makes no Video when storage does not take a part', function (array $settings) {
    signIn();
    $this->standIn($settings);

    $page = openLesson(Lesson::factory()->create());
    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee("The upload didn't finish. Try it again.");

    expect($this->standIn->videoIds())->toBe([])
        ->and($this->standIn->calls())->not->toContain('POST /uploads/:id/finalize');
})->with([
    'the connection drops' => [['parts' => [2 => ['drop' => true]]]],
    'storage refuses, after a delay' => [['parts' => [2 => ['delay' => 200, 'status' => 503]]]],
    'storage refuses the site' => [['allowsSites' => false]],
]);

it('plays the Attached Video', function () {
    signIn();
    $page = openLesson(Lesson::factory()->create(['video_id' => 'vid-1']));

    $page->press('play')->assertAttribute('.fi-main iframe', 'src', $this->standIn->url.'/embed/vid-1')
        ->assertAttribute('.fi-main img', 'src', $this->standIn->url.'/embed/vid-1/poster');
});
