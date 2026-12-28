<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tests\Support;

use Saloon\Http\Faking\MockResponse;

/** Lakeview's answers for `Saloon::fake()`. */
final class Lakeview
{
    /** @param  array<string, mixed>  $attributes */
    public static function session(array $attributes = [], int $status = 200): MockResponse
    {
        return self::document('session', 'u-1', $attributes, $status);
    }

    /**
     * What Lakeview answers to start and resume: the parts that storage has, and an address for each other part.
     *
     * @param  list<int>  $stored
     */
    public static function sessionWithParts(int $total, array $stored = [], int $status = 200): MockResponse
    {
        $missing = array_values(array_diff(range(1, $total), $stored));

        return self::session([
            'total_parts' => $total,
            'completed_parts' => array_map(fn (int $number): array => ['part_number' => $number, 'etag' => "\"etag-{$number}\""], $stored),
            'presigned_urls' => array_map(fn (int $number): array => ['part_number' => $number, 'url' => "https://storage.example.test/{$number}"], $missing),
        ], $status);
    }

    /** @param  array<string, mixed>  $attributes */
    public static function video(string $id = 'vid-1', array $attributes = [], int $status = 200): MockResponse
    {
        return self::document('video', $id, $attributes, $status);
    }

    public static function error(int $status, string $code, ?string $detail = null): MockResponse
    {
        return MockResponse::make(['errors' => [[
            'status' => (string) $status,
            'code' => $code,
            'title' => $code,
            'detail' => $detail ?? $code,
            'meta' => ['retryable' => $status === 429 || $status >= 500],
        ]]], $status);
    }

    /** @param  array<string, mixed>  $attributes */
    private static function document(string $name, string $id, array $attributes, int $status): MockResponse
    {
        $document = json_decode((string) file_get_contents(__DIR__.'/documents.json'), true, flags: JSON_THROW_ON_ERROR)[$name];
        $document['data']['id'] = $id;
        $document['data']['attributes'] = [...$document['data']['attributes'], ...$attributes];

        return MockResponse::make($document, $status);
    }
}
