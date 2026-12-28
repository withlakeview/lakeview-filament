<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Lakeview\Filament\Library\UploadProblem;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Lesson;

it('shows the progress and locks Save until the file is sent', function () {
    signIn();
    // Storage holds four of the five parts, so the upload waits at 80%.
    $this->standIn(['parts' => array_fill_keys([1, 2, 3, 4], ['delay' => 1000])]);
    $page = openLesson($lesson = Lesson::factory()->create());

    dropFile($page, 'lesson.mp4', 20);

    $page->assertSee('lesson.mp4')
        ->assertSee('Uploading, 80% of 20 B')
        ->assertSee('Uploading video...')
        ->assertDontSee('Save changes')
        ->assertSee(PREPARING)
        ->press('Save changes')
        ->assertSee('Saved');
    expect($lesson->refresh()->video_id)->toBe($this->standIn->videoIds()[0]);
});

it('uploads the file that I choose with the Upload button', function () {
    signIn();
    $page = openLesson(Lesson::factory()->create())->assertSee('No video yet');
    // Stands in for the file window of the browser.
    $page->script(<<<'JS'
        document.getElementById('form.video_id').addEventListener('click', (event) => {
            event.preventDefault()
            const files = new DataTransfer()
            files.items.add(new File(['aaaaaaaaaa'], 'lesson.mp4'))
            event.target.files = files.files
            event.target.dispatchEvent(new Event('change', { bubbles: true }))
        })
    JS);

    $page->press('Upload')->assertSee(PREPARING);

    expect($this->standIn->videoIds())->toHaveCount(1);
});

it('does not create a lesson while its video is uploading', function () {
    signIn();
    $this->standIn(['parts' => [1 => ['delay' => 3000]]]);
    $page = visit('/admin/lessons/create')->assertPresent('[id="form.video_id"]');
    $page->fill('[id="form.title"]', 'Tying a knot');
    dropFile($page, 'lesson.mp4', 4);

    // Filament does not lock this button.
    $page->assertSee('Uploading, ')->press('Create & create another')
        ->assertSee('The video is still uploading. Save again when the whole file is sent.');

    expect(Lesson::count())->toBe(0);
});

it('starts the next lesson with an empty row after an upload that stopped', function () {
    signIn();
    $this->standIn(['parts' => [1 => ['status' => 403, 'times' => 2]]]);
    $page = visit('/admin/lessons/create')->assertPresent('[id="form.video_id"]');
    $page->fill('[id="form.title"]', 'First');
    dropFile($page, 'first.mp4', 4);
    $page->assertSee(NOT_FINISHED)->press('Create & create another')
        ->assertSee('No video yet')->assertDontSee(NOT_FINISHED)->assertDontSee('Try again');

    $page->fill('[id="form.title"]', 'Second');
    dropFile($page, 'second.mp4', 4);
    $page->assertSee(PREPARING)->press('Create & create another')->assertSee('No video yet')->assertDontSee(PREPARING);

    expect(Lesson::pluck('video_id', 'title')->all())->toBe(['First' => null, 'Second' => $this->standIn->videoIds()[0]]);
});

it('cancels the upload, also in Lakeview', function () {
    signIn();
    $this->standIn(['parts' => [2 => ['delay' => 5000]]]);
    $page = openLesson($lesson = Lesson::factory()->create());
    dropFile($page, 'lesson.mp4', 10);

    $page->assertSee('Uploading, ')->press('Cancel')->assertSee('No video yet')
        ->press('Save changes')->assertSee('Saved');

    expect($this->standIn->calls())->toContain('POST /uploads/:id/cancel')->not->toContain('POST /uploads/:id/finalize')
        ->and($lesson->refresh()->video_id)->toBeNull();
});

it('cancels an upload whose start is not answered yet', function () {
    signIn();
    $page = openLesson(Lesson::factory()->create());
    $page->script(<<<'JS'
        (() => {
            const send = window.fetch
            window.fetch = async (url, options) => {
                const response = await send(url, options)
                if (String(options?.body).includes('startUpload')) await new Promise((resolve) => setTimeout(resolve, 3000))
                return response
            }
        })()
    JS);
    dropFile($page, 'lesson.mp4', 10);

    $page->assertSee('Uploading, 0%')->press('Cancel')->assertSee('No video yet');

    $page->wait(3);
    expect($this->standIn->calls())->toBe(['POST /uploads', 'POST /uploads/:id/cancel'])
        ->and($this->standIn->parts())->toBe([]);
});

it('opens Save again when an item of a Repeater is removed during its upload', function () {
    signIn();
    $this->standIn(['parts' => [1 => ['delay' => 5000]]]);
    $page = openLesson($lesson = Lesson::factory()->create(['clips' => [['video_id' => null], ['video_id' => null]]]));
    $clip = $page->script("document.querySelector('[id^=\"form.clips.\"][id$=\".video_id\"]').id");
    dropFile($page, 'lesson.mp4', 4, $clip);
    $page->assertSee('Uploading, ')->assertSee('Uploading video...');

    $page->script('document.querySelector(\'.fi-fo-repeater-item [wire\\\\:click*="delete"]\').click()');
    $page->assertDontSee('Uploading, ')->press('Save changes')->assertSee('Saved');

    expect(array_column($lesson->refresh()->clips, 'video_id'))->toBe([null]);
});

it('keeps the Attached Video when the upload of another one is cancelled', function () {
    signIn();
    $this->standIn(['parts' => [2 => ['delay' => 5000]], 'videos' => READY]);
    $page = openLesson($lesson = Lesson::factory()->create(['video_id' => 'vid-1']));
    $page->assertSee('play');
    dropFile($page, 'lesson.mp4', 10);

    $page->assertSee('Uploading, ')->press('Cancel')->assertSee('play')
        ->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBe('vid-1');
});

it('sends a part again by itself', function (array $rule) {
    signIn();
    $this->standIn(['parts' => [2 => [...$rule, 'times' => 2]]]);
    $page = openLesson(Lesson::factory()->create());
    shortenWaits($page);

    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee(PREPARING);

    expect(timesSent($this->standIn))->toBe([1, 3, 1])
        ->and($this->standIn->videoIds())->toHaveCount(1);
})->with([
    'the connection drops' => [['drop' => true]],
    'storage is not available' => [['status' => 503]],
]);

it('gets new addresses once when storage refuses the old ones', function () {
    signIn();
    $this->standIn(['refusesFirstAddresses' => true]);
    $page = openLesson(Lesson::factory()->create());

    dropFile($page, 'lesson.mp4', 40);
    $page->assertSee(PREPARING);

    $calls = array_count_values($this->standIn->calls());
    expect($calls['POST /uploads'])->toBe(1)
        // One for the new addresses, and one that the server makes before finalize.
        ->and($calls['POST /uploads/:id/resume'])->toBe(2)
        ->and($this->standIn->videoIds())->toHaveCount(1);
});

it('keeps the parts that were sent when I try again', function (array $rule) {
    signIn();
    $this->standIn(['parts' => [2 => $rule]]);
    $page = openLesson($lesson = Lesson::factory()->create());
    shortenWaits($page);
    dropFile($page, 'lesson.mp4', 10);

    // The upload stopped, so the other changes can be saved.
    $page->assertSee(NOT_FINISHED)->assertSee('lesson.mp4')->press('Save changes')->assertSee('Saved');
    expect($this->standIn->videoIds())->toBe([]);

    $page->press('Try again')->assertSee(PREPARING);

    expect(timesSent($this->standIn))->toBe([1, $rule['times'] + 1, 1])
        ->and(array_count_values($this->standIn->calls())['POST /uploads'])->toBe(1);
})->with([
    'the connection drops' => [['drop' => true, 'times' => 5]],
    'storage refuses each address' => [['status' => 403, 'times' => 2]],
]);

it('tells the editor that uploads are not available, and the developer why, when storage refuses the site', function () {
    signIn();
    Exceptions::fake();
    $this->standIn(['allowsSites' => false]);
    $page = openLesson($lesson = Lesson::factory()->create());
    shortenWaits($page);
    $origin = $page->script('location.origin');

    dropFile($page, 'lesson.mp4', 10);

    $page->assertSee(UNAVAILABLE)->press('Save changes')->assertSee('Saved');
    Exceptions::assertReported(fn (UploadProblem $problem) => str_contains($problem->getMessage(), "Storage does not allow uploads from {$origin}."));
    Exceptions::assertReportedCount(1);
    expect($this->standIn->parts())->toBe([]);
});

it('refuses a file before it sends a part', function (array $settings, string $name, string $message) {
    signIn();
    $this->standIn($settings);
    $page = openLesson(Lesson::factory()->create());

    dropFile($page, $name, 10);

    $page->assertSee($message)->assertSee('Choose another file.')->assertDontSee('Try again');
    expect($this->standIn->parts())->toBe([]);
})->with([
    'the type' => [[], 'notes.pdf', "Lakeview doesn't accept this file type. Use MP4, MOV, MKV, WebM or TS."],
    'the size' => [
        ['refusesUploads' => ['status' => 422, 'code' => 'validation_failed', 'detail' => 'File exceeds your plan limit of 500 MB.']],
        'lesson.mp4',
        'File exceeds your plan limit of 500 MB.',
    ],
    'the plan has no room' => [
        ['refusesUploads' => ['status' => 402, 'code' => 'storage_quota_exceeded']],
        'lesson.mp4',
        'Your Lakeview plan has no room for this video.',
    ],
]);

it('takes another file after a refused one', function () {
    signIn();
    $page = openLesson(Lesson::factory()->create());

    dropFile($page, 'notes.pdf', 10);
    $page->assertSee('Choose another file.');
    dropFile($page, 'lesson.mp4', 10);

    $page->assertSee(PREPARING);
});

/** The height of the row in pixels. */
function rowHeight(AwaitableWebpage $page): float
{
    return (float) $page->script("document.getElementById('form.video_id').closest('.lakeview-video').querySelector('.lakeview-video-row').getBoundingClientRect().height");
}

it('keeps its height in each state', function (int $width) {
    signIn();
    $heights = [];

    $this->standIn(['videos' => [
        ...READY,
        'vid-2' => [['status' => 'rejected']],
        'vid-3' => [['status' => 'archived']],
        'vid-4' => [['status' => 'processing', 'title' => str_repeat('a very long title ', 14)]],
    ]]);
    foreach (['vid-1' => 'play', 'vid-2' => 'over a limit', 'vid-3' => 'archived', 'vid-4' => PREPARING, 'vid-5' => 'no longer'] as $id => $text) {
        $page = openLesson(Lesson::factory()->create(['video_id' => $id]))->resize($width, 800)->assertSee($text);
        $heights[$id] = rowHeight($page);
    }

    $lesson = Lesson::factory()->create();
    $page = openLesson($lesson)->resize($width, 800)->assertSee('No video yet');
    $heights['empty'] = rowHeight($page);
    dropFile($page, 'notes.pdf', 10);
    $page->assertSee('Choose another file.');
    $heights['refused'] = rowHeight($page);

    $this->standIn(['parts' => [1 => ['delay' => 500, 'status' => 403, 'times' => 2]]]);
    dropFile($page, str_repeat('a very long file name ', 10).'.mp4', 10);
    $page->assertSee('Uploading, ');
    $heights['uploading'] = rowHeight($page);
    $page->assertSee(NOT_FINISHED);
    $heights['stopped'] = rowHeight($page);
    $page->navigate("/admin/lessons/{$lesson->getKey()}/edit")->assertSee('Unfinished upload');
    $heights['unfinished'] = rowHeight($page);
    dropFile($page, 'another.mp4', 10);
    $page->assertSee("This isn't the file");
    $heights['mismatched'] = rowHeight($page);
    dropFile($page, str_repeat('a very long file name ', 10).'.mp4', 10);
    $page->assertSee(PREPARING);
    $heights['preparing'] = rowHeight($page);

    $this->standIn(['refusesUploads' => ['status' => 401, 'code' => 'unauthenticated']]);
    $page = openLesson(Lesson::factory()->create())->resize($width, 800);
    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee(UNAVAILABLE);
    $heights['unavailable'] = rowHeight($page);

    expect(array_unique($heights))->toHaveCount(1, json_encode($heights))
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
})->with(['a wide window' => 1280, 'a phone' => 375, 'a small phone' => 320]);
