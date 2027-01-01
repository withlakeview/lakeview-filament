<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lakeview\Filament\LakeviewFilamentServiceProvider;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Lakeview\Filament\Tests\Support\Lakeview;
use Lakeview\Filament\Tests\TestCase;
use Lakeview\Sdk\Requests\Capabilities\ListRequest;
use Lakeview\Sdk\Requests\Team\AddEmbedOriginRequest;
use Lakeview\Sdk\Requests\Team\EmbedOriginsRequest;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\Request;
use Saloon\Laravel\Facades\Saloon;
use Workbench\App\Models\Lesson;

const TABLE = 'lakeview_status_copies';
const RUN_MIGRATION = 'Run this migration now? It adds the table lakeview_status_copies to your database.';
const UPDATE_TABLE = 'Run the migrations that your database does not have yet? They update the table lakeview_status_copies.';
const ALLOW_PANEL = 'Allow https://panel.example.com in Lakeview? The player then works on this site for all Videos of your Team.';

/** @return list<string> The copies of the migrations in the application. */
function addedMigrations(): array
{
    return File::glob(database_path('migrations/*_lakeview_status_copies_table.php'));
}

/** @param  array<class-string, MockResponse>  $answers */
function fakeLakeview(array $answers = []): void
{
    Saloon::fake([
        ListRequest::class => Lakeview::capabilities(),
        EmbedOriginsRequest::class => Lakeview::allowedAddresses(),
        AddEmbedOriginRequest::class => Lakeview::allowedAddresses(['https://panel.example.com']),
        ...$answers,
    ]);
}

beforeEach(function () {
    File::delete(addedMigrations());
    url()->forceRootUrl('https://panel.example.com');
    url()->forceScheme('https');
});

afterEach(fn () => File::delete(addedMigrations()));

it('says that the token works', function () {
    fakeLakeview();

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('The token works')
        ->doesntExpectOutputToContain(TestCase::TOKEN)
        ->assertSuccessful();
});

it('says what is wrong with the token and how to correct it', function (MockResponse $answer, string $cause, string $fix) {
    fakeLakeview([ListRequest::class => $answer]);

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain($cause)
        ->expectsOutputToContain($fix)
        ->doesntExpectOutputToContain(TestCase::TOKEN)
        ->assertFailed();

    Saloon::assertNotSent(EmbedOriginsRequest::class);
})->with([
    'refused' => [fn () => Lakeview::error(401, 'unauthenticated'), 'Lakeview refused the token.', 'set it as LAKEVIEW_SDK_TOKEN in your .env file'],
    'without two abilities' => [fn () => Lakeview::capabilities(['list_videos', 'show_upload_session']), 'videos:write, uploads:write', 'Settings, then API tokens'],
    'a wrong address' => [fn () => MockResponse::make('Not found', 404), '404', 'LAKEVIEW_SDK_BASE_URL'],
    'Lakeview is down' => [fn () => Lakeview::error(503, 'service_unavailable'), 'service_unavailable', 'again'],
]);

it('says that there is no token, and does not call Lakeview', function () {
    config(['lakeview-sdk.token' => '']);
    fakeLakeview();

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('There is no Lakeview token.')
        ->expectsOutputToContain('LAKEVIEW_SDK_TOKEN')
        ->assertFailed();

    Saloon::assertNothingSent();
});

it('does not print a token that has a line break in it', function () {
    config(['lakeview-sdk.token' => "lkv_secret\ntoken"]);
    fakeLakeview();

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('has a space or a line break in it')
        ->doesntExpectOutputToContain('lkv_secret')
        ->assertFailed();

    Saloon::assertNothingSent();
});

it('adds the migration, and runs only this one after a yes', function () {
    fakeLakeview();
    Schema::drop(TABLE);
    Schema::drop('lessons');

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(RUN_MIGRATION, 'yes')
        ->expectsConfirmation(ALLOW_PANEL, 'no')
        ->assertSuccessful();

    expect(addedMigrations())->toHaveCount(2)
        ->and(Schema::hasColumn(TABLE, 'search_markup'))->toBeTrue()
        ->and(Schema::hasTable('lessons'))->toBeFalse();
});

it('does not change the database after a no, and says how to do it by hand', function () {
    fakeLakeview();
    Schema::drop(TABLE);

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(RUN_MIGRATION, 'no')
        ->expectsOutputToContain('php artisan migrate')
        ->expectsConfirmation(ALLOW_PANEL, 'no')
        ->assertSuccessful();

    expect(Schema::hasTable(TABLE))->toBeFalse();
});

it('adds the migration also when the token does not work', function () {
    fakeLakeview([ListRequest::class => Lakeview::error(401, 'unauthenticated')]);
    Schema::drop(TABLE);

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(RUN_MIGRATION, 'yes')
        ->assertFailed();

    expect(Schema::hasTable(TABLE))->toBeTrue();
});

it('allows the address that it showed, after a yes', function () {
    fakeLakeview();

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(ALLOW_PANEL, 'yes')
        ->expectsOutputToContain('Lakeview now allows https://panel.example.com.')
        ->assertSuccessful();

    Saloon::mockClient()->assertSentCount(1, AddEmbedOriginRequest::class);
    Saloon::assertSent(fn (Request $request): bool => $request instanceof AddEmbedOriginRequest
        && $request->body()->all() === ['origin' => 'https://panel.example.com']);
});

it('does not change Lakeview after a no, and says how to do it by hand', function () {
    fakeLakeview();

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(ALLOW_PANEL, 'no')
        ->expectsOutputToContain('open Settings, then Embed origins in Lakeview, and add https://panel.example.com')
        ->assertSuccessful();

    Saloon::assertNotSent(AddEmbedOriginRequest::class);
});

it('says that the address is already allowed, and asks nothing', function (string $site) {
    url()->forceRootUrl($site);
    fakeLakeview([EmbedOriginsRequest::class => Lakeview::allowedAddresses(['https://other.example.com', 'https://panel.example.com'])]);

    $this->artisan('lakeview-filament:setup')
        ->expectsOutputToContain('Lakeview already allows https://panel.example.com.')
        ->assertSuccessful();

    Saloon::assertNotSent(AddEmbedOriginRequest::class);
})->with(['https://panel.example.com', 'https://Panel.example.com:443/sub']);

it('keeps the port of the address', function () {
    url()->forceScheme(null);
    url()->forceRootUrl('http://localhost:8000');
    fakeLakeview([EmbedOriginsRequest::class => Lakeview::allowedAddresses(['http://localhost:8000'])]);

    $this->artisan('lakeview-filament:setup')
        ->expectsOutputToContain('Lakeview already allows http://localhost:8000.')
        ->assertSuccessful();
});

it('uses the domain of a panel, and leaves a domain for each tenant to the developer', function () {
    Filament::getPanel('admin')->domains(['admin.example.com', '{tenant}.example.com']);
    fakeLakeview();

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(str_replace('panel.', 'admin.', ALLOW_PANEL), 'no')
        ->expectsOutputToContain('https://{tenant}.example.com')
        ->assertSuccessful();
});

it('says what to do when Lakeview refuses to allow the address', function () {
    fakeLakeview([
        EmbedOriginsRequest::class => Lakeview::error(403, 'missing_ability'),
        AddEmbedOriginRequest::class => Lakeview::error(403, 'missing_ability'),
    ]);

    $this->artisan('lakeview-filament:setup')
        ->expectsOutputToContain('could not read')
        ->expectsConfirmation(ALLOW_PANEL, 'yes')
        ->expectsOutputToContain('origins:write')
        ->expectsOutputToContain('Embed origins')
        ->assertFailed();
});

it('adds nothing twice', function () {
    fakeLakeview();
    Schema::drop(TABLE);

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(RUN_MIGRATION, 'no')
        ->expectsConfirmation(ALLOW_PANEL, 'yes');

    fakeLakeview([EmbedOriginsRequest::class => Lakeview::allowedAddresses(['https://panel.example.com'])]);

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(RUN_MIGRATION, 'yes')
        ->assertSuccessful();

    $this->artisan('lakeview-filament:setup')
        ->expectsOutputToContain('The table lakeview_status_copies is in your database.')
        ->assertSuccessful();

    expect(addedMigrations())->toHaveCount(2);
    Saloon::mockClient()->assertSentCount(1, AddEmbedOriginRequest::class);
});

it('does not add the migration when the table is there', function () {
    fakeLakeview();

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])->assertSuccessful();

    expect(addedMigrations())->toBeEmpty();
});

it('adds the Search markup to the table of an earlier version, and keeps its Status Copies', function () {
    fakeLakeview();
    tableOfFirstVersion();
    // The application has the migration of the first version already, and ran it. The package found it when it started.
    [$firstMigration] = array_values(ServiceProvider::pathsToPublish(LakeviewFilamentServiceProvider::class, LakeviewFilamentServiceProvider::MIGRATIONS));
    File::copy(__DIR__.'/../../database/migrations/2026_12_28_000000_create_lakeview_status_copies_table.php', $firstMigration);
    DB::table('migrations')->insert(['migration' => basename($firstMigration, '.php'), 'batch' => 1]);

    $this->artisan('lakeview-filament:setup')
        ->expectsOutputToContain('_add_search_markup_to_lakeview_status_copies_table.php')
        ->expectsConfirmation(UPDATE_TABLE, 'yes')
        ->expectsConfirmation(ALLOW_PANEL, 'no')
        ->assertSuccessful();

    expect(addedMigrations())->toHaveCount(2)
        ->and(basename(addedMigrations()[0]))->toBe(basename($firstMigration))
        ->and(Schema::hasColumns(TABLE, ['width', 'height', 'search_listing', 'search_markup']))->toBeTrue()
        ->and(DB::table(TABLE)->sole())->video_id->toBe('vid-1')->title->toBe('Tying a bowline')->search_listing->toBeNull();
});

it('says how to add the Search markup by hand after a no', function () {
    fakeLakeview();
    tableOfFirstVersion();

    $this->artisan('lakeview-filament:setup')
        ->expectsConfirmation(UPDATE_TABLE, 'no')
        ->expectsOutputToContain('php artisan migrate')
        ->expectsConfirmation(ALLOW_PANEL, 'no')
        ->assertSuccessful();

    expect(Schema::hasColumn(TABLE, 'search_markup'))->toBeFalse();
});

it('only checks and reports without a person at the terminal', function () {
    fakeLakeview();
    Schema::drop(TABLE);

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('The token works')
        ->expectsOutputToContain('php artisan migrate')
        ->expectsOutputToContain('add https://panel.example.com')
        ->assertSuccessful();

    expect(Schema::hasTable(TABLE))->toBeFalse();
    Saloon::assertNotSent(AddEmbedOriginRequest::class);
});

it('says the address of the video sitemap, and the line for robots.txt', function () {
    fakeLakeview();
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('The video sitemap is at this address:')
        ->doesntExpectOutputToContain('lakeview-video-sitemap.xml.')
        ->expectsOutputToContain('Sitemap: https://panel.example.com/lakeview-video-sitemap.xml')
        ->expectsOutputToContain('public/robots.txt')
        ->assertSuccessful();
});

it('says how to add the video sitemap when no records are registered', function () {
    fakeLakeview();

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('There is no video sitemap')
        ->expectsOutputToContain('VideoSitemap::pages()')
        ->doesntExpectOutputToContain('Sitemap: ')
        ->assertSuccessful();
});

it('says the address of the video sitemap also when the token does not work', function () {
    fakeLakeview([ListRequest::class => Lakeview::error(401, 'unauthenticated')]);
    VideoSitemap::pages(Lesson::query(), fn (Lesson $lesson) => url("/lessons/{$lesson->getKey()}"));

    $this->artisan('lakeview-filament:setup', ['--no-interaction' => true])
        ->expectsOutputToContain('Sitemap: https://panel.example.com/lakeview-video-sitemap.xml')
        ->assertFailed();
});
