@php
    $isEditable = $canChange();
    $chooserId = $isEditable && $hasChooser() ? "{$getLivewireKey()}.lakeview-chooser" : null;
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-load
        x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('video-field', 'lakeview/filament') }}"
        x-data="lakeviewVideo({
                    state: $wire.$entangle(@js($getStatePath())),
                    video: @js($getLastKnownVideo()),
                    canChange: @js($isEditable),
                    chooserId: @js($chooserId),
                    playerUrl: @js(rtrim((string) config('lakeview-filament.player_url'), '/')),
                    uploadMarkPath: @js($getUploadMarkPath()),
                    uploadKey: @js($getUnfinishedUploadKey()),
                })"
        x-on:lakeview-video-renamed.window="rename($event.detail)"
        {{-- Filament says this after "Create & create another", when it emptied the form. --}}
        x-on:reset-schema-component-state.window="
            $event.detail.livewireId === $wire.id
            && $event.detail.schemaKey === @js($field->getRootContainer()->getKey())
            && leaveUpload()
        "
        wire:ignore
        wire:key="{{ $getLivewireKey() }}.lakeview-video.{{ $isEditable ? 'enabled' : 'disabled' }}"
        @if ($isEditable)
            x-on:dragover.prevent="isDraggedOver = true"
            x-on:dragleave="isDraggedOver = $root.contains($event.relatedTarget)"
            x-on:drop.prevent="send($event.dataTransfer.files[0])"
            x-bind:class="{ 'is-dragged-over': isDraggedOver }"
        @endif
        {{ $getExtraAttributeBag()->class(['lakeview-video']) }}
    >
        <div class="lakeview-video-row">
            <div class="lakeview-video-poster">
                {{-- The keyboard and a screen reader use the button with a text, next to the poster. --}}
                <template x-if="row === 'ready' && video.posterUrl">
                    <button type="button" tabindex="-1" aria-hidden="true" x-on:click="isPlaying = ! isPlaying">
                        <img x-bind:src="video.posterUrl" alt="" />
                        <x-filament::icon icon="heroicon-s-play" />
                    </button>
                </template>
                <div class="lakeview-video-spinner" x-cloak x-show="row === 'preparing'">
                    <x-filament::loading-indicator />
                </div>
                <div x-show="row !== 'preparing' && ! (row === 'ready' && video.posterUrl)">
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

                <div class="lakeview-video-line" x-show="row === 'ready'">
                    <span x-show="video.length" x-text="`${video.length}, `"></span><button
                        type="button"
                        class="lakeview-video-link"
                        x-bind:aria-expanded="isPlaying"
                        x-on:click="isPlaying = ! isPlaying"
                        x-text="isPlaying ? 'close player' : 'play'"
                    ></button>
                </div>
            </div>

            @if ($isEditable)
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

                    @if ($chooserId)
                        <x-filament::button
                            size="sm"
                            color="gray"
                            wire:target="none"
                            x-show="canChoose"
                            x-on:click="openChooser()"
                        >
                            Choose from Lakeview
                        </x-filament::button>
                    @endif

                    <x-filament::button size="sm" x-show="row === 'stopped'" x-on:click="run()">
                        Try again
                    </x-filament::button>

                    {{-- Filament turns its buttons off during each Livewire call. The target "none" is no call, so these buttons always work. --}}
                    <x-filament::button
                        size="sm"
                        wire:target="none"
                        x-show="isUnfinished"
                        x-on:click="$refs.file.click()"
                    >
                        Resume
                    </x-filament::button>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        wire:target="none"
                        x-show="isUnfinished"
                        x-on:click="cancel()"
                    >
                        Discard
                    </x-filament::button>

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

                    @if ($chooserId)
                        <x-filament::dropdown teleport placement="bottom-end" x-show="canReplace">
                            <x-slot name="trigger">
                                <x-filament::button size="sm" color="gray" wire:target="none">
                                    Replace
                                </x-filament::button>
                            </x-slot>

                            <x-filament::dropdown.list>
                                <x-filament::dropdown.list.item x-on:click="close(); $refs.file.click()">
                                    Upload a file
                                </x-filament::dropdown.list.item>
                                <x-filament::dropdown.list.item x-on:click="close(); openChooser()">
                                    Choose from Lakeview
                                </x-filament::dropdown.list.item>
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    @else
                        <x-filament::button
                            size="sm"
                            color="gray"
                            wire:target="none"
                            x-show="canReplace"
                            x-on:click="$refs.file.click()"
                        >
                            Replace
                        </x-filament::button>
                    @endif

                    <x-filament::button
                        size="sm"
                        color="danger"
                        outlined
                        wire:target="none"
                        x-show="canReplace"
                        x-on:click="detach()"
                    >
                        Remove
                    </x-filament::button>
                </div>
            @endif
        </div>

        <template x-if="isProblem && problem.cause">
            <div class="lakeview-video-under lakeview-video-cause" x-text="problem.cause"></div>
        </template>

        <template x-if="row === 'ready' && isPlaying">
            <div class="lakeview-video-under">
                <iframe
                    x-bind:src="embedUrl"
                    title="Video player"
                    allow="autoplay; fullscreen; picture-in-picture"
                ></iframe>
            </div>
        </template>

        @if ($chooserId)
            {{-- In the body, so that Enter in the search does not save the form. --}}
            <x-filament::modal :id="$chooserId" teleport="body" width="3xl" heading="Choose from Lakeview">
                <div class="lakeview-video-chooser">
                    <x-filament::input.wrapper>
                        <x-filament::input
                            type="search"
                            placeholder="Search titles"
                            aria-label="Search titles"
                            maxlength="255"
                            x-model="chooser.search"
                            x-on:input.debounce.300ms="chooser.load(1)"
                        />
                    </x-filament::input.wrapper>

                    <div
                        class="lakeview-video-cards"
                        x-show="chooser.videos.length"
                        x-bind:aria-busy="chooser.isLoading"
                    >
                        <template x-for="choice in chooser.videos" x-bind:key="choice.id">
                            <button type="button" x-bind:disabled="chooser.isChoosing" x-on:click="chooser.choose(choice)">
                                <span class="lakeview-video-card-poster">
                                    <template x-if="choice.posterUrl">
                                        <img x-bind:src="choice.posterUrl" alt="" loading="lazy" />
                                    </template>
                                    <template x-if="! choice.posterUrl">
                                        <x-filament::icon icon="heroicon-o-film" />
                                    </template>
                                </span>
                                <span class="lakeview-video-title" x-text="choice.title"></span>
                                <span class="lakeview-video-line" x-text="choice.length"></span>
                            </button>
                        </template>
                    </div>

                    <div class="lakeview-video-spinner" x-show="chooser.isLoading">
                        <x-filament::loading-indicator />
                    </div>

                    <div class="lakeview-video-notice" role="status" x-show="chooser.emptyText" x-text="chooser.emptyText"></div>

                    <div class="lakeview-video-notice is-problem" role="alert" x-show="chooser.problem">
                        <div x-text="chooser.problem?.text"></div>
                        <div class="lakeview-video-cause" x-show="chooser.problem?.cause" x-text="chooser.problem?.cause"></div>
                        <x-filament::button
                            size="sm"
                            color="gray"
                            wire:target="none"
                            x-show="chooser.problem?.canTryAgain"
                            x-on:click="chooser.load(chooser.page)"
                        >
                            Try again
                        </x-filament::button>
                    </div>

                    <x-filament::button
                        size="sm"
                        color="gray"
                        wire:target="none"
                        x-show="chooser.hasMore && ! chooser.isLoading"
                        x-on:click="chooser.load(chooser.page + 1)"
                    >
                        Show more
                    </x-filament::button>
                </div>
            </x-filament::modal>
        @endif
    </div>
</x-dynamic-component>
