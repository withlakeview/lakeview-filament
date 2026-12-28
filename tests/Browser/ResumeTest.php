<?php

declare(strict_types=1);

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Playwright\Page;
use Workbench\App\Models\Lesson;

/** The second part is on its way for three seconds, and never arrives. */
const PART_2_WAITS = [2 => ['delay' => 3000, 'drop' => true, 'times' => 1]];

/** Closes the tab, and opens an address in a new tab of the same browser. */
function closeAndOpen(AwaitableWebpage $page, string $url): AwaitableWebpage
{
    /** @var Page $tab */
    $tab = (fn () => $this->page)->call($page);
    $url = $page->script('location.origin').$url;
    $newTab = $tab->context()->newPage()->goto($url);
    $tab->close();

    return new AwaitableWebpage($newTab, $url);
}

/** Starts an upload of five parts, and closes the tab when only the second part is missing. */
function leaveUpload(string $url, string $fieldId = 'form.video_id', string $name = 'lesson.mp4'): AwaitableWebpage
{
    $page = visit($url)->assertPresent("[id=\"{$fieldId}\"]");
    dropFile($page, $name, 20, $fieldId);
    $page->assertSee('Uploading, 80%');

    return $page;
}

function editUrl(Lesson $lesson): string
{
    return "/admin/lessons/{$lesson->getKey()}/edit";
}

it('continues an upload after the tab was closed, and sends only the missing part', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $lesson = Lesson::factory()->create();
    $page = closeAndOpen(leaveUpload(editUrl($lesson)), editUrl($lesson));

    $page->assertSee('Unfinished upload')->assertSee('lesson.mp4')->assertSee('Resume')->assertSee('Discard');
    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    expect(timesSent($this->standIn))->toBe([1, 2, 1, 1, 1])
        ->and(array_count_values($this->standIn->calls())['POST /uploads'])->toBe(1)
        ->and($lesson->refresh()->video_id)->toBe($this->standIn->videoIds()[0]);

    closeAndOpen($page, editUrl($lesson))->assertSee(PREPARING)->wait(1)->assertDontSee('Unfinished upload');
});

it('asks me to stay only while an upload runs', function () {
    signIn();
    $this->standIn(['parts' => [1 => ['delay' => 1500]]]);
    // True when the browser would close the tab without a question.
    $canLeave = "window.dispatchEvent(new Event('beforeunload', { cancelable: true }))";
    $page = visit(editUrl(Lesson::factory()->create()))->assertSee('No video yet');
    expect($page->script($canLeave))->toBeTrue();

    dropFile($page, 'lesson.mp4', 4);
    $page->assertSee('Uploading, ');
    expect($page->script($canLeave))->toBeFalse();
    $page->press('Cancel')->assertSee('No video yet');
    expect($page->script($canLeave))->toBeTrue();

    dropFile($page, 'lesson.mp4', 4);
    $page->assertSee('Uploading, ')->assertSee(PREPARING);
    expect($page->script($canLeave))->toBeTrue();
});

it('refuses a different file and names the original one', function (string $name, int $size, int $lastChanged) {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = editUrl(Lesson::factory()->create());
    $page = closeAndOpen(leaveUpload($url), $url)->assertSee('Unfinished upload');
    $calls = $this->standIn->calls();

    dropFile($page, $name, $size, lastChanged: $lastChanged);
    $page->assertSee("This isn't the file that you started with.")->assertSee('Resume with the original file: lesson.mp4');
    expect($this->standIn->calls())->toBe($calls);

    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee(PREPARING);
    expect(timesSent($this->standIn))->toBe([1, 2, 1, 1, 1]);
})->with([
    'the name' => ['another.mp4', 20, 1_700_000_000_000],
    'the size' => ['lesson.mp4', 19, 1_700_000_000_000],
    'the time' => ['lesson.mp4', 20, 1_700_000_000_001],
]);

it('discards an Unfinished Upload, also in Lakeview', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = editUrl(Lesson::factory()->create());
    $page = closeAndOpen(leaveUpload($url), $url);

    $page->assertSee('Unfinished upload')->press('Discard')->assertSee('No video yet')->wait(0.5);
    expect($this->standIn->calls())->toContain('POST /uploads/:id/cancel');

    closeAndOpen($page, $url)->assertSee('No video yet')->wait(1)->assertDontSee('Unfinished upload');
});

it('gives the row back to the Attached Video when I discard', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS, 'videos' => READY]);
    $url = editUrl($lesson = Lesson::factory()->create(['video_id' => 'vid-1']));

    closeAndOpen(leaveUpload($url), $url)->assertSee('Unfinished upload')->press('Discard')->assertSee('3:58, play')
        ->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBe('vid-1');
});

it('says that the upload is too old when I open the form', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = editUrl(Lesson::factory()->create());
    $page = leaveUpload($url);
    // Lakeview no longer knows the upload.
    $this->standIn();

    $page = closeAndOpen($page, $url)->assertSee('This upload is too old to resume.')->assertSee('Upload the file again.')
        ->assertSee('Choose from Lakeview')->assertDontSee('Discard');

    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee(PREPARING);
    closeAndOpen($page, $url)->assertSee('No video yet')->wait(1)->assertDontSee('too old');
});

it('says that the upload is too old when I resume', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = editUrl(Lesson::factory()->create());
    $page = closeAndOpen(leaveUpload($url), $url)->assertSee('Unfinished upload');
    $this->standIn();

    dropFile($page, 'lesson.mp4', 20);

    $page->assertSee('This upload is too old to resume.')->assertSee('Choose from Lakeview')->assertDontSee('Try again');
    expect($this->standIn->parts())->toBe([]);
    closeAndOpen($page, $url)->assertSee('No video yet');
});

it('gives the Video of an upload that was complete, and sends nothing again', function () {
    signIn();
    $url = editUrl($lesson = Lesson::factory()->create());
    $page = visit($url)->assertPresent('[id="form.video_id"]');
    // The panel makes the Video, but its answer does not reach the page.
    $page->script(<<<'JS'
        (() => {
            const send = window.fetch
            window.fetch = async (url, options) => {
                const response = await send(url, options)
                if (String(options?.body).includes('finishUpload')) await new Promise(() => {})
                return response
            }
        })()
    JS);
    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee('Uploading, 100%')->wait(1);
    expect($this->standIn->videoIds())->toHaveCount(1);

    $page = closeAndOpen($page, $url)->assertSee('Unfinished upload');
    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');

    expect(timesSent($this->standIn))->toBe([1, 1, 1, 1, 1])
        ->and($this->standIn->videoIds())->toBe([$lesson->refresh()->video_id]);
});

it('keeps the Unfinished Uploads of two fields and of two records apart', function () {
    signIn();
    $this->standIn(['parts' => [2 => ['delay' => 3000, 'drop' => true, 'times' => 2]]]);
    $lesson = Lesson::factory()->create();
    $page = leaveUpload(editUrl($lesson));
    dropFile($page, 'trailer.mp4', 12, 'form.trailer_id');
    $page->assertSee('Uploading, 66%');

    $page = closeAndOpen($page, editUrl(Lesson::factory()->create()))->assertSee('No video yet')->wait(1)
        ->assertDontSee('Unfinished upload');

    $page = closeAndOpen($page, editUrl($lesson))->assertSee('lesson.mp4')->assertSee('trailer.mp4');
    dropFile($page, 'lesson.mp4', 20, 'form.trailer_id');
    $page->assertSee('Resume with the original file: trailer.mp4')->assertSee('Resume with the same file: lesson.mp4');
    dropFile($page, 'trailer.mp4', 12, 'form.trailer_id');
    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved')->assertSee('Unfinished upload');

    expect($lesson->refresh())->video_id->toBeNull()->trailer_id->toBe($this->standIn->videoIds()[0]);
});

/** Ends the session of the browser, as signing out does. */
function signOut(): void
{
    session()->flush();
    session()->save();
}

it('does not show the upload, or the name of its file, to another person in the same browser', function () {
    $owner = signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = editUrl(Lesson::factory()->create());
    $page = leaveUpload($url);

    signOut();
    signIn();
    $page = closeAndOpen($page, $url)->assertSee('No video yet')->wait(1)
        ->assertDontSee('Unfinished upload')->assertDontSee('lesson.mp4');
    $stored = $page->script('JSON.stringify(localStorage)');
    expect($stored)->toContain('lakeview-upload-')->not->toContain('lesson.mp4')
        ->and($this->standIn->calls())->not->toContain('POST /uploads/:id/resume');

    signOut();
    signIn($owner);
    closeAndOpen($page, $url)->assertSee('Unfinished upload')->assertSee('lesson.mp4');
});

it('offers the upload of a lesson that was never saved on the next new lesson', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $url = '/admin/lessons/create';
    $page = closeAndOpen(leaveUpload($url), editUrl(Lesson::factory()->create()))
        ->assertSee('No video yet')->wait(1)->assertDontSee('Unfinished upload');

    $page = closeAndOpen($page, $url)->assertSee('Unfinished upload')->assertSee('lesson.mp4');
    dropFile($page, 'lesson.mp4', 20);
    $page->assertSee(PREPARING);

    expect(timesSent($this->standIn))->toBe([1, 2, 1, 1, 1]);
});

it('offers the upload again in a saved item of a Repeater with a relationship', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $lesson = Lesson::factory()->create();
    [$first, $second] = [$lesson->chapters()->create(['title' => 'One']), $lesson->chapters()->create(['title' => 'Two'])];

    $page = closeAndOpen(leaveUpload(editUrl($lesson), "form.chapters.record-{$second->getKey()}.video_id"), editUrl($lesson));

    $page->assertSee('Unfinished upload');
    $shown = "(id) => document.getElementById(id).closest('.lakeview-video').textContent.includes('lesson.mp4')";
    expect($page->script("({$shown})('form.chapters.record-{$second->getKey()}.video_id')"))->toBeTrue()
        ->and($page->script("({$shown})('form.chapters.record-{$first->getKey()}.video_id')"))->toBeFalse();
});

it('keeps nothing for an item of a Repeater that stores its items as JSON', function () {
    signIn();
    $this->standIn(['parts' => PART_2_WAITS]);
    $page = visit($url = editUrl(Lesson::factory()->create(['clips' => [['video_id' => null]]])))->assertPresent('[id="form.video_id"]');
    $clip = $page->script("document.querySelector('[id^=\"form.clips.\"][id$=\".video_id\"]').id");
    dropFile($page, 'lesson.mp4', 20, $clip);
    $page->assertSee('Uploading, 80%');

    expect($page->script('JSON.stringify(localStorage)'))->not->toContain('lakeview-upload-');
    closeAndOpen($page, $url)->assertSee('No video yet')->wait(1)->assertDontSee('Unfinished upload');
});

it('uploads as usual when the browser cannot keep the upload', function (string $break) {
    signIn();
    $this->standIn();
    $page = visit(editUrl(Lesson::factory()->create()))->assertPresent('[id="form.video_id"]');
    $page->script($break);

    dropFile($page, 'lesson.mp4', 20);

    $page->assertSee(PREPARING)->press('Save changes')->assertSee('Saved');
    expect($this->standIn->videoIds())->toHaveCount(1);
})->with([
    'storage is full' => ["(() => { Storage.prototype.setItem = () => { throw new DOMException('full', 'QuotaExceededError') } })()"],
    'storage is blocked' => ["(() => { Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('blocked', 'SecurityError') } }) })()"],
]);
