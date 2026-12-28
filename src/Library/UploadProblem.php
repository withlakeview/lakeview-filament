<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use RuntimeException;
use Throwable;

/** Why an upload cannot go on, apart from an error that Lakeview answered. */
final class UploadProblem extends RuntimeException
{
    /** This person cannot make this call: a changed reference, or one of another person. */
    public const string REFUSED = 'refused';

    /** Lakeview does not have the Video yet. The same call can work later. */
    public const string NOT_YET = 'not_yet';

    /** The Upload Session ended without a Video: too old, cancelled or failed. */
    public const string ENDED = 'ended';

    private function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function refused(string $message, ?Throwable $previous = null): self
    {
        return new self(self::REFUSED, $message, $previous);
    }

    public static function notYet(string $message, ?Throwable $previous = null): self
    {
        return new self(self::NOT_YET, $message, $previous);
    }

    public static function ended(string $status, ?Throwable $previous = null): self
    {
        return new self(self::ENDED, "The Upload Session ended without a Video ({$status}).", $previous);
    }
}
