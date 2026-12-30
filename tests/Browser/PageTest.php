<?php

declare(strict_types=1);

use Lakeview\Filament\Library\VideoLibrary;
use Pest\Browser\Api\AwaitableWebpage;
use Workbench\App\Models\Lesson;

it('starts the player at a key moment when someone comes from its link in search results', function () {
    $this->standIn(['videos' => ['vid-1' => [[
        'status' => 'ready',
        'search_listing' => true,
        'search_markup' => [
            'video_object' => ['@context' => 'https://schema.org', '@type' => 'VideoObject', 'name' => 'Tying a bowline'],
            'key_moments' => [['name' => 'The rabbit', 'start_offset' => 90, 'end_offset' => 253]],
        ],
    ]]]]);
    app(VideoLibrary::class)->check('vid-1');
    $lesson = Lesson::factory()->create(['video_id' => 'vid-1']);

    $page = visit("/lessons/{$lesson->getKey()}")->assertPresent('iframe[src]');
    $clipUrl = $page->script("JSON.parse(document.querySelector('script[type=\"application/ld+json\"]').textContent).hasPart[0].url");
    $page->assertAttribute('iframe[src]', 'src', "{$this->standIn->url}/embed/vid-1");

    expect($clipUrl)->toEndWith("/lessons/{$lesson->getKey()}?lakeview_t=90");
    visit($clipUrl)
        ->assertAttribute('iframe[src]', 'src', "{$this->standIn->url}/embed/vid-1?start=90")
        ->assertAttributeContains('iframe[src]', 'allow', 'autoplay')
        ->withinFrame('iframe[src]', fn (AwaitableWebpage $player) => $player->assertSee('The Lakeview player, from second 90'));
});
