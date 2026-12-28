# Lakeview for Filament

A form field for Filament that sends a video file to [Lakeview](https://withlakeview.com) and keeps its Video ID on your record, and a table column that shows its poster and status.

This package is in development and is not published yet.

## Setup

```sh
php artisan lakeview-filament:setup
```

The command checks your token (`LAKEVIEW_SDK_TOKEN`) and adds the migration of this package to your application. It asks before it runs the migration, and before it allows the address of your panel in Lakeview, so that the player works there. With `--no-interaction` it asks nothing: it checks, reports, and adds only the migration file. You can run it again at any time.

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
| `composer test -- tests/Browser` | Runs the tests in a real browser. `tests/Support/stand-in.mjs` answers for Lakeview and its storage. |
| `composer check` | Checks the format and the types, and checks that `dist` is up to date. |
| `composer format` | Formats the PHP, the JavaScript and the CSS. |
| `npm run build` | Builds `dist` from `resources/js` and `resources/css`. Commit the result. |

No test calls a real Lakeview.

In a browser test, wait for an element with `assertPresent()` before you read its attributes: `assertAttribute()` waits without an end for an element that is not there. Playwright stays on 1.65, because the browser plugin of Pest cannot start 1.66.

### The demo panel

```sh
cp workbench/.env.example workbench/.env    # then set LAKEVIEW_SDK_TOKEN
composer demo:build
composer demo -- --port=8000
```

Open `/admin` on the address that it prints. Sign in as `editor@example.com`, or as `viewer@example.com` to see what a person who can only view gets. The password is `password`.

The demo uses the local Lakeview at `https://lakeview.example`, never the production one: see `testbench.yaml`. The player works only on a site that your Team in Lakeview allows, for example `http://localhost:8000`.

`composer demo:build` empties the demo's database. Run it again after `composer install` or `composer update`, because they remove that database.
