<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use RuntimeException;
use Throwable;

/** Why a call about a Video does not give what was asked, apart from an error that Lakeview answered. */
final class VideoProblem extends RuntimeException
{
    /** This person cannot make this call: a changed reference, or one of another person. */
    public const string REFUSED = 'refused';

    /** Lakeview does not have the Video yet. The same call can work later. */
    public const string NOT_YET = 'not_yet';

    /** The Upload Session ended without a Video: too old, cancelled or failed. */
    public const string ENDED = 'ended';

    /** Lakeview does not take this file. The message is a text for the editor. */
    public const string NOT_ACCEPTED = 'not_accepted';

    /** The setup is broken: only the developer can repair it. */
    public const string UNAVAILABLE = 'unavailable';

    private function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function notAccepted(string $message, ?Throwable $previous = null): self
    {
        return new self(self::NOT_ACCEPTED, $message, $previous);
    }

    public static function siteRefused(string $site): self
    {
        return new self(self::UNAVAILABLE, "Storage does not allow uploads from {$site}. Ask Lakeview to add this address to the CORS rules of its storage.");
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
