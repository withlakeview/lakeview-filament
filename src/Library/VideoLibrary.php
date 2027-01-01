<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use JsonException;
use Lakeview\Sdk\Data\UploadSessionCompletedPartsData;
use Lakeview\Sdk\Data\UploadSessionData;
use Lakeview\Sdk\Data\UploadSessionPresignedUrlsData;
use Lakeview\Sdk\Data\VideoData;
use Lakeview\Sdk\Data\VideoSearchMarkupKeyMomentsData;
use Lakeview\Sdk\Lakeview;
use Lakeview\Sdk\LakeviewConnector;
use Lakeview\Sdk\LakeviewException;
use Lakeview\Sdk\Requests\Uploads\GetRequest as GetSessionRequest;
use Lakeview\Sdk\Requests\Videos\GetRequest;
use Lakeview\Sdk\Requests\Videos\ListRequest;
use Lakeview\Sdk\Requests\Videos\UpdateRequest;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use TypeError;

use function Illuminate\Support\defer;

/**
 * Every call to Lakeview for a form or a table, and the rules for them. It does not know Filament, so that a
 * package for another panel can use it too.
 *
 * `$owner` names the signed-in person. A reference works only for the owner who got it.
 *
 * `LocalFile` is what the browser knows of a file, with the time in milliseconds. `MissingParts`
 * has an address for each part that storage does not have.
 *
 * @phpstan-type LocalFile array{name: string, size: int, lastChanged: ?int}
 * @phpstan-type MissingParts array{partSize: int, parts: list<array{number: int, url: string}>}
 *
 * @phpstan-import-type SearchMarkup from StatusCopy
 */
final readonly class VideoLibrary
{
    /** What Lakeview accepts, by file ending. A browser often has no type for mkv and ts. */
    private const array CONTENT_TYPES = [
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'qt' => 'video/quicktime',
        'mkv' => 'video/x-matroska',
        'ts' => 'video/mp2t',
    ];

    /** How many Videos one load of a table asks for. */
    private const int CHECKED_AT_ONCE = 10;

    /** After this time, a public page asks Lakeview again, also for a Video that is ready. */
    private const int PAGE_COPY_HOURS = 12;

    /** The name of the once-a-minute check of a Video for a page, in the cache. */
    private const string PAGE_CHECK = 'lakeview-filament:page-check:';

    /** How many Videos one answer of the video sitemap asks for, after it is sent. */
    private const int SITEMAP_CHECKS = 50;

    /** How many letters Lakeview takes in a title, and in a search for one. */
    private const int LONGEST_TITLE = 255;

    /** The last title, length and shape stay. A Video that is gone is not in search results. */
    private const array MISSING_VALUES = ['status' => StatusCopy::MISSING, 'poster_url' => null, 'search_listing' => false, 'search_markup' => null];

    public function __construct(
        private Lakeview $lakeview,
        private StringEncrypter $encrypter,
        private string $playerUrl,
        private string $howToAddTable,
    ) {}

    /**
     * The reference also holds what is known of the file. The browser keeps it, and only the
     * owner can read the name of the file from it: see `findUnfinishedUpload`.
     *
     * @param  LocalFile  $file
     * @return array{reference: string, partSize: int, parts: list<array{number: int, url: string}>}
     *
     * @throws LakeviewException
     * @throws VideoProblem
     */
    public function startUpload(array $file, string $owner): array
    {
        $ending = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if (! isset(self::CONTENT_TYPES[$ending])) {
            throw VideoProblem::notAccepted("Lakeview doesn't accept this file type. Use MP4, MOV, MKV, WebM or TS.");
        }

        if ($file['size'] < 1) {
            throw VideoProblem::notAccepted('This file is empty.');
        }

        try {
            $session = $this->lakeview()->uploads()->createSession([
                'file_name' => $file['name'],
                'file_size' => $file['size'],
                'content_type' => self::CONTENT_TYPES[$ending],
            ]);
        } catch (LakeviewException $exception) {
            throw $this->findRefusalOfFile($exception) ?? $exception;
        }

        return ['reference' => $this->seal($session->id, $file, $owner), ...$this->partsToSend($session)];
    }

    /**
     * The file of an Unfinished Upload. Lakeview is asked first, so that nobody looks for a
     * large file in vain. Without a clear answer the upload is offered: `resumeUpload` asks again.
     *
     * @return LocalFile
     *
     * @throws VideoProblem
     */
    public function findUnfinishedUpload(string $reference, string $owner): array
    {
        ['upload' => $sessionId, 'file' => $file] = $this->unseal($reference, $owner);

        try {
            $status = $this->impatientConnector()->ask(new GetSessionRequest($sessionId))->status;
        } catch (LakeviewException $exception) {
            return self::isMissing($exception) ? throw VideoProblem::ended('expired', $exception) : $file;
        }

        // A completed one can still give its Video.
        return in_array($status, ['uploading', 'finalizing', 'completed'], true) ? $file : throw VideoProblem::ended($status);
    }

    /**
     * New addresses for the parts that storage does not have. There are none when Lakeview
     * has the whole file: `finishUpload` then gives the Video.
     *
     * @return MissingParts
     *
     * @throws LakeviewException
     * @throws VideoProblem
     */
    public function resumeUpload(string $reference, string $owner): array
    {
        $sessionId = $this->unseal($reference, $owner)['upload'];

        try {
            return $this->partsToSend($this->lakeview()->uploads()->resumeSession($sessionId));
        } catch (LakeviewException $exception) {
            if ($exception->status === 404) {
                throw VideoProblem::ended('expired', $exception);
            }

            if ($exception->status !== 409) {
                throw $exception;
            }

            $session = $this->lakeview()->uploads()->get($sessionId);

            return match ($session->status) {
                'completed', 'finalizing' => ['partSize' => $session->partSize, 'parts' => []],
                'uploading' => throw VideoProblem::notYet('Lakeview could not resume the upload yet.', $exception),
                default => throw VideoProblem::ended($session->status, $exception),
            };
        }
    }

    /**
     * @throws LakeviewException
     * @throws VideoProblem
     */
    public function cancelUpload(string $reference, string $owner): void
    {
        $sessionId = $this->unseal($reference, $owner)['upload'];

        try {
            $this->lakeview()->uploads()->cancel($sessionId);
        } catch (LakeviewException $exception) {
            // The Upload Session is gone or over, so there is nothing to cancel.
            if (! in_array($exception->status, [404, 409], true)) {
                throw $exception;
            }
        }
    }

    /**
     * Makes the Video from the stored parts and returns its ID. A second call for the same
     * upload returns the same Video.
     *
     * @throws LakeviewException
     * @throws VideoProblem
     */
    public function finishUpload(string $reference, string $owner): string
    {
        $sessionId = $this->unseal($reference, $owner)['upload'];

        try {
            // Lakeview reads the ETags from storage, so the browser does not have to send them.
            $session = $this->lakeview()->uploads()->resumeSession($sessionId);
        } catch (LakeviewException $exception) {
            return match ($exception->status) {
                404 => throw VideoProblem::ended('expired', $exception),
                409 => $this->videoOf($sessionId, $exception),
                default => throw $exception,
            };
        }

        $stored = $session->completedParts ?? [];

        if (count($stored) !== $session->totalParts) {
            throw VideoProblem::notYet(count($stored)." of {$session->totalParts} parts are stored.");
        }

        try {
            return $this->finalize($session, $stored);
        } catch (LakeviewException $exception) {
            $isRefusal = $exception->status >= 400 && $exception->status < 500 && $exception->status !== 409;

            // Any other error can arrive after Lakeview made the Video.
            return $isRefusal ? throw $this->findRefusalOfFile($exception) ?? $exception : $this->videoOf($sessionId, $exception);
        }
    }

    /**
     * One page of the Videos that are ready, newest first. `$search` is a part of a title.
     * These copies are not stored, because no record points to most of these Videos.
     *
     * @return array{videos: list<StatusCopy>, hasMore: bool}
     *
     * @throws LakeviewException
     */
    public function listReady(string $search, int $page): array
    {
        $search = Str::substr($search, 0, self::LONGEST_TITLE);
        $request = new ListRequest(search: $search === '' ? null : $search, status: 'ready');
        $request->query()->add('page', $page);

        // The SDK gives only the Videos of the answer, not the number of pages.
        $lastPage = 1;
        $connector = $this->impatientConnector();
        $connector->middleware()->onResponse(static function (Response $response) use (&$lastPage): void {
            $lastPage = (int) $response->json('meta.last_page', 1);
        });

        return [
            'videos' => array_map(
                fn (VideoData $video): StatusCopy => new StatusCopy(['video_id' => $video->id, ...$this->valuesOf($video)]),
                $connector->ask($request),
            ),
            'hasMore' => $page < $lastPage,
        ];
    }

    /**
     * The Video for a record. Only one that is ready can be chosen, and a list that a person
     * chose from can be old, or changed in the browser.
     *
     * @throws LakeviewException
     * @throws VideoProblem
     */
    public function choose(string $videoId): StatusCopy
    {
        $copy = $this->check($videoId);

        return $copy->status === 'ready'
            ? $copy
            : throw VideoProblem::notAccepted("This video isn't ready any more. Choose another one.");
    }

    /**
     * True when the Video is in Lakeview. A person waits for this answer to save, so it tries again.
     *
     * @throws LakeviewException When Lakeview gives no clear answer.
     */
    public function has(string $videoId): bool
    {
        return $this->read($videoId, $this->lakeview()->connector())->status !== StatusCopy::MISSING;
    }

    /**
     * Asks Lakeview for the present status, and keeps it as the Status Copy. The pages ask
     * again by themselves, so this tries once and does not wait long.
     *
     * @throws LakeviewException When Lakeview gives no clear answer. The Status Copy stays as it was.
     */
    public function check(string $videoId): StatusCopy
    {
        return $this->read($videoId, $this->impatientConnector());
    }

    /**
     * Asks Lakeview for the Videos that can still change, and keeps the answers as their Status
     * Copies. It asks for 10 at most, those that waited longest first. All are asked at the
     * same time, so a slow Lakeview costs 4 seconds in all, and not for each Video.
     *
     * @param  list<string>  $videoIds
     * @return list<StatusCopy> Only of the Videos that Lakeview gave a clear answer for.
     */
    public function checkNotFinal(array $videoIds): array
    {
        $known = $this->lastKnownOf($videoIds);
        $lastChecks = [];

        foreach ($videoIds as $videoId) {
            if (! isset($known[$videoId]) || ! $known[$videoId]->isFinal()) {
                $lastChecks[$videoId] = self::lastCheckOf($known[$videoId] ?? null);
            }
        }

        return $this->checkAtOnce(array_slice(self::longestWaitedFirst($lastChecks), 0, self::CHECKED_AT_ONCE), $known);
    }

    /**
     * Reads the Status Copies for one answer of the video sitemap, a chunk of Videos at a time,
     * without a call to Lakeview. When a copy is missing or old, as for a page, Lakeview is asked
     * after the answer is sent: for 50 Videos at most, those that waited longest first, and for
     * each Video at most once a minute. Without the table of the Status Copies, it says so once
     * and reads nothing more.
     *
     * @return Closure(list<string>): array<string, StatusCopy> Gives the copies of these Videos, by Video ID. A Video without a valid ID is not in the answer.
     */
    public function readerForSitemap(): Closure
    {
        /** @var array<string, int> $lastChecks The Videos with a missing or old copy, and when they were checked. */
        $lastChecks = [];
        $hasTable = true;

        // Without the table, the reader forgets the Videos to ask for, because it cannot keep the answers.
        defer(function () use (&$lastChecks): void {
            $asked = [];

            foreach (self::longestWaitedFirst($lastChecks) as $videoId) {
                if (count($asked) === self::SITEMAP_CHECKS) {
                    break;
                }

                if (self::mayAskForPage($videoId)) {
                    $asked[] = $videoId;
                }
            }

            $this->checkAtOnce($asked, $this->lastKnownOf($asked));
        }, 'lakeview-filament:sitemap-check');

        return function (array $videoIds) use (&$lastChecks, &$hasTable): array {
            $videoIds = array_values(array_filter(array_unique($videoIds), self::canBeId(...)));

            if (! $hasTable || $videoIds === []) {
                return [];
            }

            try {
                $copies = StatusCopy::findMany($videoIds)->keyBy('video_id')->all();
            } catch (QueryException $exception) {
                report(BrokenSetup::noTable($exception, $this->howToAddTable));
                $hasTable = false;
                $lastChecks = [];

                return [];
            }

            foreach ($videoIds as $videoId) {
                if (self::isOldForPage($copies[$videoId] ?? null)) {
                    $lastChecks[$videoId] = self::lastCheckOf($copies[$videoId] ?? null);
                }
            }

            return $copies;
        };
    }

    /**
     * Asks Lakeview for these Videos at the same time, 10 at once, and keeps the answers as their
     * Status Copies.
     *
     * @param  list<string>  $videoIds
     * @param  array<string, StatusCopy>  $known  The copies that the database has, by Video ID.
     * @return list<StatusCopy> Only of the Videos that Lakeview gave a clear answer for.
     */
    private function checkAtOnce(array $videoIds, array $known): array
    {
        $requests = [];

        foreach ($videoIds as $videoId) {
            $requests[$videoId] = new GetRequest($videoId);
        }

        if ($requests === []) {
            return [];
        }

        $checked = [];
        $fault = null;

        try {
            $responses = $this->askAtOnce($requests);
        } catch (LakeviewException $exception) {
            report(BrokenSetup::from($exception));

            return [];
        }

        foreach ($responses as $videoId => $response) {
            try {
                $values = $this->readAnswer($requests[$videoId], $response);
            } catch (LakeviewException $exception) {
                $fault = BrokenSetup::tryFrom($exception) ?? $fault;

                continue;
            }

            // One upsert writes all copies, so each one needs every column.
            $copy = $known[$videoId] ?? new StatusCopy(['video_id' => (string) $videoId, 'title' => null, 'duration' => null, 'width' => null, 'height' => null]);
            $checked[] = $copy->fill([...$values, 'checked_at' => now()]);
        }

        if ($fault !== null) {
            report($fault);
        }

        $this->writeAll($checked);

        return $checked;
    }

    /**
     * @param  array<GetRequest>  $requests
     * @return array<Response> With the keys of the requests. A request that got no answer is not in it.
     */
    private function askAtOnce(array $requests): array
    {
        $responses = [];

        $this->impatientConnector()->pool(
            $requests,
            self::CHECKED_AT_ONCE,
            static function (Response $response, int|string $key) use (&$responses): void {
                $responses[$key] = $response;
            },
            static function (mixed $reason, int|string $key) use (&$responses): void {
                // Saloon gives an answer with an error status as an exception.
                if ($reason instanceof RequestException) {
                    $responses[$key] = $reason->getResponse();
                }
            },
        )->send()->wait();

        return $responses;
    }

    /**
     * @return array<string, mixed> The values for the Status Copy.
     *
     * @throws LakeviewException When the answer is not clear.
     */
    private function readAnswer(GetRequest $request, Response $response): array
    {
        if (! $response->successful()) {
            $exception = LakeviewException::fromResponse($response);

            return self::isMissing($exception) ? self::MISSING_VALUES : throw $exception;
        }

        try {
            return $this->valuesOf($request->read($response));
        } catch (JsonException|TypeError $exception) {
            throw new LakeviewException('The answer is not from Lakeview.', 'transport', previous: $exception);
        }
    }

    /** @throws LakeviewException When the token cannot be sent. */
    private function lakeview(): Lakeview
    {
        LakeviewAccount::checkToken();

        return $this->lakeview;
    }

    /** Tries once and does not wait long: a person waits, or the page asks again later. */
    private function impatientConnector(): LakeviewConnector
    {
        $connector = $this->lakeview()->connector();
        $connector->tries = 1;
        $connector->middleware()->onRequest(static function (PendingRequest $request): void {
            $request->config()->merge(['connect_timeout' => 2, 'timeout' => 4]);
        });

        return $connector;
    }

    /**
     * A person waits for the save, so this tries once and does not wait long.
     *
     * @throws LakeviewException
     */
    public function rename(string $videoId, string $title): void
    {
        $connector = $this->impatientConnector();
        $video = $connector->ask(new GetRequest($videoId));

        // Lakeview replaces all of these, and empties the ones that are not in the call.
        $this->copyStatus($connector->ask(new UpdateRequest($videoId, [
            'title' => Str::substr($title, 0, self::LONGEST_TITLE),
            'tags' => $video->tags,
            'description' => $video->description,
            'orientation' => $video->orientation,
        ])));
    }

    /** The Status Copy, without a call to Lakeview. */
    public function lastKnown(string $videoId): ?StatusCopy
    {
        try {
            return StatusCopy::find($videoId);
        } catch (QueryException $exception) {
            report(BrokenSetup::noTable($exception, $this->howToAddTable));

            return null;
        }
    }

    /** The address of Lakeview's player for this Video, for an iframe. */
    public function embedUrl(string $videoId): string
    {
        return "{$this->playerUrl}/embed/".rawurlencode($videoId);
    }

    /**
     * The Status Copy for a page that everyone can open. The page never waits for Lakeview: when
     * there is no copy, or it is old, Lakeview is asked after the page is sent, at most once a
     * minute for each Video. The table and the form ask only for the Videos that can change, so
     * this is how a page learns that someone turned "Show in search results" on or off.
     */
    public function lastKnownForPage(string $videoId): ?StatusCopy
    {
        if (! self::canBeId($videoId)) {
            return null;
        }

        $copy = $this->lastKnown($videoId);

        if (self::isOldForPage($copy) && self::mayAskForPage($videoId)) {
            defer(fn () => $this->checkForPage($videoId), self::PAGE_CHECK.$videoId);
        }

        return $copy;
    }

    /** A public page and the video sitemap ask Lakeview for a Video at most once a minute, together. */
    private static function mayAskForPage(string $videoId): bool
    {
        return Cache::add(self::PAGE_CHECK.$videoId, true, 60);
    }

    /**
     * @param  array<string, int>  $lastChecks  When each Video was last checked, by Video ID. 0 for never.
     * @return list<string> The Video IDs, those that waited longest first.
     */
    private static function longestWaitedFirst(array $lastChecks): array
    {
        asort($lastChecks);

        // A Video ID of digits becomes a number as a key.
        return array_map(strval(...), array_keys($lastChecks));
    }

    private static function lastCheckOf(?StatusCopy $copy): int
    {
        return $copy?->checked_at->getTimestamp() ?? 0;
    }

    /** A copy from before the Search markup is old too, because it does not know the switch "Show in search results". */
    private static function isOldForPage(?StatusCopy $copy): bool
    {
        return $copy === null || $copy->search_listing === null || $copy->checked_at->lt(now()->subHours(self::PAGE_COPY_HOURS));
    }

    /** Nobody waits for this answer. It reports only a broken setup, and the next try repairs the rest. */
    private function checkForPage(string $videoId): void
    {
        try {
            $this->check($videoId);
        } catch (LakeviewException $exception) {
            $fault = BrokenSetup::tryFrom($exception);

            if ($fault !== null) {
                report($fault);
            }
        }
    }

    /**
     * The Status Copies of many Videos, without a call to Lakeview. A Video without one is not
     * in the answer.
     *
     * @param  list<string>  $videoIds
     * @return array<string, StatusCopy> By Video ID.
     */
    public function lastKnownOf(array $videoIds): array
    {
        if ($videoIds === []) {
            return [];
        }

        $copies = [];

        foreach ($videoIds as $videoId) {
            if (! self::canBeId($videoId)) {
                $copies[$videoId] = self::notAnId($videoId);
            }
        }

        try {
            foreach (StatusCopy::findMany($videoIds) as $copy) {
                $copies[$copy->video_id] = $copy;
            }
        } catch (QueryException $exception) {
            report(BrokenSetup::noTable($exception, $this->howToAddTable));
        }

        return $copies;
    }

    private static function canBeId(string $videoId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $videoId) === 1;
    }

    private static function notAnId(string $videoId): StatusCopy
    {
        return new StatusCopy(['video_id' => $videoId, 'status' => StatusCopy::MISSING]);
    }

    private function read(string $videoId, LakeviewConnector $connector): StatusCopy
    {
        // The ID comes from a browser. It goes into an address, so only the form of an ID may pass.
        if (! self::canBeId($videoId)) {
            return self::notAnId($videoId);
        }

        try {
            return $this->copyStatus($connector->ask(new GetRequest($videoId)));
        } catch (LakeviewException $exception) {
            return self::isMissing($exception) ? $this->write($videoId, self::MISSING_VALUES) : throw $exception;
        }
    }

    /** Another 404 comes from a wrong address of the API, and says nothing about the Video. */
    private static function isMissing(LakeviewException $exception): bool
    {
        return $exception->kind === 'resource_not_found';
    }

    private function copyStatus(VideoData $video): StatusCopy
    {
        return $this->write($video->id, $this->valuesOf($video));
    }

    /** @return array{status: string, title: string, duration: ?int, poster_url: ?string, width: ?int, height: ?int, search_listing: bool, search_markup: ?SearchMarkup} */
    private function valuesOf(VideoData $video): array
    {
        $markup = $video->searchMarkup;

        return [
            'status' => $video->status,
            'title' => $video->title,
            'duration' => $video->duration,
            // The address in the answer can stop working. This one lasts.
            'poster_url' => $video->thumbnailUrl === null ? null : $this->embedUrl($video->id).'/poster',
            'width' => $video->resolutionWidth,
            'height' => $video->resolutionHeight,
            'search_listing' => $video->searchListing,
            // In the form of the API, so that the copy reads as Lakeview's documentation says.
            'search_markup' => $markup === null ? null : [
                'video_object' => $markup->videoObject,
                'key_moments' => array_map(static fn (VideoSearchMarkupKeyMomentsData $moment): array => [
                    'name' => $moment->name,
                    'start_offset' => $moment->startOffset,
                    'end_offset' => $moment->endOffset,
                ], $markup->keyMoments),
            ],
        ];
    }

    /**
     * The copy is a help, so a fault of the database does not stop an upload or a check.
     *
     * @param  array<string, mixed>  $values
     */
    private function write(string $videoId, array $values): StatusCopy
    {
        $values['checked_at'] = now();

        try {
            return StatusCopy::updateOrCreate(['video_id' => $videoId], $values);
        } catch (QueryException $exception) {
            report(BrokenSetup::noTable($exception, $this->howToAddTable));

            return new StatusCopy(['video_id' => $videoId, ...$values]);
        }
    }

    /** @param  list<StatusCopy>  $copies */
    private function writeAll(array $copies): void
    {
        try {
            StatusCopy::upsert(array_map(static fn (StatusCopy $copy): array => $copy->getAttributes(), $copies), 'video_id');
        } catch (QueryException $exception) {
            report(BrokenSetup::noTable($exception, $this->howToAddTable));
        }
    }

    /** @return MissingParts */
    private function partsToSend(UploadSessionData $session): array
    {
        return [
            'partSize' => $session->partSize,
            'parts' => array_map(
                static fn (UploadSessionPresignedUrlsData $part): array => ['number' => $part->partNumber, 'url' => $part->url],
                $session->presignedUrls ?? [],
            ),
        ];
    }

    private function findRefusalOfFile(LakeviewException $exception): ?VideoProblem
    {
        return match ($exception->status) {
            402 => VideoProblem::notAccepted('Your Lakeview plan has no room for this video.', $exception),
            // Lakeview says which limit of the plan the file does not meet.
            422 => VideoProblem::notAccepted($exception->detail ?? "Lakeview doesn't accept this file.", $exception),
            default => null,
        };
    }

    /** @param  list<UploadSessionCompletedPartsData>  $parts */
    private function finalize(UploadSessionData $session, array $parts): string
    {
        $video = $this->lakeview()->uploads()->finalize($session->id, [
            'parts' => array_map(
                static fn (UploadSessionCompletedPartsData $part): array => ['part_number' => $part->partNumber, 'etag' => $part->etag],
                $parts,
            ),
        ]);

        return $this->copyStatus($video)->video_id;
    }

    /** The Video that an earlier finalize made. The form then asks for its status. */
    private function videoOf(string $sessionId, LakeviewException $cause): string
    {
        $session = $this->lakeview()->uploads()->get($sessionId);

        return match ($session->status) {
            'completed' => $session->videoId ?? throw $cause,
            'uploading', 'finalizing' => throw VideoProblem::notYet("The Upload Session is {$session->status}.", $cause),
            default => throw VideoProblem::ended($session->status, $cause),
        };
    }

    /** @param  LocalFile  $file */
    private function seal(string $sessionId, array $file, string $owner): string
    {
        return $this->encrypter->encryptString(json_encode(['upload' => $sessionId, 'owner' => $owner, ...$file], JSON_THROW_ON_ERROR));
    }

    /** @return array{upload: string, file: LocalFile} */
    private function unseal(string $reference, string $owner): array
    {
        try {
            $content = json_decode($this->encrypter->decryptString($reference), true);
        } catch (DecryptException $exception) {
            throw VideoProblem::refused('The reference to the Upload Session was changed.', $exception);
        }

        if (! is_array($content) || ($content['owner'] ?? null) !== $owner) {
            throw VideoProblem::refused('The reference to the Upload Session belongs to another person.');
        }

        ['upload' => $sessionId, 'name' => $name, 'size' => $size, 'lastChanged' => $lastChanged] = $content;

        if (! is_string($sessionId) || ! is_string($name) || ! is_int($size) || ! (is_int($lastChanged) || $lastChanged === null)) {
            throw VideoProblem::refused('The reference to the Upload Session has other content.');
        }

        return ['upload' => $sessionId, 'file' => ['name' => $name, 'size' => $size, 'lastChanged' => $lastChanged]];
    }
}
