@php
    $videoId = $getVideoId();
    $copy = $videoId === null ? null : $getStatusCopy();
    $isUnfinished = $videoId !== null && ! $copy?->isFinal();
@endphp

{{-- The key gives a cell with another Video, or another kind of status, a new start. --}}
<div
    wire:key="lakeview-video.{{ $getRecordKey() }}.{{ $videoId }}.{{ $isUnfinished ? 'unfinished' : 'final' }}"
    @if ($isUnfinished)
        x-load
        x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('video-column', 'lakeview/filament') }}"
        x-data="lakeviewVideoColumn({
                    videoId: @js($videoId),
                    column: @js($getName()),
                    recordKey: @js((string) $getRecordKey()),
                })"
    @endif
    {{ $getExtraAttributeBag()->class(['lakeview-video-cell']) }}
>
    @include('lakeview-filament::video-cell', ['videoId' => $videoId, 'copy' => $copy])
</div>
