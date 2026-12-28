<?php

declare(strict_types=1);

namespace Lakeview\Filament\Tables;

use Filament\Support\Components\Attributes\Exposed;
use Filament\Tables\Columns\Column;
use Illuminate\Support\Collection;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\VideoLibrary;
use Livewire\Attributes\Renderless;

class LakeviewVideoColumn extends Column
{
    protected string $view = 'lakeview-filament::video-column';

    /** The records of the page that `$copies` belongs to. */
    private ?object $readRecords = null;

    /** @var array<string, StatusCopy> */
    private array $copies = [];

    public function getVideoId(): ?string
    {
        $videoId = $this->getState();

        return is_string($videoId) && $videoId !== '' ? $videoId : null;
    }

    /** Null when Lakeview was never asked, for example after an import. */
    public function getStatusCopy(): ?StatusCopy
    {
        $records = $this->getLivewire()->getTableRecords();

        // One query for the whole page, and not one for each row.
        if ($this->readRecords !== $records) {
            $this->copies = app(VideoLibrary::class)->lastKnownOf($this->getVideoIdsOnPage());
            $this->readRecords = $records;
        }

        return $this->copies[$this->getVideoId() ?? ''] ?? null;
    }

    /**
     * The page calls this once after the table shows. It takes no ID from the browser, so a
     * person gets the status only of the Videos on the page.
     *
     * @return list<array{id: string, html: string}> The new content of the cells of each checked Video.
     */
    #[Exposed]
    #[Renderless]
    public function checkVideos(): array
    {
        return array_map(
            static fn (StatusCopy $copy): array => [
                'id' => $copy->video_id,
                'html' => view('lakeview-filament::video-cell', ['videoId' => $copy->video_id, 'copy' => $copy])->render(),
            ],
            app(VideoLibrary::class)->checkUnfinished($this->getVideoIdsOnPage()),
        );
    }

    /** @return list<string> */
    private function getVideoIdsOnPage(): array
    {
        $column = clone $this;
        $records = $this->getLivewire()->getTableRecords();
        $videoIds = [];

        foreach ($records instanceof Collection ? $records->all() : $records->items() as $record) {
            // Filament can keep the state of the cell that it draws at this moment.
            $column->record($record)->clearCachedState();
            $videoIds[] = $column->getVideoId();
        }

        return array_values(array_unique(array_filter($videoIds, is_string(...))));
    }
}
