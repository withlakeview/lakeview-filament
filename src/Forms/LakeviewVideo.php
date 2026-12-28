<?php

declare(strict_types=1);

namespace Lakeview\Filament\Forms;

use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\UploadProblem;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Sdk\LakeviewException;
use Livewire\Attributes\Renderless;
use Throwable;

class LakeviewVideo extends Field
{
    private const string UNAVAILABLE = "Video uploads aren't available right now.";

    protected string $view = 'lakeview-filament::video-field';

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule(static fn (LakeviewVideo $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            $error = $component->findSaveError($value);

            if ($error !== null) {
                $fail($error);
            }
        });
    }

    /**
     * The browser gets one of these answers, or null when Filament does not find the field:
     *
     * - `['ok' => true, ...]`
     * - `['ok' => false, 'reason' => ...]`, with one of the reasons of `UploadProblem`. Two of
     *   them have a `message` for the editor: `not_accepted` and `unavailable`. In debug mode,
     *   `unavailable` also has its `cause`.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function startUpload(mixed $name = null, mixed $size = null): array
    {
        return $this->answer(static function (VideoLibrary $library, string $owner) use ($name, $size): array {
            if (! is_string($name) || $name === '' || ! is_int($size)) {
                throw UploadProblem::refused('The browser sent no file name or no size.');
            }

            return $library->startUpload($name, $size, $owner);
        });
    }

    /** @return array<string, mixed> */
    #[Exposed]
    #[Renderless]
    public function resumeUpload(mixed $reference = null): array
    {
        return $this->answer(static fn (VideoLibrary $library, string $owner): array => $library->resumeUpload(is_string($reference) ? $reference : '', $owner));
    }

    /** @return array<string, mixed> */
    #[Exposed]
    #[Renderless]
    public function cancelUpload(mixed $reference = null): array
    {
        return $this->answer(static function (VideoLibrary $library, string $owner) use ($reference): array {
            $library->cancelUpload(is_string($reference) ? $reference : '', $owner);

            return [];
        });
    }

    /**
     * Only the browser can notice that storage does not allow the site. This writes the cause
     * to the log, and gives the text for the editor.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function explainRefusedSite(): array
    {
        return $this->answer(static fn (): array => throw UploadProblem::siteRefused(
            request()->header('Origin') ?? request()->getSchemeAndHttpHost(),
        ));
    }

    /** @return array<string, mixed> */
    #[Exposed]
    public function finishUpload(mixed $reference = null): array
    {
        return $this->answer(function (VideoLibrary $library, string $owner) use ($reference): array {
            $videoId = $library->finishUpload(is_string($reference) ? $reference : '', $owner);
            $this->state($videoId);
            $this->callAfterStateUpdated();

            return ['videoId' => $videoId];
        });
    }

    /**
     * Takes the Video off the form. The record changes when the form is saved, and the Video
     * stays in Lakeview.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    public function removeVideo(): array
    {
        return $this->answer(function (): array {
            $this->state(null);
            $this->callAfterStateUpdated();

            return [];
        });
    }

    /**
     * The present status of the Attached Video. A person who can only view may ask this too.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function checkVideo(): array
    {
        $videoId = $this->getVisibleVideoId();

        if (Filament::auth()->guest() || $videoId === null) {
            return ['ok' => false, 'reason' => UploadProblem::REFUSED];
        }

        try {
            return ['ok' => true, 'video' => self::describe(app(VideoLibrary::class)->check($videoId))];
        } catch (LakeviewException $exception) {
            // Not in the log: the page asks again every few seconds.
            return self::canWorkLater($exception)
                ? ['ok' => false, 'reason' => UploadProblem::NOT_YET]
                : self::brokenSetup($exception);
        }
    }

    /**
     * What the row shows before Lakeview answers.
     *
     * @return ?array<string, mixed>
     */
    public function getLastKnownVideo(): ?array
    {
        $videoId = $this->getVisibleVideoId();
        $copy = $videoId === null ? null : app(VideoLibrary::class)->lastKnown($videoId);

        return $copy === null ? null : self::describe($copy);
    }

    /**
     * The form of a person who can only view can still be changed in the browser. Without
     * this rule, that person could read the title of each Video in the library.
     */
    private function getVisibleVideoId(): ?string
    {
        $videoId = $this->getState();

        return is_string($videoId) && ($this->canChange() || in_array($videoId, $this->getSavedVideoIds(), true))
            ? $videoId
            : null;
    }

    /** @return array{id: string, status: string, title: ?string, length: ?string, posterUrl: ?string, isFinal: bool} */
    private static function describe(StatusCopy $copy): array
    {
        return [
            'id' => $copy->video_id,
            'status' => $copy->status,
            'title' => $copy->title,
            'length' => $copy->length(),
            'posterUrl' => $copy->poster_url,
            'isFinal' => $copy->isFinal(),
        ];
    }

    /**
     * For each call that changes something. Filament refuses a call for a hidden field, but
     * not for a disabled one.
     *
     * @param  Closure(VideoLibrary, string): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function answer(Closure $work): array
    {
        try {
            $user = Filament::auth()->user();

            if ($user === null || ! $this->canChange()) {
                throw UploadProblem::refused('This person cannot change this field.');
            }

            return ['ok' => true, ...$work(app(VideoLibrary::class), $user::class.':'.$user->getAuthIdentifier())];
        } catch (UploadProblem $problem) {
            if ($problem->reason === UploadProblem::NOT_ACCEPTED) {
                return ['ok' => false, 'reason' => $problem->reason, 'message' => $problem->getMessage()];
            }

            report($problem);

            return $problem->reason === UploadProblem::UNAVAILABLE
                ? self::unavailable($problem)
                : ['ok' => false, 'reason' => $problem->reason];
        } catch (LakeviewException $exception) {
            if (! self::canWorkLater($exception)) {
                return self::brokenSetup($exception);
            }

            report($exception);

            return ['ok' => false, 'reason' => UploadProblem::NOT_YET];
        }
    }

    /** @return array<string, mixed> */
    private static function brokenSetup(LakeviewException $exception): array
    {
        $problem = BrokenSetup::from($exception);
        report($problem);

        return self::unavailable($problem);
    }

    /** @return array<string, mixed> */
    private static function unavailable(Throwable $cause): array
    {
        return [
            'ok' => false,
            'reason' => UploadProblem::UNAVAILABLE,
            'message' => self::UNAVAILABLE,
            ...(config('app.debug') ? ['cause' => $cause->getMessage()] : []),
        ];
    }

    /**
     * Filament locks its own Save button during an upload, but not every other button that can
     * save. So the browser sends this mark next to the ID, and the server refuses the save.
     */
    public function getUploadMarkPath(): string
    {
        return "{$this->getStatePath()}_is_uploading";
    }

    /** @param  array<mixed>  $state */
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        parent::dehydrateState($state, $isDehydrated);

        // A Repeater that stores its items as JSON would save the mark in the record.
        Arr::forget($state, $this->getUploadMarkPath());
    }

    /** @return array<mixed> */
    public function getValidationRules(): array
    {
        if (data_get($this->getLivewire(), $this->getUploadMarkPath()) !== true) {
            return parent::getValidationRules();
        }

        // No other rule: `nullable` would skip this one, and `required` would hide its text.
        return [static fn (string $attribute, mixed $value, Closure $fail) => $fail('The video is still uploading. Save again when the whole file is sent.')];
    }

    /** A changed ID must be a Video in Lakeview. An ID that did not change never blocks a save. */
    private function findSaveError(mixed $videoId): ?string
    {
        if (in_array($videoId, $this->getSavedVideoIds(), true)) {
            return null;
        }

        try {
            return is_string($videoId) && app(VideoLibrary::class)->has($videoId)
                ? null
                : 'This video is no longer in Lakeview.';
        } catch (LakeviewException $exception) {
            report(self::canWorkLater($exception) ? $exception : BrokenSetup::from($exception));

            return self::canWorkLater($exception)
                ? "Lakeview didn't answer, so this video can't be saved yet. Try again in a moment."
                : self::UNAVAILABLE;
        }
    }

    /**
     * The IDs that the record already has in this field. In a Repeater that stores its items
     * as JSON, an item gets a new key at each load, so any ID of any item counts as saved.
     *
     * @return list<string>
     */
    private function getSavedVideoIds(): array
    {
        $record = $this->getRecord();
        $path = $this->getStatePath();

        if (! $record instanceof Model || $path === null) {
            return [];
        }

        $rootPath = $this->getModelRootContainer()->getStatePath();

        if (filled($rootPath)) {
            $path = Str::after($path, "{$rootPath}.");
        }

        $attribute = Str::before($path, '.');
        $saved = Arr::dot([$attribute => $record->getOriginal($attribute)]);
        $name = Str::afterLast($path, '.');

        return array_values(array_filter(
            $saved,
            static fn (mixed $value, string $key): bool => is_string($value) && Str::afterLast($key, '.') === $name,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    private static function canWorkLater(LakeviewException $exception): bool
    {
        return $exception->retryable || $exception->kind === 'transport';
    }

    public function canChange(): bool
    {
        $operation = $this->getContainer()->getOperation();

        // In an infolist, the operation is the class of the page and the field is not disabled.
        return ! $this->isDisabled() && $operation !== 'view' && ! is_a($operation, ViewRecord::class, true);
    }
}
