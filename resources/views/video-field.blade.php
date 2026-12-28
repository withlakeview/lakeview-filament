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
                    uploadMarkPath: @js($getUploadMarkPath()),
                })"
        wire:ignore
        wire:key="{{ $getLivewireKey() }}.lakeview-video.{{ $isDisabled ? 'disabled' : 'enabled' }}"
        @unless ($isDisabled)
            x-on:dragover.prevent="isDraggedOver = true"
            x-on:dragleave="isDraggedOver = $root.contains($event.relatedTarget)"
            x-on:drop.prevent="send($event.dataTransfer.files[0])"
            x-bind:class="{ 'is-dragged-over': isDraggedOver }"
        @endunless
        {{ $getExtraAttributeBag()->class(['lakeview-video']) }}
    >
        <div class="lakeview-video-row">
            <div class="lakeview-video-poster">
                <template x-if="row === 'attached'">
                    <img x-bind:src="posterUrl" alt="" />
                </template>
                <div class="lakeview-video-spinner" x-cloak x-show="row === 'preparing'">
                    <x-filament::loading-indicator />
                </div>
                <div x-show="! ['attached', 'preparing'].includes(row)">
                    <x-filament::icon icon="heroicon-o-film" />
                </div>
            </div>

            <div x-cloak>
                <div role="status">
                    <div
                        class="lakeview-video-title"
                        x-bind:class="{ 'is-error': isProblem, 'is-one-line': row === 'uploading' }"
                        x-text="texts.title"
                    ></div>
                    <div class="lakeview-video-line" x-show="texts.line" x-text="texts.line"></div>
                </div>

                <div class="lakeview-video-progress" x-show="row === 'uploading'">
                    <div
                        class="lakeview-video-bar"
                        role="progressbar"
                        aria-label="Upload"
                        x-bind:aria-valuenow="percent"
                    >
                        <div x-bind:style="{ width: `${percent}%` }"></div>
                    </div>
                    <div class="lakeview-video-line" x-text="progress"></div>
                </div>

                <button
                    type="button"
                    class="lakeview-video-link"
                    x-show="row === 'attached'"
                    x-on:click="isPlaying = ! isPlaying"
                    x-text="isPlaying ? 'close player' : 'play'"
                ></button>
            </div>

            @unless ($isDisabled)
                <div class="lakeview-video-buttons" x-cloak>
                    <input
                        type="file"
                        id="{{ $getId() }}"
                        accept="video/*,.mkv,.ts"
                        hidden
                        x-ref="file"
                        x-on:change="send($event.target.files[0]); $event.target.value = ''"
                    />

                    <x-filament::button
                        size="sm"
                        x-show="['empty', 'refused'].includes(row)"
                        x-on:click="$refs.file.click()"
                    >
                        Upload
                    </x-filament::button>

                    <x-filament::button size="sm" x-show="row === 'stopped'" x-on:click="run()">
                        Try again
                    </x-filament::button>

                    {{-- Filament turns its buttons off during each Livewire call. This target is no call, so Cancel always works. --}}
                    <x-filament::button
                        size="sm"
                        color="gray"
                        wire:target="none"
                        x-show="canCancel"
                        x-bind:disabled="row === 'uploading' && isFinishing"
                        x-on:click="cancel()"
                    >
                        Cancel
                    </x-filament::button>
                </div>
            @endunless
        </div>

        <template x-if="isProblem && problem.cause">
            <div class="lakeview-video-under" x-text="problem.cause"></div>
        </template>

        <template x-if="row === 'attached' && isPlaying">
            <div class="lakeview-video-under">
                <iframe
                    x-bind:src="embedUrl"
                    title="Video player"
                    allow="autoplay; fullscreen; picture-in-picture"
                ></iframe>
            </div>
        </template>
    </div>
</x-dynamic-component>
