<?php

declare(strict_types=1);

namespace Lakeview\Filament\Commands;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Lakeview\Filament\LakeviewFilamentServiceProvider;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\LakeviewAccount;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Sdk\LakeviewException;

class SetupCommand extends Command
{
    protected $signature = 'lakeview-filament:setup';

    protected $description = 'Check the Lakeview token, add the migration, and allow the address of your panel in Lakeview';

    public function handle(LakeviewAccount $account): int
    {
        $tokenWorks = $this->checkToken($account);
        $tableWorks = $this->addTable();

        if (! $tokenWorks) {
            $this->components->warn('The address of your panel is not checked, because that needs a token that works.');

            return self::FAILURE;
        }

        return $this->allowPanels($account) && $tableWorks ? self::SUCCESS : self::FAILURE;
    }

    private function checkToken(LakeviewAccount $account): bool
    {
        $token = trim((string) config('lakeview-sdk.token'));

        if ($token === '') {
            return $this->refuseToken('There is no Lakeview token.');
        }

        // Without this check, the HTTP client throws an error that can show the token.
        if (preg_match('/[\s[:cntrl:]]/', $token) === 1) {
            return $this->refuseToken('The Lakeview token has a space or a line break in it.');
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
            if ($this->hasTable()) {
                $this->components->info('The table lakeview_status_copies is in your database.');

                return true;
            }

            $migration = $this->addMigration();

            if (! $this->agrees('Run this migration now? It adds the table lakeview_status_copies to your database.')) {
                $this->components->warn('The table lakeview_status_copies is not in your database yet.');
                $this->line('  To add it, run: php artisan migrate');

                return true;
            }

            // Only this migration: the application can have others that wait.
            $this->call('migrate', ['--path' => $migration, '--realpath' => true]);

            if ($this->hasTable()) {
                return true;
            }

            $this->components->error('The table lakeview_status_copies was not added.');
            $this->line('  To add it, run: php artisan migrate');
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

    /** @return string The path of the migration in the application. It can be there from an earlier run. */
    private function addMigration(): string
    {
        $tag = 'lakeview-filament-migrations';
        $path = (string) Arr::first(ServiceProvider::pathsToPublish(LakeviewFilamentServiceProvider::class, $tag));

        if (! File::exists($path)) {
            $this->callSilently('vendor:publish', ['--tag' => $tag]);
        }

        $this->components->info('The migration is in your application: database/migrations/'.basename($path));

        return $path;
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
