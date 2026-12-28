<?php

declare(strict_types=1);

namespace Lakeview\Filament\Forms;

use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lakeview\Filament\Library\BrokenSetup;
use Lakeview\Filament\Library\StatusCopy;
use Lakeview\Filament\Library\UploadProblem;
use Lakeview\Filament\Library\VideoLibrary;
use Lakeview\Sdk\LakeviewException;
use Livewire\Attributes\Renderless;
use Livewire\Livewire;
use Throwable;

class LakeviewVideo extends Field
{
    private const string UNAVAILABLE = "Video uploads aren't available right now.";

    protected string $view = 'lakeview-filament::video-field';

    protected bool|Closure $hasChooser = true;

    protected ?string $titleField = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule(static fn (LakeviewVideo $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            $error = $component->findSaveError($value);

            if ($error !== null) {
                $fail($error);
            }
        });

        $this->saveRelationshipsUsing(static fn (LakeviewVideo $component) => $component->giveTitleToUpload());
    }

    /** With `false`, an editor can only upload, and cannot choose a Video that is in Lakeview. */
    public function chooser(bool|Closure $condition = true): static
    {
        $this->hasChooser = $condition;

        return $this;
    }

    public function hasChooser(): bool
    {
        return (bool) $this->evaluate($this->hasChooser);
    }

    /**
     * The first save after an upload gives the Video the value of this form field as its title.
     * The name is relative to the video field: in an item of a Repeater, it is a field of that item.
     */
    public function titleFrom(?string $field): static
    {
        $this->titleField = $field;

        return $this;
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
    public function startUpload(mixed $name = null, mixed $size = null, mixed $lastChanged = null): array
    {
        return $this->answer(static function (VideoLibrary $library, string $owner) use ($name, $size, $lastChanged): array {
            if (! is_string($name) || $name === '' || ! is_int($size)) {
                throw UploadProblem::refused('The browser sent no file name or no size.');
            }

            return $library->startUpload($name, $size, is_int($lastChanged) ? $lastChanged : null, $owner);
        });
    }

    /** @return array<string, mixed> */
    #[Exposed]
    #[Renderless]
    public function resumeUpload(mixed $reference = null): array
    {
        return $this->answer(static fn (VideoLibrary $library, string $owner): array => $library->resumeUpload(is_string($reference) ? $reference : '', $owner));
    }

    /**
     * The file of an upload that the browser kept: the row shows its name.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function findUnfinishedUpload(mixed $reference = null): array
    {
        return $this->answer(static fn (VideoLibrary $library, string $owner): array => [
            'file' => $library->findUnfinishedUpload(is_string($reference) ? $reference : '', $owner),
        ]);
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
            $this->attach($videoId);
            $this->markAsNew($videoId);

            return ['videoId' => $videoId];
        });
    }

    /**
     * One page of the Videos that the chooser shows.
     *
     * @return array<string, mixed>
     */
    #[Exposed]
    #[Renderless]
    public function listVideos(mixed $search = null, mixed $page = null): array
    {
        return $this->answerChooser(static function (VideoLibrary $library) use ($search, $page): array {
            $search = is_string($search) ? Str::substr(trim($search), 0, 255) : '';
            $list = $library->listReady($search, is_int($page) ? max($page, 1) : 1);

            return ['videos' => array_map(self::describe(...), $list['videos']), 'hasMore' => $list['hasMore']];
        });
    }

    /** @return array<string, mixed> */
    #[Exposed]
    public function chooseVideo(mixed $videoId = null): array
    {
        return $this->answerChooser(function (VideoLibrary $library) use ($videoId): array {
            // The list in the window can be old, or changed in the browser.
            $copy = $library->check(is_string($videoId) ? $videoId : '');

            if ($copy->status !== 'ready') {
                throw UploadProblem::notAccepted("This video isn't ready any more. Choose another one.");
            }

            $this->attach($copy->video_id);

            return ['video' => self::describe($copy)];
        });
    }

    /**
     * @param  Closure(VideoLibrary, string): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function answerChooser(Closure $work): array
    {
        return $this->answer(function (VideoLibrary $library, string $owner) use ($work): array {
            if (! $this->hasChooser()) {
                throw UploadProblem::refused('This field has no chooser.');
            }

            return $work($library, $owner);
        });
    }

    private function attach(?string $videoId): void
    {
        $this->markAsNew(null);
        $this->state($videoId);
        $this->callAfterStateUpdated();
    }

    /**
     * Only a Video that was uploaded in this form gets a new title. The mark stays in the form
     * until the first save. It is sealed, because the browser could change it. It names the
     * field, because a cloned item of a Repeater brings the mark of the item that it came from.
     */
    private function markAsNew(?string $videoId): void
    {
        $page = $this->getLivewire();
        $path = $this->getNewUploadPath();

        if ($videoId === null) {
            data_forget($page, $path);
        } elseif (str_contains($path, '.')) {
            // Without a parent, the path is a property of the page, and the page does not have it.
            data_set($page, $path, Crypt::encryptString("{$this->getStatePath()} {$videoId}"));
        }
    }

    private function isMarkedAsNew(string $videoId): bool
    {
        $mark = data_get($this->getLivewire(), $this->getNewUploadPath());

        try {
            return is_string($mark) && Crypt::decryptString($mark) === "{$this->getStatePath()} {$videoId}";
        } catch (DecryptException) {
            return false;
        }
    }

    private function getNewUploadPath(): string
    {
        return "{$this->getStatePath()}_new_upload";
    }

    /** Filament calls this at each save, after the rules. */
    private function giveTitleToUpload(): void
    {
        $videoId = $this->getState();

        if (! is_string($videoId) || ! $this->isMarkedAsNew($videoId)) {
            return;
        }

        $title = $this->titleField === null ? null : $this->makeGetUtility()($this->titleField);
        $title = is_scalar($title) ? Str::substr(trim((string) $title), 0, 255) : '';

        // A save that is rolled back must not count as the first one.
        DB::afterCommit(function () use ($videoId, $title): void {
            $this->markAsNew(null);

            if ($title === '') {
                return;
            }

            try {
                app(VideoLibrary::class)->rename($videoId, $title);
                $this->getLivewire()->dispatch('lakeview-video-renamed', id: $videoId, title: $title);
            } catch (LakeviewException $exception) {
                report(self::canWorkLater($exception) ? $exception : BrokenSetup::from($exception));
            }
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
            $this->attach(null);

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
            $owner = self::getOwner();

            if ($owner === null || ! $this->canChange()) {
                throw UploadProblem::refused('This person cannot change this field.');
            }

            return ['ok' => true, ...$work(app(VideoLibrary::class), $owner)];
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

    private static function getOwner(): ?string
    {
        $user = Filament::auth()->user();

        return $user === null ? null : $user::class.':'.$user->getAuthIdentifier();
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

    /**
     * The name under which the browser keeps an Unfinished Upload: one for each person, form,
     * record and field. Null when the upload cannot be offered again.
     */
    public function getUnfinishedUploadKey(): ?string
    {
        $owner = self::getOwner();

        if ($owner === null || ! $this->canChange() || ! $this->hasLastingPath()) {
            return null;
        }

        $record = $this->getRecord();
        $parts = [
            $owner,
            // The address tells apart the create forms of two parents or two tenants.
            Livewire::originalPath(),
            $this->getLivewire()::class,
            $this->getContainer()->getOperation(),
            $record instanceof Model ? [$record::class, $record->getKey()] : null,
            $this->getStatePath(),
        ];

        return 'lakeview-upload-'.hash_hmac('sha256', json_encode($parts, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * Only a saved item of a Repeater with a relationship has the same key at each load.
     * Any other item gets a new one, or the number of its place, which can move.
     */
    private function hasLastingPath(): bool
    {
        $repeater = $this->getParentRepeater();

        if ($repeater === null) {
            return true;
        }

        return $repeater instanceof Repeater
            && $repeater->hasRelationship()
            && str_starts_with((string) $this->getParentRepeaterItem()?->getStatePath(isAbsolute: false), 'record-');
    }

    /** @param  array<mixed>  $state */
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        parent::dehydrateState($state, $isDehydrated);

        // A Repeater that stores its items as JSON would save the marks in the record.
        Arr::forget($state, [$this->getUploadMarkPath(), $this->getNewUploadPath()]);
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
