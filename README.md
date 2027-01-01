# Lakeview for Filament

A form field for Filament that sends a video file to [Lakeview](https://withlakeview.com) and keeps its Video ID on your record, and a table column that shows the poster and the status of the Video.

This is an early version.

- [Quick start](#quick-start)
- [Install](#install)
- [The field](#the-field)
- [The column](#the-column)
- [Show the Video on your site](#show-the-video-on-your-site)
- [The video sitemap](#the-video-sitemap)
- [Test your form](#test-your-form)
- [When something is wrong](#when-something-is-wrong)
- [Development](#development)

## Quick start

This adds a Video to a `Lesson`. Each step has its details below.

1. [Install the package](#install), set `LAKEVIEW_SDK_TOKEN` in `.env`, and run `php artisan lakeview-filament:setup`.
2. Add a column for the Video ID, and run `php artisan migrate`:

   ```php
   Schema::table('lessons', function (Blueprint $table) {
       $table->string('video_id')->nullable();
   });
   ```

3. If the model has a `$fillable` list, add `video_id` to it.
4. Add the field to the form, `app/Filament/Resources/Lessons/Schemas/LessonForm.php`:

   ```php
   use Filament\Forms\Components\TextInput;
   use Filament\Schemas\Schema;
   use Lakeview\Filament\Forms\LakeviewVideo;

   public static function configure(Schema $schema): Schema
   {
       return $schema->components([
           TextInput::make('title')->required(),
           LakeviewVideo::make('video_id')
               ->label('Video')
               ->titleFrom('title')
               ->columnSpanFull(),
       ]);
   }
   ```

5. Add the column to the table, `app/Filament/Resources/Lessons/Tables/LessonsTable.php`:

   ```php
   use Filament\Actions\EditAction;
   use Filament\Tables\Columns\TextColumn;
   use Filament\Tables\Table;
   use Lakeview\Filament\Tables\LakeviewVideoColumn;

   public static function configure(Table $table): Table
   {
       return $table
           ->columns([
               LakeviewVideoColumn::make('video_id')->label('Video'),
               TextColumn::make('title')->searchable(),
           ])
           ->recordActions([EditAction::make()]);
   }
   ```

6. Open a lesson in your panel, drop a video file on the row, and save.
7. [Show the Video on your site](#show-the-video-on-your-site).
8. [Add the video sitemap](#the-video-sitemap), so that Google finds the pages with a Video sooner.

## Install

You need PHP 8.3 or later, Laravel 12 or 13, a [Filament panel](https://filamentphp.com/docs/introduction/installation) (4.17 or later, or 5.12 or later), and a Lakeview account.

```sh
composer require lakeview/filament
```

In Lakeview, open **Settings**, then **API tokens**, and make a token with the scope `mcp` or `full`. The scope `mcp` cannot delete Videos. Put the token in the `.env` file of your application, and check that `APP_URL` is the address of your site as the browser shows it, with its port:

```env
APP_URL=http://localhost:8000
LAKEVIEW_SDK_TOKEN=<your token>
```

The token stays on your server. The browser never gets it.

Then run:

```sh
php artisan lakeview-filament:setup
```

The command checks your token and adds the migration of this package to your application. It asks before it runs the migration, and before it allows the address of your panel in Lakeview, so that the player works there. At the end it prints the address of the [video sitemap](#the-video-sitemap). With `--no-interaction` it asks nothing: it checks, reports, and adds only the migration file. You can run it again at any time.

### Do the same steps by hand

1. Give the token the abilities `videos:read`, `videos:write`, `uploads:read` and `uploads:write`.
2. Add the table `lakeview_status_copies`. It holds the last known status, poster and Search markup of each Video, so that your tables and pages open quickly.

   ```sh
   php artisan vendor:publish --tag=lakeview-filament-migrations
   php artisan migrate
   ```

3. In Lakeview, open **Settings**, then **Embed origins**, and add the address of your panel, for example `https://example.com`. The player works only on the addresses in this list. `http://localhost:8000` and `http://127.0.0.1:8000` are two addresses.

### When you update the package

A new version can bring a new migration, for example the columns for the Search markup. Run `php artisan lakeview-filament:setup` again. Or add it by hand:

```sh
php artisan vendor:publish --tag=lakeview-filament-migrations
php artisan migrate
```

The migrations that your application already has keep their names, and the Status Copies in the table stay. Until you run the migration, your pages show the player without the Search markup, and the log says what to do.

### When you deploy

On your server, run `php artisan migrate`, set the token, and allow the address of that site in Lakeview too.

## The field

The record keeps the Video ID in a string column of its own that can be empty: see the [quick start](#quick-start). Add the field to the form of your resource:

```php
use Lakeview\Filament\Forms\LakeviewVideo;

LakeviewVideo::make('video_id')->label('Video'),
```

`->columnSpanFull()` gives the row the full width of the form. An editor drops a file or chooses a Video that is in Lakeview. **Save** waits until the whole file is sent, but not until Lakeview has prepared the Video. **Remove** takes the Video off the record. It never deletes the Video in Lakeview.

Filament's own options work as usual, for example `label()`, `helperText()`, `required()`, `disabled()` and `hidden()`. The field adds two:

| Option | What it does |
| --- | --- |
| `->titleFrom('title')` | The first save after an upload gives the Video the value of the form field `title` as its title in Lakeview. Without this option, or if that field is empty, the Video keeps the name of its file. A Video that the editor chose from Lakeview is never renamed. |
| `->chooser(false)` | Hides "Choose from Lakeview", so that an editor can only upload. It takes a closure too. |

The chooser shows every Video in your Lakeview library that is ready. The package has no limits for each user.

### An upload that stopped

If the tab closes during an upload, the field offers the Unfinished Upload when the same person opens the same form again in the same browser. The editor picks the same file, and only the missing parts are sent. Lakeview keeps an Unfinished Upload for 24 hours after its last part, and for 7 days at most.

### In a Repeater

The field works in a Repeater, and more than once on a form:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('chapters')
    ->relationship()
    ->schema([
        TextInput::make('title'),
        LakeviewVideo::make('video_id')->label('Video')->titleFrom('title'),
    ]),
```

The name in `titleFrom()` is relative to the field, as in Filament's `$get()`: here it is the title of the chapter. `titleFrom('../../title')` is the title of the lesson.

A Repeater without `->relationship()` stores its items as JSON, and gives them new keys at each load. So after the tab was closed, an Unfinished Upload is not offered again there. This is also so in a Builder, and in a new item that is not saved yet.

### What a save checks

A save asks Lakeview if a changed Video ID exists. An ID that the form was opened with never blocks a save, also when Lakeview does not answer or the Video is gone. This is so in every Repeater, and in a form without a record, such as a settings page.

### People who can only view

A disabled field shows the player or the status, and no buttons. The server also refuses every change to it. Filament's View page shows the form in this way by default. If your resource has its own infolist, the field is not in it: this version has no infolist entry.

## The column

```php
use Lakeview\Filament\Tables\LakeviewVideoColumn;

LakeviewVideoColumn::make('video_id')->label('Video'),
```

The column shows a small poster, a label when the Video is not ready, and a placeholder when there is no Video. The table opens with the last known status and never waits for Lakeview. After that, it checks the Videos that can still change, at most 10 for each load. A table with two of these columns checks at most 10 for each column.

A Video that was ready is not checked again in the table. So if somebody deletes it in Lakeview, the table shows this only after someone opens the record.

## Show the Video on your site

Put Lakeview's player on your public page with the Blade component. This is the page of a lesson:

```blade
<h1>{{ $lesson->title }}</h1>

<x-lakeview::video :id="$lesson->video_id" :title="$lesson->title" />
```

The component prints Lakeview's player, in the shape of the Video. It prints nothing when the ID is empty. Other attributes, such as `class`, go on the player. Until the Video is ready, the player says that it is still processing. Allow the address of this page in Lakeview too, if it is not the address of your panel.

### Search results

In Lakeview, the switch **Show in search results** on the Video decides if your page tells search engines about it. When the switch is on and the Video can play, the component also prints the Search markup: a `VideoObject` in JSON-LD, with a `Clip` for each key moment. Otherwise it prints only the player.

The link of a key moment is the address of your page with `lakeview_t`, the start of the moment in seconds, for example `https://example.com/lessons/7?lakeview_t=90`. The component keeps the other parameters of the address. On an address with `lakeview_t`, the player starts at that time.

The component never waits for Lakeview. It uses the Status Copy, and when that copy is missing or older than 12 hours, it asks Lakeview after the page is sent. So the first visit after a change in Lakeview can still show the earlier Search markup.

## The video sitemap

A video sitemap tells Google which pages of your site show a Video, so that it finds them sooner. The package makes it from your records and their Status Copies. Tell it once which records have a public page with a Video. Do this in a service provider, for example in the `boot` method of `app/Providers/AppServiceProvider.php`:

```php
use App\Models\Lesson;
use Lakeview\Filament\Sitemap\VideoSitemap;

public function boot(): void
{
    VideoSitemap::pages(
        Lesson::query()->where('published', true),
        fn (Lesson $lesson) => route('lessons.show', $lesson),
        video: 'video_id',
    );
}
```

The first argument is the records that have a public page. The second gives the address of the page of a record. `video` is the attribute with the Video ID, and `video_id` is the default.

- For each other kind of record, call `VideoSitemap::pages()` again.
- For a page with a second Video, call it again with the other attribute, for example `video: 'trailer_id'`. The page is then in the sitemap once, with the two Videos. When two calls give the same page with the same Video, the Video is in it once.
- A record with an empty Video ID is not in the sitemap. A Video is in it only when its switch **Show in search results** is on and the Video can play, as for the [Search markup](#search-results).

The sitemap is at `/lakeview-video-sitemap.xml` of your site, for example `https://example.com/lakeview-video-sitemap.xml`. Run `php artisan lakeview-filament:setup` again: it prints the address, and the line for `robots.txt`. The name of its route is `lakeview-filament.video-sitemap`. Without a call to `VideoSitemap::pages()`, the address answers 404. Past 50,000 records, the address is an index of numbered files: `/lakeview-video-sitemap-1.xml`, `/lakeview-video-sitemap-2.xml` and on. Each file holds at most 50,000 records of one call of `VideoSitemap::pages()`, in the order of their key. The order of your query has no effect. The sitemap has the same tags as the one of Lakeview's WordPress plugin.

### Tell Google about it

Add this line to `public/robots.txt`, with the address of your site. The package does not change that file.

```text
Sitemap: https://example.com/lakeview-video-sitemap.xml
```

Also add the sitemap in [Google Search Console](https://search.google.com/search-console): open your site, then **Sitemaps**, and add `lakeview-video-sitemap.xml`. Search Console then shows when Google read the sitemap, and the Videos that it found.

### When a change shows

The sitemap never waits for Lakeview. It is made again at each request from your records and their Status Copies, so a change to a record shows at once.

A change in Lakeview, for example to the switch **Show in search results**, shows when the Status Copy of the Video is checked again:

- When a Status Copy is missing or older than 12 hours, each request of a file of the sitemap asks Lakeview after the answer is sent. It asks for at most 50 Videos of that file, those that waited longest first. So with more than 50 such Videos in a file, some wait for later requests.
- A public page with the [component](#show-the-video-on-your-site) checks its Video in the same way. When a visit to the page already checked the Video, the change shows in the sitemap at once.

With numbered files, the package finds which records go in each file once an hour, and keeps that in the cache of your application. A new record is in the sitemap at once, in the last file of its call. Google then reads the sitemap again when it decides to.

### Make your own sitemap

If you make your own sitemap, the Status Copy has the fields for it. It is in your database, so your sitemap needs no call to Lakeview:

```php
use Lakeview\Filament\Library\StatusCopy;

$copy = StatusCopy::find($lesson->video_id);
```

| Field | What it holds |
| --- | --- |
| `search_listing` | `true` when the switch **Show in search results** is on. `null` until the copy is checked after you add the migration. |
| `search_markup['video_object']` | The schema.org `VideoObject`: `name`, `description` (only when there is one), `thumbnailUrl`, `uploadDate`, `duration` (only when it is known, for example `PT4M13S`), `embedUrl` and `contentUrl`. `contentUrl` is the Video's Search file address: only Google's crawler can fetch it. `null` when the switch is off or the Video cannot play. |
| `search_markup['key_moments']` | A list of `name`, `start_offset` and `end_offset`, in seconds. It can be empty. |
| `title`, `duration`, `poster_url`, `width`, `height` | The title, the length in seconds, the poster, and the size of the Video. |
| `checked_at` | When the copy was last checked with Lakeview. |

Put a Video in your sitemap only when `search_markup` is not `null`, and use the address of your page for it.

## Test your form

In a test, `Saloon::fake()` answers in the place of Lakeview, so no call leaves your application. Add its package first:

```sh
composer require --dev saloonphp/laravel-plugin
```

This test puts a Video on a lesson. Its class uses `RefreshDatabase`. The answer needs all of these attributes:

```php
use App\Filament\Resources\Lessons\Pages\EditLesson;
use App\Models\Lesson;
use App\Models\User;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Livewire\Livewire;
use Saloon\Http\Faking\MockResponse;
use Saloon\Laravel\Facades\Saloon;

public function test_an_editor_adds_a_video_to_a_lesson(): void
{
    Saloon::fake([GetRequest::class => MockResponse::make(['data' => [
        'id' => 'video-1',
        'type' => 'videos',
        'attributes' => [
            'title' => 'Tying a bowline',
            'status' => 'ready',
            'team_id' => 'team-1',
            'origin' => 'uploaded',
            'tags' => [],
            'custom_fields' => [],
            'not_matching_fields' => [],
            'search_listing' => false,
            'search_markup' => null,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
        ],
        'meta' => ['available_actions' => []],
    ]])]);
    $this->actingAs(User::factory()->create());
    $lesson = Lesson::create(['title' => 'Tying a bowline']);

    Livewire::test(EditLesson::class, ['record' => $lesson->getKey()])
        ->fillForm(['video_id' => 'video-1'])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertSame('video-1', $lesson->refresh()->video_id);
}
```

To test a Video that is gone, answer with `MockResponse::make(['errors' => [['status' => '404', 'code' => 'resource_not_found']]], 404)`, and expect `assertHasFormErrors(['video_id'])`.

The status checks and the upload start in the browser, so a Livewire test makes no such calls. A request that you did not fake fails the test after `Saloon\Config::preventStrayRequests()`.

## When something is wrong

The log has the cause and the fix of a broken setup. With `APP_DEBUG=true`, the row shows them too.

| What you see | What to do |
| --- | --- |
| "Video uploads aren't available right now." | Read the log, or run `php artisan lakeview-filament:setup`. |
| "This video is not embeddable on this site." | Allow the exact address of the page in Lakeview, under **Settings**, then **Embed origins**. |
| The row or the column has no style, or does nothing | Run `php artisan filament:assets`. |
| The upload stops, or there is no poster or player, on a site with a Content-Security-Policy | Allow `https://play.withlakeview.com` in `frame-src` and `img-src`, and in `connect-src` the storage address that the console of the browser names. |

In Filament 4, the calls of one page wait for each other. So while Lakeview is slow to answer a status check, a save can wait up to 4 seconds. In Filament 5 it does not wait.

## Development

You need PHP 8.3 or later, Node 22 or later, and one download of the test browser.

```sh
composer install
npm install
npx playwright install chromium --only-shell
```

| Command | What it does |
| --- | --- |
| `composer test` | Runs all tests. |
| `composer test -- tests/Livewire` | Runs the form tests. `Saloon::fake()` answers for Lakeview. |
| `composer test -- tests/Page` | Runs the tests of the public page, with the Blade component. `Saloon::fake()` answers for Lakeview. |
| `composer test -- tests/Site` | Runs the tests of a site with no Filament panel, for example the video sitemap. |
| `composer test -- tests/Browser` | Runs the tests in a real browser. `tests/Support/stand-in.mjs` answers for Lakeview and its storage. |
| `composer check` | Checks the format and the types, and checks that `dist` is up to date. |
| `composer format` | Formats the PHP, the JavaScript and the CSS. |
| `npm run build` | Builds `dist` from `resources/js` and `resources/css`. Commit the result. |

No test calls a real Lakeview.

`composer install` takes Filament 5. Run the tests on Filament 4 too:

```sh
composer update -W --with "filament/filament:^4.17"
composer test
composer update -W                 # back to Filament 5
```

`resources/js/livewire.js` holds the differences between Livewire 4, under Filament 5, and Livewire 3, under Filament 4.

In a browser test, wait for an element with `assertPresent()` before you read its attributes: `assertAttribute()` waits without an end for an element that is not there. Playwright stays on 1.65, because the browser plugin of Pest cannot start 1.66.

### Try a change in your own application

Run this in your application, with the path to your copy of this repository:

```sh
composer config repositories.lakeview-filament path ../lakeview-filament
composer require "lakeview/filament:@dev"
```

A change in the package then works in your application at once. After a change to `dist`, run `php artisan filament:assets`.

### The demo panel

```sh
cp workbench/.env.example workbench/.env    # then set LAKEVIEW_SDK_TOKEN
composer demo:build
composer demo -- --port=8000
```

Open `/admin` on the address that it prints, and `/lessons/1` for the public page of the first lesson, with the component, after you add a Video to it. `/lakeview-video-sitemap.xml` is the video sitemap of the lessons. Sign in as `editor@example.com`, or as `viewer@example.com` to see what a person who can only view gets. The password is `password`.

The demo works with the Lakeview account of your token, so a Video that you upload there is a real one. The player works only on a site that your Team in Lakeview allows, for example `http://localhost:8000`.

`composer demo:build` empties the demo's database. Run it again after `composer install` or `composer update`, because they remove that database.

## License

MIT. See [LICENSE](LICENSE).
