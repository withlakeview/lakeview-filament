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
use Lakeview\Filament\Library\UploadProblem;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Sdk\LakeviewException;
use Livewire\Attributes\Renderless;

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
     * - `['ok' => false, 'reason' => ..., 'message' => ...]`, with a text for the editor. The
     *   reason is `refused`, `not_yet` (the same call can work later), `ended` or `unavailable`.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function startUpload(mixed $name = null, mixed $size = null): array
    {
        return $this->answer(static function (VideoLibrary $library, string $owner) use ($name, $size): array {
            if (! is_string($name) || $name === '' || ! is_int($size) || $size < 1) {
                throw UploadProblem::refused('The browser sent no file name or no size.');
            }

            return $library->startUpload($name, $size, $owner);
        });
    }

    /** @return array<string, mixed> */
    #[Exposed]
    public function finishUpload(mixed $reference = null): array
    {
        return $this->answer(function (VideoLibrary $library, string $owner) use ($reference): array {
            $this->state($library->finishUpload(is_string($reference) ? $reference : '', $owner));
            $this->callAfterStateUpdated();

            return [];
        });
    }

    /**
     * Filament refuses a call for a hidden field, but not for a disabled one.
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
            report($problem);

            return ['ok' => false, 'reason' => $problem->reason, 'message' => "The upload didn't finish. Try it again."];
        } catch (LakeviewException $exception) {
            report($exception);

            return [
                'ok' => false,
                'reason' => self::canWorkLater($exception) ? 'not_yet' : 'unavailable',
                'message' => self::UNAVAILABLE,
            ];
        }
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
            report($exception);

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

    private function canChange(): bool
    {
        $operation = $this->getContainer()->getOperation();

        // In an infolist, the operation is the class of the page and the field is not disabled.
        return ! $this->isDisabled() && $operation !== 'view' && ! is_a($operation, ViewRecord::class, true);
    }
}
