<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests\Support;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/** Lakeview and its storage for the browser tests: see `stand-in.mjs`. */
final class StandIn
{
    /** @var ?resource */
    private static $process = null;

    /** @var array<int, resource> Open for as long as the stand-in must run. */
    private static array $pipes = [];

    private static string $address = '';

    private function __construct(public readonly string $url) {}

    /** @param  array<string, mixed>  $settings  See `defaults` in `stand-in.mjs`. */
    public static function start(array $settings = []): self
    {
        if (self::$process === null) {
            $process = proc_open(
                ['node', __DIR__.'/stand-in.mjs'],
                [['pipe', 'r'], ['pipe', 'w'], STDERR],
                self::$pipes,
            );
            self::$process = $process ?: throw new RuntimeException('The stand-in did not start.');
            self::$address = trim((string) fgets(self::$pipes[1]));
        }

        $standIn = new self(self::$address);
        $standIn->http()->post('/_stand-in', (object) $settings)->throw();

        return $standIn;
    }

    /** @return list<string> For example `POST /uploads/:id/finalize`. */
    public function calls(): array
    {
        return $this->report()['calls'];
    }

    /** @return list<array{number: int, size: int, authorization: ?string}> */
    public function parts(): array
    {
        return $this->report()['parts'];
    }

    /** @return list<string> */
    public function videoIds(): array
    {
        return $this->report()['videos'];
    }

    /** @return array{calls: list<string>, parts: list<array{number: int, size: int, authorization: ?string}>, videos: list<string>} */
    private function report(): array
    {
        return $this->http()->get('/_stand-in')->throw()->json();
    }

    private function http(): PendingRequest
    {
        return (new Factory)->baseUrl($this->url);
    }
}
