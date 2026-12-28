<?php

declare(strict_types=1);

use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Tests\Support\StandIn;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Lesson;
use Workbench\App\Models\User;

function lessonWithVideo(): Lesson
{
    return Lesson::factory()->create(['video_id' => 'vid-1']);
}

function checks(StandIn $standIn): int
{
    return array_count_values($standIn->calls())['GET /videos/:id'] ?? 0;
}

/** Makes the browser tell the page that its tab is hidden, or visible again. */
function hideTab(AwaitableWebpage $page, bool $isHidden): void
{
    $isHidden = json_encode($isHidden);
    $page->script("(() => {
        Object.defineProperty(document, 'hidden', { value: {$isHidden}, configurable: true })
        document.dispatchEvent(new Event('visibilitychange'))
    })()");
}

it('becomes ready by itself after an upload, and plays under the row', function () {
    signIn();
    $this->standIn(['newVideo' => [['status' => 'processing'], ['status' => 'processing'], ['status' => 'ready', 'duration' => 238]]]);
    $page = openLesson($lesson = Lesson::factory()->create());
    shortenWaits($page);

    dropFile($page, 'lesson.mp4', 10);
    $page->assertSee('3:58, play')->assertSee('lesson')->assertDontSee(PREPARING);
    [$videoId] = $this->standIn->videoIds();
    expect(StatusCopy::sole())->video_id->toBe($videoId)->status->toBe('ready');

    $page->assertPresent('.lakeview-video-poster img')
        ->assertAttribute('.lakeview-video-poster img', 'src', "{$this->standIn->url}/embed/{$videoId}/poster")
        ->press('play')
        ->assertPresent('.fi-main iframe')
        ->assertAttribute('.fi-main iframe', 'src', "{$this->standIn->url}/embed/{$videoId}")
        ->press('close player')
        ->assertMissing('.fi-main iframe')
        ->press('Save changes')->assertSee('Saved');
    expect($lesson->refresh()->video_id)->toBe($videoId);
});

it('shows each status of Lakeview, and I can still save', function (string $status, string $text) {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => $status]]]]);

    $page = openLesson($lesson = lessonWithVideo());

    $page->assertSee($text)->assertSee('Replace')->assertSee('Remove')->assertMissing('.lakeview-video-link:visible')
        ->fill('[id="form.title"]', 'New title')->press('Save changes')->assertSee('Saved');
    expect($lesson->refresh())->title->toBe('New title')->video_id->toBe('vid-1');
})->with([
    ['pending', PREPARING],
    ['uploading', PREPARING],
    ['processing', PREPARING],
    ['failed', "Lakeview couldn't prepare this video."],
    ['cancelled', "Lakeview couldn't prepare this video."],
    ['rejected', 'This video is over a limit of your Lakeview plan or of Lakeview itself.'],
    ['archived', "This video is archived in Lakeview and can't play."],
]);

it('shows that the Video is no longer in Lakeview, and I can still save', function () {
    signIn();
    $page = openLesson($lesson = lessonWithVideo());

    $page->assertSee('This video is no longer in Lakeview.')
        ->fill('[id="form.title"]', 'New title')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh())->title->toBe('New title')->video_id->toBe('vid-1');
});

it('checks every 5 seconds until the status is final', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'processing'], ['status' => 'ready']]]]);

    $page = openLesson(lessonWithVideo())->assertSee(PREPARING);
    $page->wait(4);
    expect(checks($this->standIn))->toBe(1);

    $page->wait(2)->assertSee('play');
    $page->wait(6);
    expect(checks($this->standIn))->toBe(2);
});

it('does not check while the tab is hidden', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'processing'], ['status' => 'ready']]]]);
    $page = openLesson(lessonWithVideo())->assertSee(PREPARING);
    shortenWaits($page);

    hideTab($page, true);
    // The first wait started before the waits became short.
    $page->wait(6);
    expect(checks($this->standIn))->toBe(1);

    hideTab($page, false);
    $page->assertSee('play');
    expect(checks($this->standIn))->toBe(2);
});

it('keeps the old Video until the new one is there', function () {
    signIn();
    $this->standIn(['videos' => READY, 'parts' => [2 => ['delay' => 3000, 'times' => 1]]]);
    $page = openLesson($lesson = lessonWithVideo())->assertSee('3:58, play');
    // Stands in for the file window of the browser.
    $page->script(<<<'JS'
        document.getElementById('form.video_id').addEventListener('click', (event) => {
            event.preventDefault()
            const files = new DataTransfer()
            files.items.add(new File(['aaaaaaaaaa'], 'new.mp4'))
            event.target.files = files.files
            event.target.dispatchEvent(new Event('change', { bubbles: true }))
        })
    JS);

    replaceWith($page, 'Upload a file');
    $page->assertSee('Uploading, ')->press('Cancel')->assertSee('Tying a bowline')->assertSee('3:58, play');
    // The row does not wait for the answer of Lakeview.
    $page->wait(1);
    expect($this->standIn->calls())->toContain('POST /uploads/:id/cancel');

    replaceWith($page, 'Upload a file');
    $page->assertSee(PREPARING)->assertDontSee('Tying a bowline')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBe(array_last($this->standIn->videoIds()))->not->toBe('vid-1');
});

it('removes the Video from the lesson and leaves it in Lakeview', function () {
    signIn();
    $this->standIn(['videos' => READY]);
    $page = openLesson($lesson = lessonWithVideo())->assertSee('play');

    $page->press('Remove')->assertSee('No video yet')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBeNull()
        ->and($this->standIn->calls())->toBe(['GET /videos/:id'])
        ->and($this->standIn->videoIds())->toBe(['vid-1']);
});

/**
 * Starts a check whose answer reaches the page only after 2 seconds. The delay is in the
 * browser, because the panel of a test answers one request at a time.
 */
function startSlowCheck(AwaitableWebpage $page): void
{
    $page->script(<<<'JS'
        (() => {
            const send = window.fetch
            window.fetch = async (url, options) => {
                const response = await send(url, options)
                if (String(options?.body).includes('checkVideo')) await new Promise((resolve) => setTimeout(resolve, 2000))
                return response
            }
        })()
    JS);
    hideTab($page, false);
    $page->wait(0.3);
}

it('does not bring a removed Video back with a late answer', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'processing']]]]);
    $page = openLesson($lesson = lessonWithVideo())->assertSee(PREPARING);
    startSlowCheck($page);

    $page->press('Remove')->assertSee('No video yet');
    $page->wait(3)->assertSee('No video yet')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBeNull()->and(checks($this->standIn))->toBe(2);
});

it('saves while a check waits for its answer, and at once in Livewire 4', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'processing']]]]);
    $page = openLesson(lessonWithVideo())->assertSee(PREPARING);
    startSlowCheck($page);

    $start = microtime(true);
    $page->press('Save changes')->assertSee('Saved');

    expect(microtime(true) - $start)->toBeLessThan(hasLivewire4() ? 1.2 : 4)->and(checks($this->standIn))->toBe(2);
});

it('does not lose a redraw of the page that starts together with a call that draws nothing', function (string $start) {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['status' => 'processing']]]]);
    $page = openLesson(lessonWithVideo())->assertSee(PREPARING)->assertSee('Edit Lesson');

    // Livewire sends two calls that start together as one.
    $page->script("(() => {
        const field = Alpine.\$data(document.getElementById('form.video_id'))
        // A redraw brings the right heading back.
        document.querySelector('.fi-header-heading').textContent = 'Old heading'
        {$start}
        queueMicrotask(() => field.\$wire.\$refresh())
    })()");

    $page->assertSee('Edit Lesson')->assertDontSee('Old heading');
})->with([
    'a check' => ['field.check()'],
    'the list of the chooser' => ['field.openChooser()'],
]);

it('shows the last known status when Lakeview does not answer', function () {
    signIn();
    $this->standIn(['videos' => READY, 'refusesChecks' => ['status' => 503, 'code' => 'service_unavailable']]);
    $page = openLesson($lesson = lessonWithVideo())
        ->assertSee("Lakeview didn't answer. The status shows here when it does.");
    $page->fill('[id="form.title"]', 'New title')->press('Save changes')->assertSee('Saved');
    expect($lesson->refresh())->title->toBe('New title')->video_id->toBe('vid-1');

    StatusCopy::create(['video_id' => 'vid-1', 'status' => 'ready', 'title' => 'Known title', 'checked_at' => now()]);
    openLesson($lesson)->assertSee('Known title')->assertSee('play');
});

it('says that uploads are not available when the token is refused, and I can still save', function () {
    signIn();
    $this->standIn(['videos' => READY, 'refusesChecks' => ['status' => 401, 'code' => 'unauthenticated']]);
    $page = openLesson($lesson = lessonWithVideo());

    $page->assertSee(UNAVAILABLE)->assertSee('You can still edit and save the rest of the form.')
        ->assertDontSee('Lakeview refused the token.')
        ->fill('[id="form.title"]', 'New title')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh())->title->toBe('New title')->video_id->toBe('vid-1');
});

it('gives a person who can only view the player and no buttons', function () {
    signIn(User::factory()->viewer()->create());
    $this->standIn(['videos' => READY]);

    visit('/admin/lessons/'.lessonWithVideo()->getKey())->assertSee('3:58, play')
        ->assertDontSee('Replace')->assertDontSee('Remove')->assertDontSee('Upload')
        ->press('play')->assertPresent('.fi-main iframe');
});

it('gives a person who can only view the status without advice', function () {
    signIn(User::factory()->viewer()->create());

    visit('/admin/lessons/'.lessonWithVideo()->getKey())->assertSee('This video is no longer in Lakeview.')->assertDontSee('remove it');
});

it('follows each Video of a Repeater', function () {
    signIn();
    $this->standIn(['videos' => ['vid-1' => [['title' => 'First', 'status' => 'ready']], 'vid-2' => [['title' => 'Second', 'status' => 'failed']], 'vid-3' => [['title' => 'Third', 'status' => 'processing'], ['title' => 'Third', 'status' => 'ready']]]]);

    $page = openLesson(Lesson::factory()->create(['clips' => [['video_id' => 'vid-1'], ['video_id' => 'vid-2'], ['video_id' => 'vid-3']]]));

    $page->assertSee('First')->assertSee("Lakeview couldn't prepare this video.")->assertSee('Third');
    $page->wait(6);
    expect(checks($this->standIn))->toBe(4)
        ->and(StatusCopy::pluck('status', 'video_id')->all())->toBe(['vid-1' => 'ready', 'vid-2' => 'failed', 'vid-3' => 'ready']);
});
