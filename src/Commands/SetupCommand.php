<?php

declare(strict_types=1);

namespace Lakeview\Filament\Commands;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lakeview\Filament\LakeviewFilamentServiceProvider;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\LakeviewAccount;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Sitemap\VideoSitemap;
use Lakeview\Sdk\LakeviewException;

class SetupCommand extends Command
{
    protected $signature = 'lakeview-filament:setup';

    protected $description = 'Check the Lakeview token, add the migration, and allow the address of your panel in Lakeview';

    public function handle(LakeviewAccount $account, VideoSitemap $sitemap): int
    {
        $tokenWorks = $this->checkToken($account);
        $tableWorks = $this->addTable();

        if (! $tokenWorks) {
            $this->components->warn('The address of your panel is not checked, because that needs a token that works.');
        }

        $panelsWork = $tokenWorks && $this->allowPanels($account);
        $this->describeSitemap($sitemap);

        return $tokenWorks && $panelsWork && $tableWorks ? self::SUCCESS : self::FAILURE;
    }

    /** The package does not write `robots.txt`: a Laravel application keeps it as a file of its own. */
    private function describeSitemap(VideoSitemap $sitemap): void
    {
        if (! $sitemap->hasPages()) {
            $this->components->warn('There is no video sitemap, because no records are registered for it.');
            $this->line('  To make one, call VideoSitemap::pages() in a service provider for each kind of record');
            $this->line('  that shows a Video on a public page. The README of lakeview/filament shows how.');

            return;
        }

        $address = route(VideoSitemap::ROUTE);
        // On a line of its own, so that no full stop follows the address.
        $this->components->info('The video sitemap is at this address:');
        $this->line("  {$address}");
        $this->line('  So that search engines find it, add this line to public/robots.txt:');
        $this->line("  Sitemap: {$address}");
    }

    private function checkToken(LakeviewAccount $account): bool
    {
        if (blank(config('lakeview-sdk.token'))) {
            return $this->refuseToken('There is no Lakeview token.');
        }

        try {
            $missing = $account->missingAbilities();
        } catch (LakeviewException $exception) {
            if ($exception->status === 401) {
                return $this->refuseToken('Lakeview refused the token.');
            }

            $this->components->error(BrokenSetup::from($exception)->getMessage());
            $this->line('  The token is not checked. When this is repaired, run this command again.');

            return false;
        }

        if ($missing !== []) {
            return $this->refuseToken('The Lakeview token does not have these abilities: '.implode(', ', $missing).'.');
        }

        $this->components->info('The token works, and has the abilities that the package needs.');

        return true;
    }

    private function refuseToken(string $cause): bool
    {
        $this->components->error($cause);
        $this->line('  Open Settings, then API tokens in Lakeview, and make a token with the scope mcp or full.');
        $this->line('  Then set it as LAKEVIEW_SDK_TOKEN in your .env file, and run this command again.');

        return false;
    }

    private function addTable(): bool
    {
        try {
            if ($this->hasSearchMarkup()) {
                $this->components->info('The table lakeview_status_copies is in your database.');

                return true;
            }

            $isUpdate = $this->hasTable();
            $question = $isUpdate
                ? 'Run the migrations that your database does not have yet? They update the table lakeview_status_copies.'
                : 'Run this migration now? It adds the table lakeview_status_copies to your database.';
            $change = $isUpdate ? 'update the table lakeview_status_copies' : 'add the table lakeview_status_copies to your database';
            $migrations = $this->addMigrations();

            foreach ($migrations as $migration) {
                $this->components->info('The migration is in your application: database/migrations/'.basename($migration));
            }

            if (! $this->agrees($question)) {
                $this->components->warn("This command did not {$change}.");
                $this->line('  To do it, run: php artisan migrate');

                return true;
            }

            // Only the migrations of the package: the application can have others that wait.
            // A migration that the database has from an earlier version does not run again.
            $this->call('migrate', ['--path' => $migrations, '--realpath' => true]);

            if ($this->hasSearchMarkup()) {
                return true;
            }

            $this->components->error("This command could not {$change}.");
            $this->line('  To do it, run: php artisan migrate');
        } catch (QueryException $exception) {
            $this->components->error("The database gave an error: {$exception->getMessage()}");
            $this->line('  Repair this, and run this command again.');
        }

        return false;
    }

    /** Without a person at the terminal, the answer is no. */
    private function agrees(string $question): bool
    {
        return $this->input->isInteractive() && $this->confirm($question);
    }

    /** @phpstan-impure The migration changes the answer. */
    private function hasTable(): bool
    {
        return Schema::hasTable((new StatusCopy)->getTable());
    }

    /** @phpstan-impure The migration changes the answer. The newest migration adds this column. */
    private function hasSearchMarkup(): bool
    {
        return Schema::hasColumn((new StatusCopy)->getTable(), 'search_markup');
    }

    /**
     * Publishes the migrations that the application does not have yet. A migration that is there
     * from an earlier version or an earlier run keeps its name.
     *
     * @return list<string> The paths of all migrations of the package in the application, oldest first.
     */
    private function addMigrations(): array
    {
        $paths = array_values(ServiceProvider::pathsToPublish(LakeviewFilamentServiceProvider::class, LakeviewFilamentServiceProvider::MIGRATIONS));

        if (array_filter($paths, static fn (string $path): bool => ! File::exists($path)) !== []) {
            $this->callSilently('vendor:publish', ['--tag' => LakeviewFilamentServiceProvider::MIGRATIONS]);
        }

        return $paths;
    }

    private function allowPanels(LakeviewAccount $account): bool
    {
        try {
            $allowed = $account->allowedAddresses();
        } catch (LakeviewException $exception) {
            $this->components->warn("This command could not read which addresses Lakeview allows. {$exception->getMessage()}");
            $allowed = [];
        }

        $isDone = true;

        foreach ($this->panelAddresses() as $address) {
            if (in_array($address, $allowed, true)) {
                $this->components->info("Lakeview already allows {$address}.");
            } else {
                $isDone = $this->allowPanel($account, $address) && $isDone;
            }
        }

        return $isDone;
    }

    /** @return bool False when Lakeview refused. A "no" is not a fault. */
    private function allowPanel(LakeviewAccount $account, string $address): bool
    {
        if (str_contains($address, '{')) {
            $this->components->warn("The player works only on an address that Lakeview allows, and {$address} stands for many.");
            $this->line('  For each one, open Settings, then Embed origins in Lakeview, and add the full address.');

            return true;
        }

        $byHand = "  To allow it by hand, open Settings, then Embed origins in Lakeview, and add {$address}";

        if (! $this->agrees("Allow {$address} in Lakeview? The player then works on this site for all Videos of your Team.")) {
            $this->components->warn("The player works in your panel only when Lakeview allows its address. This command did not allow {$address}.");
            $this->line($byHand);
            $this->line('  If this is not the address of your panel, correct APP_URL and run this command again.');

            return true;
        }

        try {
            $account->allowAddress($address);
        } catch (LakeviewException $exception) {
            $this->components->error("Lakeview did not allow {$address}. {$exception->getMessage()}");

            if ($exception->status === 403) {
                $this->line('  This needs a token with the ability origins:write, made by an owner or an admin of the Team.');
            }

            $this->line($byHand);

            return false;
        }

        $this->components->info("Lakeview now allows {$address}.");

        return true;
    }

    /** @return list<string> In the form that Lakeview keeps: small letters, and a port only when it is not the usual one. */
    private function panelAddresses(): array
    {
        $site = parse_url(strtolower(url('/')));
        $scheme = $site['scheme'] ?? 'https';
        $port = $site['port'] ?? null;
        $end = $port === null || $port === ['http' => 80, 'https' => 443][$scheme] ? '' : ":{$port}";

        return array_values(collect(Filament::getPanels())
            ->flatMap(fn (Panel $panel): array => $panel->getDomains() ?: [$site['host'] ?? 'localhost'])
            ->map(fn (string $domain): string => $scheme.'://'.strtolower($domain).$end)
            ->unique()
            ->all());
    }
}
