@php
    /** @var ?string $videoId */
    /** @var ?\Lakeview\Filament\Library\StatusCopy $copy */
    [$label, $color] = match (true) {
        $videoId === null => [null, null],
        $copy === null => ['Not checked yet', 'gray'],
        default => match ($copy->status) {
            'ready' => [null, null],
            'pending', 'uploading', 'processing' => ['Processing', 'warning'],
            'failed', 'cancelled' => ['Failed', 'danger'],
            'rejected' => ['Over a limit', 'danger'],
            'archived' => ['Archived', 'gray'],
            \Lakeview\Filament\Library\StatusCopy::MISSING => ['Not in Lakeview', 'danger'],
            default => [\Illuminate\Support\Str::headline($copy->status), 'gray'],
        },
    };
    $posterUrl = $copy?->status === 'ready' ? $copy->poster_url : null;
@endphp

<div class="lakeview-video-cell-poster">
    @if ($posterUrl !== null)
        <img src="{{ $posterUrl }}" alt="" loading="lazy" />
    @else
        <x-filament::icon :icon="$videoId === null ? 'heroicon-o-video-camera-slash' : 'heroicon-o-film'" />
    @endif
</div>
{{-- The cell can be a link, and a link needs a text for a screen reader. --}}
<span class="fi-sr-only">{{ $videoId === null ? 'No video' : ($copy?->title ?? 'Video') }}</span>
@if ($label !== null)
    <x-filament::badge :color="$color">{{ $label }}</x-filament::badge>
@endif
