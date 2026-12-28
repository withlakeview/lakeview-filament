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

    /**
     * One page of the list of Videos.
     *
     * @param  array<string, array<string, mixed>>  $videos  The attributes of each Video, by ID.
     */
    public static function videos(array $videos, int $lastPage = 1): MockResponse
    {
        $data = array_map(fn (string $id, array $attributes): array => self::documentOf('video', $id, $attributes)['data'], array_keys($videos), $videos);

        return MockResponse::make(['data' => $data, 'meta' => ['last_page' => $lastPage, 'total' => count($videos)]]);
    }

    /** @param  list<string>  $actions  What the token can do. */
    public static function capabilities(array $actions = ['list_videos', 'update_video_metadata', 'show_upload_session', 'start_upload_session']): MockResponse
    {
        return MockResponse::make(['data' => ['id' => '42', 'type' => 'capabilities', 'attributes' => [
            'actions' => array_map(fn (string $name): array => [
                'name' => $name,
                'ability' => 'any',
                'feature' => null,
                'cost_model' => ['meters' => []],
                'operation' => ['method' => 'get', 'path' => '/any'],
            ], $actions),
            'plan' => ['webinars' => false, 'studio' => false],
            'test_account' => null,
        ]]]);
    }

    /** @param  list<string>  $origins */
    public static function allowedAddresses(array $origins = []): MockResponse
    {
        return MockResponse::make(['data' => ['id' => '42', 'type' => 'team-embed-origins', 'attributes' => ['origins' => $origins]]]);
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
        return MockResponse::make(self::documentOf($name, $id, $attributes), $status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function documentOf(string $name, string $id, array $attributes): array
    {
        $document = json_decode((string) file_get_contents(__DIR__.'/documents.json'), true, flags: JSON_THROW_ON_ERROR)[$name];
        $document['data']['id'] = $id;
        $document['data']['attributes'] = [...$document['data']['attributes'], ...$attributes];

        return $document;
    }
}
