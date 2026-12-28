<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Illuminate\Database\QueryException;
use Lakeview\Sdk\LakeviewException;
use RuntimeException;

/** A fault that only the developer can repair. The message gives the cause and the fix. */
final class BrokenSetup extends RuntimeException
{
    public static function from(LakeviewException $exception): self
    {
        $cause = $exception->getMessage();

        $message = match (true) {
            $exception->status === 401 && blank(config('lakeview-sdk.token')) => 'There is no Lakeview token. Make one in Lakeview and set it as LAKEVIEW_SDK_TOKEN.',
            $exception->status === 401 => 'Lakeview refused the token. Make a new one in Lakeview and set it as LAKEVIEW_SDK_TOKEN.',
            $exception->kind === 'missing_ability' => "{$cause} Use a token with the abilities videos:read, videos:write, uploads:read and uploads:write.",
            $exception->status === 404 => "{$cause} Check the address of the API in LAKEVIEW_SDK_BASE_URL.",
            default => trim("{$cause} {$exception->remediation}"),
        };

        return new self($message, previous: $exception);
    }

    public static function noTable(QueryException $exception): self
    {
        return new self(
            'The Status Copy of a Video could not be read or written. If its table is missing, run: php artisan vendor:publish --tag=lakeview-filament-migrations && php artisan migrate',
            previous: $exception,
        );
    }
}
