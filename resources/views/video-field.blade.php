@php
    $isDisabled = $isDisabled();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-load
        x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('video-field', 'lakeview/filament') }}"
        x-data="lakeviewVideo({
                    state: $wire.$entangle(@js($getStatePath())),
                    playerUrl: @js(rtrim((string) config('lakeview-filament.player_url'), '/')),
                })"
        wire:ignore
        wire:key="{{ $getLivewireKey() }}.lakeview-video.{{ $isDisabled ? 'disabled' : 'enabled' }}"
        @unless ($isDisabled)
            x-on:dragover.prevent
            x-on:drop.prevent="send($event.dataTransfer.files[0])"
        @endunless
        {{ $getExtraAttributeBag() }}
    >
        @unless ($isDisabled)
            <input
                type="file"
                id="{{ $getId() }}"
                accept="video/*,.mkv,.ts"
                x-bind:disabled="phase === 'uploading'"
                x-on:change="send($event.target.files[0]); $event.target.value = ''"
            />
        @endunless

        <p role="status">
            <span x-cloak x-show="phase === 'uploading'">Uploading video...</span>
            <span x-cloak x-show="phase === 'preparing'">Lakeview is preparing your video. You can save now.</span>
            <span x-cloak x-show="phase === 'failed'" x-text="error"></span>
        </p>

        <template x-if="state">
            <div>
                <img x-bind:src="posterUrl" alt="" width="128" height="72" />
                <button type="button" x-on:click="isPlaying = ! isPlaying" x-text="isPlaying ? 'close player' : 'play'"></button>

                <template x-if="isPlaying">
                    <iframe
                        x-bind:src="embedUrl"
                        title="Video player"
                        width="640"
                        height="360"
                        allow="autoplay; fullscreen; picture-in-picture"
                    ></iframe>
                </template>
            </div>
        </template>
    </div>
</x-dynamic-component>
