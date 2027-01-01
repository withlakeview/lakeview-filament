<?php

declare(strict_types=1);

namespace Lakeview\Filament\Sitemap;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\LazyCollection;

/**
 * One call of `VideoSitemap::pages()`: a kind of record, and how to get the Sitemap Page of each.
 * The records go by their key, and not by the order of the query, so that the numbered files of
 * a large sitemap can each read only their own records.
 *
 * @internal
 *
 * @template TModel of Model
 */
final readonly class RegisteredPages
{
    /** How many records one query reads. */
    private const int RECORDS_AT_ONCE = 500;

    /**
     * @param  Builder<TModel>  $records  The records that have a public page.
     * @param  Closure(TModel): string  $address  The address of the page of a record.
     * @param  string  $video  The attribute with the ID of the Attached Video.
     */
    public function __construct(
        private Builder $records,
        private Closure $address,
        private string $video,
    ) {}

    public function count(): int
    {
        return $this->byKey()->count();
    }

    /**
     * The key of the first record of each file, when a file holds this many records.
     *
     * @return list<int|string>
     */
    public function fileStarts(int $recordsPerFile): array
    {
        $starts = [];

        for ($start = $this->keyAfter(null, 0); $start !== null; $start = $this->keyAfter($start, $recordsPerFile)) {
            $starts[] = $start;
        }

        return $starts;
    }

    /**
     * The Sitemap Pages of the records from the key `$from` and before the key `$to`. A record
     * with an empty Video ID has none.
     *
     * @param  int|string|null  $from  Null for the first record.
     * @param  int|string|null  $to  Null for no end.
     * @param  int  $most  How many records to read at most.
     * @return LazyCollection<int, SitemapPage>
     */
    public function pages(int|string|null $from, int|string|null $to, int $most): LazyCollection
    {
        $model = $this->records->getModel();
        $key = $model->getQualifiedKeyName();
        $records = $this->byKey()->limit($most);

        if ($from !== null) {
            $records->where($key, '>=', $from);
        }

        if ($to !== null) {
            $records->where($key, '<', $to);
        }

        return LazyCollection::make(function () use ($records, $key, $model) {
            foreach ($records->lazyById(self::RECORDS_AT_ONCE, $key, $model->getKeyName()) as $record) {
                $videoId = $record->getAttribute($this->video);

                if (is_string($videoId) && $videoId !== '') {
                    yield new SitemapPage(URL::to(($this->address)($record)), $videoId);
                }
            }
        });
    }

    /** What makes the numbered files of this kind of record: its query and the attribute of its Video. */
    public function signature(): string
    {
        return $this->records->toRawSql()."\n".$this->video;
    }

    /**
     * The key of the record that is `$skip` records after the key `$from`, or the first key.
     * The database skips at most one file of records from a key that it finds in its index.
     */
    private function keyAfter(int|string|null $from, int $skip): int|string|null
    {
        $key = $this->records->getModel()->getQualifiedKeyName();
        $records = $this->byKey()->orderBy($key)->offset($skip);

        if ($from !== null) {
            $records->where($key, '>=', $from);
        }

        $found = $records->toBase()->value($key);

        return is_int($found) || is_string($found) ? $found : null;
    }

    /** @return Builder<TModel> */
    private function byKey(): Builder
    {
        return (clone $this->records)->reorder();
    }
}
