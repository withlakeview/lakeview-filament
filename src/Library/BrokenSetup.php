<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Lakeview\Sdk\LakeviewException;
use RuntimeException;

/** A fault that only the developer can repair. The message gives the cause and the fix. */
final class BrokenSetup extends RuntimeException
{
    /** Null for an error that says nothing about the setup: the same call can work later. */
    public static function tryFrom(LakeviewException $exception): ?self
    {
        return $exception->retryable || $exception->kind === 'transport' ? null : self::from($exception);
    }

    public static function from(LakeviewException $exception): self
    {
        $cause = $exception->getMessage();

        $message = match (true) {
            $exception->status === 401 && blank(config('lakeview-sdk.token')) => 'There is no Lakeview token. Make one in Lakeview and set it as LAKEVIEW_SDK_TOKEN.',
            $exception->status === 401 => 'Lakeview refused the token. Make a new one in Lakeview and set it as LAKEVIEW_SDK_TOKEN.',
            $exception->kind === 'missing_ability' => "{$cause} Use a token with the abilities ".Arr::join(array_keys(LakeviewAccount::ABILITIES), ', ', ' and ').'.',
            $exception->status === 404 => "{$cause} Check the address of the API in LAKEVIEW_SDK_BASE_URL.",
            default => trim("{$cause} {$exception->remediation}"),
        };

        return new self($message, previous: $exception);
    }

    /** @param  string  $fix  The command that adds the table and its columns. */
    public static function noTable(QueryException $exception, string $fix): self
    {
        return new self(
            "The Status Copy of a Video could not be read or written. If its table or a column is missing, run: {$fix}",
            previous: $exception,
        );
    }
}
