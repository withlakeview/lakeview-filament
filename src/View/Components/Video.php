<?php

declare(strict_types=1);

namespace Lakeview\Filament\View\Components;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\View\Component;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\VideoLibrary;

/**
 * Lakeview's player for a page that everyone can open, and the Search markup of a listed Video:
 * `<x-lakeview::video :id="$lesson->video_id" />`. It reads the Status Copy, and never waits
 * for Lakeview. Without an ID it prints nothing.
 */
class Video extends Component
{
    /** The page's own query parameter for the time, so that it cannot clash with one of the site. */
    public const string TIME = 'lakeview_t';

    public readonly ?StatusCopy $copy;

    public function __construct(
        private readonly Request $request,
        private readonly VideoLibrary $library,
        public readonly ?string $id = null,
        public readonly ?string $title = null,
    ) {
        $this->copy = $this->shouldRender() ? $library->lastKnownForPage((string) $this->id) : null;
    }

    public function shouldRender(): bool
    {
        return $this->id !== null && $this->id !== '';
    }

    /** The Embed address. It starts the player at the time in the page's address, for a key moment. */
    public function embedUrl(): string
    {
        $url = $this->library->embedUrl((string) $this->id);
        $start = filter_var($this->request->query(self::TIME), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $start === false ? $url : "{$url}?start={$start}";
    }

    /** For example `16 / 9`. */
    public function aspectRatio(): string
    {
        $width = $this->copy?->width;
        $height = $this->copy?->height;

        return $width !== null && $height !== null && $width > 0 && $height > 0 ? "{$width} / {$height}" : '16 / 9';
    }

    /**
     * The `VideoObject` as JSON-LD, with a `Clip` for each key moment, or null when the Video is
     * not listed. The link of a Clip is the address of this page with only the time of the moment.
     * The visitor's own query, such as `utm_source`, stays out, so that each visitor gets the same markup.
     */
    public function jsonLd(): ?string
    {
        $markup = $this->copy?->search_markup;

        if ($markup === null) {
            return null;
        }

        $video = $markup['video_object'];

        foreach ($markup['key_moments'] as $moment) {
            $video['hasPart'][] = [
                '@type' => 'Clip',
                'name' => $moment['name'],
                'startOffset' => $moment['start_offset'],
                'endOffset' => $moment['end_offset'],
                'url' => $this->request->url().'?'.http_build_query([self::TIME => $moment['start_offset']]),
            ];
        }

        // With < and > as \u003C and \u003E, a title with </script> cannot end the script element.
        return json_encode($video, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function render(): View
    {
        return view('lakeview-filament::video');
    }
}
