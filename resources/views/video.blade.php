{{-- The public player of `Lakeview\Filament\View\Components\Video`. Its attributes, such as `class`, go on the frame. --}}
<iframe
    {{ $attributes->merge(['style' => "display: block; width: 100%; aspect-ratio: {$aspectRatio()}; border: 0"]) }}
    src="{{ $embedUrl() }}"
    title="{{ $title ?? $copy?->title ?? 'Video player' }}"
    loading="lazy"
    allow="autoplay; fullscreen; picture-in-picture"
    allowfullscreen
></iframe>
@if (($jsonLd = $jsonLd()) !== null)
    <script type="application/ld+json">{!! $jsonLd !!}</script>
@endif
