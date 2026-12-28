<?php

declare(strict_types=1);

use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Filament\Tests\Support\SettingsPage;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Models\Lesson;

it('refuses a changed ID that is not in Lakeview', function () {
    signIn();
    $lesson = Lesson::factory()->create(['video_id' => 'vid-old']);
    Saloon::fake([GetRequest::class => Lakeview::error(404, 'resource_not_found')]);

    editLesson($lesson)
        ->fillForm(['title' => 'New title', 'video_id' => 'vid-gone'])
        ->call('save')
        ->assertHasFormErrors(['video_id' => 'This video is no longer in Lakeview.']);

    expect($lesson->refresh())->video_id->toBe('vid-old')->title->not->toBe('New title');
});

it('does not save a changed ID when Lakeview gives no clear answer', function (MockResponse $answer, string $message) {
    signIn();
    $lesson = Lesson::factory()->create();
    Saloon::fake([GetRequest::class => $answer]);

    editLesson($lesson)
        ->fillForm(['video_id' => 'vid-new'])
        ->call('save')
        ->assertHasFormErrors(['video_id' => $message]);

    expect($lesson->refresh()->video_id)->toBeNull();
})->with([
    'an error in Lakeview' => [Lakeview::error(500, 'server_error'), "Lakeview didn't answer, so this video can't be saved yet. Try again in a moment."],
    'a refused token' => [Lakeview::error(401, 'unauthenticated'), "Video uploads aren't available right now."],
]);

it('refuses a value that is not an ID', function (mixed $value) {
    signIn();
    $lesson = Lesson::factory()->create();
    Saloon::fake([]);

    editLesson($lesson)->set('data.video_id', $value)->call('save')->assertHasFormErrors(['video_id']);

    expect($lesson->refresh()->video_id)->toBeNull();
    Saloon::assertNothingSent();
})->with([
    'a list' => [['vid-1']],
    'a step up in the path' => ['..'],
    'a very long text' => [str_repeat('a', 300)],
]);

it('saves the other fields without a call to Lakeview when the ID did not change', function () {
    signIn();
    $lesson = Lesson::factory()->create(['video_id' => 'vid-gone']);
    Saloon::fake([]);

    editLesson($lesson)->fillForm(['title' => 'New title'])->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh())->video_id->toBe('vid-gone')->title->toBe('New title');
    Saloon::assertNothingSent();
});

it('saves a lesson without a Video', function () {
    signIn();
    $lesson = Lesson::factory()->create(['video_id' => 'vid-old']);
    Saloon::fake([]);

    editLesson($lesson)->fillForm(['video_id' => null])->call('save')->assertHasNoFormErrors();

    expect($lesson->refresh()->video_id)->toBeNull();
});

it('knows the saved IDs of a Repeater, also when its items move', function () {
    signIn();
    $lesson = Lesson::factory()->create(['clips' => [['video_id' => 'vid-1'], ['video_id' => 'vid-2']]]);
    Saloon::fake([GetRequest::class => Lakeview::error(404, 'resource_not_found')]);

    $page = editLesson($lesson);
    $page->set('data.clips', array_reverse($page->get('data.clips'), true))->call('save')->assertHasNoFormErrors();

    expect(array_column($lesson->refresh()->clips, 'video_id'))->toBe(['vid-2', 'vid-1']);
    Saloon::assertNothingSent();

    $first = array_key_first($page->get('data.clips'));
    $page->set("data.clips.{$first}.video_id", 'vid-gone')->call('save')->assertHasFormErrors(["clips.{$first}.video_id"]);
});

it('saves a form without a record while Lakeview is down, when its Videos did not change', function (array $saved) {
    signIn();
    SettingsPage::$saved = $saved;
    Saloon::fake([]);

    Livewire::test(SettingsPage::class)->call('save')->assertHasNoErrors();

    expect(SettingsPage::$saved)->toBe(['video_id' => null, 'playlist' => [], 'clips' => [], ...json_decode(json_encode($saved), true)]);
    Saloon::assertNothingSent();
})->with([
    'one field' => [['video_id' => 'vid-gone']],
    'a simple Repeater, which keeps a plain list of IDs' => [['playlist' => ['vid-gone', 'vid-2']]],
    'a collection, as the cast AsCollection gives' => [fn () => ['clips' => collect([['video_id' => 'vid-gone']])]],
]);

it('asks Lakeview about a changed ID in a form without a record, and only until it was saved', function () {
    signIn();
    SettingsPage::$saved = ['playlist' => ['vid-1']];
    $page = Livewire::test(SettingsPage::class);
    $path = 'data.playlist.'.array_key_first($page->get('data.playlist')).'.video_id';

    Saloon::fake([GetRequest::class => Lakeview::error(404, 'resource_not_found')]);
    $page->set($path, 'vid-gone')->call('save')->assertHasErrors($path);

    Saloon::fake([GetRequest::class => Lakeview::video('vid-2')]);
    $page->set($path, 'vid-2')->call('save')->assertHasNoErrors();
    expect(SettingsPage::$saved['playlist'])->toBe(['vid-2']);

    Saloon::fake([GetRequest::class => Lakeview::error(500, 'server_error')]);
    $page->call('save')->assertHasNoErrors();
});
