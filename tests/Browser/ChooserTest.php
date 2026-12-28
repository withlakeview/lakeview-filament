<?php

declare(strict_types=1);

use Lakeview\Filament\Forms\LakeviewVideo;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Lesson;

const LIBRARY = [
    'vid-4' => [['status' => 'ready', 'title' => 'Night sailing', 'duration' => 665]],
    'vid-3' => [['status' => 'processing', 'title' => 'Not ready yet']],
    'vid-2' => [['status' => 'ready', 'title' => 'Reefing the mainsail', 'duration' => 287]],
    'vid-1' => [['status' => 'ready', 'title' => 'Tying a bowline', 'duration' => 238]],
];

// Each field of the form has a window with this button.
const SHOW_MORE = '.fi-modal-open .lakeview-video-chooser > .fi-btn';

/** @return list<string> The titles in the open window, in their order. */
function choices(AwaitableWebpage $page): array
{
    return $page->script("[...document.querySelectorAll('.fi-modal-open .lakeview-video-cards .lakeview-video-title')].map((title) => title.textContent)");
}

function clickChoice(AwaitableWebpage $page, string $title): void
{
    $page->script("[...document.querySelectorAll('.fi-modal-open .lakeview-video-cards button')].find((card) => card.textContent.includes('{$title}')).click()");
}

it('shows the Videos that are ready, newest first, and more when I ask', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY, 'videosPerPage' => 2]);
    $page = openLesson($lesson = Lesson::factory()->create());

    $page->press('Choose from Lakeview')->assertSee('Night sailing')->assertSee('11:05');
    expect(choices($page))->toBe(['Night sailing', 'Reefing the mainsail']);

    $page->click(SHOW_MORE)->assertSee('Tying a bowline')->assertMissing(SHOW_MORE);
    expect(choices($page))->toBe(['Night sailing', 'Reefing the mainsail', 'Tying a bowline']);

    clickChoice($page, 'Reefing the mainsail');
    $page->assertMissing('.fi-modal-open')->assertSee('4:47, play')->press('Save changes')->assertSee('Saved');
    expect($lesson->refresh())->video_id->toBe('vid-2')->title->toBe('Tying a bowline')
        ->and($this->standIn->calls())->not->toContain('PUT /videos/:id');
});

it('finds a part of a title, and Enter does not save the lesson', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY]);
    $page = openLesson(Lesson::factory()->create());

    $page->press('Choose from Lakeview')->assertSee('Night sailing')
        ->fill('.fi-modal-open input[type="search"]', 'BOWL')->assertDontSee('Night sailing')
        ->keys('.fi-modal-open input[type="search"]', 'Enter');
    expect(choices($page))->toBe(['Tying a bowline']);

    $page->fill('.fi-modal-open input[type="search"]', 'xyz')->assertSee('No video has this in its title.')->assertDontSee('Saved');
});

it('says when Lakeview has no Video that is ready', function () {
    signIn();
    $this->standIn(['videos' => ['vid-3' => LIBRARY['vid-3']]]);

    openLesson(Lesson::factory()->create())->press('Choose from Lakeview')->assertSee('No video in Lakeview is ready yet.');
});

it('says when Lakeview does not answer, and tries again when I ask', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY, 'refusesLists' => ['status' => 503, 'code' => 'service_unavailable']]);
    $page = openLesson(Lesson::factory()->create());

    $page->press('Choose from Lakeview')->assertSee("Lakeview didn't answer. Try again in a moment.");

    $this->standIn(['videos' => LIBRARY]);
    $page->click('.fi-modal-open .is-problem button')->assertSee('Night sailing')->assertDontSee("Lakeview didn't answer.");
});

it('keeps the window open when the Video that I choose is gone', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY]);
    $page = openLesson(Lesson::factory()->create())->press('Choose from Lakeview')->assertSee('Night sailing');
    $this->standIn(['videos' => []]);

    clickChoice($page, 'Night sailing');

    $page->assertSee("This video isn't ready any more. Choose another one.")->assertPresent('.fi-modal-open');
});

it('replaces the Video with one from Lakeview, and keeps it when I close the window', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY]);
    $page = openLesson($lesson = Lesson::factory()->create(['video_id' => 'vid-1']))->assertSee('3:58, play');

    replaceWith($page, 'Choose from Lakeview');
    $page->assertSee('Night sailing')->keys('.fi-modal-open input[type="search"]', 'Escape')
        ->assertMissing('.fi-modal-open')->assertSee('3:58, play');

    replaceWith($page, 'Choose from Lakeview');
    $page->assertSee('Night sailing');
    clickChoice($page, 'Night sailing');
    $page->assertSee('11:05, play')->assertDontSee('3:58, play')->press('Save changes')->assertSee('Saved');

    expect($lesson->refresh()->video_id)->toBe('vid-4');
});

it('works with the keyboard', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY]);
    $page = openLesson(Lesson::factory()->create(['video_id' => 'vid-1']))->assertSee('3:58, play');

    $page->keys('.lakeview-video-buttons .fi-dropdown-trigger:visible button', 'Enter')
        ->assertVisible('.fi-dropdown-panel:visible')
        ->keys(".fi-dropdown-panel:visible .fi-dropdown-list-item:has-text('Choose from Lakeview')", 'Enter')
        ->assertSee('Night sailing')
        ->keys('.fi-modal-open input[type="search"]', 'Tab')
        ->keys('.fi-modal-open .lakeview-video-cards button:focus', 'Enter')
        ->assertMissing('.fi-modal-open')->assertSee('11:05, play');
});

it('only uploads when the developer hides the chooser', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY]);
    LakeviewVideo::configureUsing(fn (LakeviewVideo $field) => $field->chooser(false));
    $page = openLesson(Lesson::factory()->create(['video_id' => 'vid-1', 'trailer_id' => 'vid-gone']))->assertSee('3:58, play')
        ->assertSee('Upload another one, or remove it.')->assertDontSee('Choose from Lakeview');
    $page->script("document.getElementById('form.video_id').addEventListener('click', (event) => { event.preventDefault(); document.body.dataset.browsed = 'yes' })");

    $page->press('Replace')->assertPresent('body[data-browsed]');
});

it('shows the new title after the save', function () {
    signIn();
    $this->standIn(['newVideo' => [['status' => 'ready', 'title' => 'IMG_0042']]]);
    $page = openLesson(Lesson::factory()->create());
    dropFile($page, 'IMG_0042.mp4', 4);
    $page->assertSee('IMG_0042')->assertSee('play');

    $page->press('Save changes')->assertSee('Tying a bowline')->assertDontSee('IMG_0042');

    expect($this->standIn->calls())->toContain('PUT /videos/:id');
});

it('keeps the Videos and the uploads of two fields and of moved and removed items apart', function () {
    signIn();
    $this->standIn(['videos' => LIBRARY, 'parts' => [1 => ['delay' => 3000, 'times' => 2]]]);
    $page = openLesson($lesson = Lesson::factory()->create(['clips' => [['title' => 'One'], ['title' => 'Two'], ['title' => 'Three']]]));
    [$one, $two, $three] = $page->script("[...document.querySelectorAll('[id^=\"form.clips.\"][id\$=\".video_id\"]')].map((field) => field.id)");

    // Two uploads run while the items move and one of them goes away.
    dropFile($page, 'removed.mp4', 4, $one);
    dropFile($page, 'kept.mp4', 4, $three);
    $page->assertSee('removed.mp4')->assertSee('kept.mp4');
    $page->script("document.getElementById('{$three}').closest('.fi-fo-repeater-item').querySelector('[wire\\\\:click*=\"moveUp\"]')?.click()");
    $page->wait(0.5);
    $page->script("document.getElementById('{$one}').closest('.fi-fo-repeater-item').querySelector('[wire\\\\:click*=\"delete\"]').click()");
    $page->assertDontSee('removed.mp4')->assertSee('kept.mp4');

    // The window of the trailer opens and fills only the trailer.
    $page->script("[...document.getElementById('form.trailer_id').parentElement.querySelectorAll('button')].find((button) => button.textContent.includes('Choose from Lakeview')).click()");
    $page->assertSee('Night sailing');
    expect($page->script("document.querySelectorAll('.fi-modal-open').length"))->toBe(1);
    clickChoice($page, 'Night sailing');
    $page->assertSee('11:05, play')->assertSee(PREPARING)->assertDontSee('Uploading, ')->press('Save changes')->assertSee('Saved');

    $newVideos = array_values(array_diff($this->standIn->videoIds(), array_keys(LIBRARY)));
    expect($newVideos)->toHaveCount(1)
        ->and($lesson->refresh())->trailer_id->toBe('vid-4')->video_id->toBeNull()
        ->and(array_column($lesson->clips, 'video_id', 'title'))->toBe(['Three' => $newVideos[0], 'Two' => null]);
});
