<?php

declare(strict_types=1);

namespace Lakeview\Filament\Forms;

use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;

use function Livewire\store;

/**
 * What the server must remember of a page between two requests, and the browser must not change.
 * Livewire sends its memo with a checksum, and refuses a page whose memo was changed.
 */
final class PageNotes
{
    private const string KEY = 'lakeviewVideo';

    /** For the service provider. */
    public static function register(): void
    {
        Livewire::listen('hydrate', static function (Component $page, array $memo): void {
            store($page)->set(self::KEY, $memo[self::KEY] ?? []);
        });

        Livewire::listen('dehydrate', static function (Component $page, ComponentContext $context): void {
            $notes = store($page)->get(self::KEY, []);

            if ($notes !== []) {
                $context->addMemo(self::KEY, $notes);
            }
        });
    }

    public static function get(Component $page, string $name): mixed
    {
        return store($page)->get(self::KEY, [])[$name] ?? null;
    }

    public static function set(Component $page, string $name, mixed $value): void
    {
        store($page)->set(self::KEY, [...store($page)->get(self::KEY, []), $name => $value]);
    }
}
