<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Lakeview\Sdk\Data\UploadSessionCompletedPartsData;
use Lakeview\Sdk\Data\UploadSessionData;
use Lakeview\Sdk\Data\UploadSessionPresignedUrlsData;
use Lakeview\Sdk\Lakeview;
use Lakeview\Sdk\LakeviewException;

/**
 * Every call to Lakeview, and the rules for them. It does not know Filament, so that a
 * package for another panel can use it too.
 *
 * `$owner` names the signed-in person. A reference works only for the owner who got it.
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

    public function __construct(
        private Lakeview $lakeview,
        private StringEncrypter $encrypter,
    ) {}

    /**
     * @return array{reference: string, partSize: int, parts: list<array{number: int, url: string}>}
     *
     * @throws LakeviewException
     * @throws UploadProblem
     */
    public function startUpload(string $fileName, int $fileSize, string $owner): array
    {
        $ending = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (! isset(self::CONTENT_TYPES[$ending])) {
            throw UploadProblem::notAccepted("Lakeview doesn't accept this file type. Use MP4, MOV, MKV, WebM or TS.");
        }

        if ($fileSize < 1) {
            throw UploadProblem::notAccepted('This file is empty.');
        }

        try {
            $session = $this->lakeview->uploads()->createSession([
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'content_type' => self::CONTENT_TYPES[$ending],
            ]);
        } catch (LakeviewException $exception) {
            throw $this->findRefusalOfFile($exception) ?? $exception;
        }

        return ['reference' => $this->seal($session->id, $owner), ...$this->partsToSend($session)];
    }

    /**
     * New addresses for the parts that storage does not have. There are none when Lakeview
     * has the whole file: `finishUpload` then gives the Video.
     *
     * @return array{partSize: int, parts: list<array{number: int, url: string}>}
     *
     * @throws LakeviewException
     * @throws UploadProblem
     */
    public function resumeUpload(string $reference, string $owner): array
    {
        $sessionId = $this->unseal($reference, $owner);

        try {
            return $this->partsToSend($this->lakeview->uploads()->resumeSession($sessionId));
        } catch (LakeviewException $exception) {
            if ($exception->status === 404) {
                throw UploadProblem::ended('expired', $exception);
            }

            if ($exception->status !== 409) {
                throw $exception;
            }

            $session = $this->lakeview->uploads()->get($sessionId);

            return match ($session->status) {
                'completed', 'finalizing' => ['partSize' => $session->partSize, 'parts' => []],
                'uploading' => throw UploadProblem::notYet('Lakeview could not resume the upload yet.', $exception),
                default => throw UploadProblem::ended($session->status, $exception),
            };
        }
    }

    /**
     * @throws LakeviewException
     * @throws UploadProblem
     */
    public function cancelUpload(string $reference, string $owner): void
    {
        $sessionId = $this->unseal($reference, $owner);

        try {
            $this->lakeview->uploads()->cancel($sessionId);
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
     * @throws UploadProblem
     */
    public function finishUpload(string $reference, string $owner): string
    {
        $sessionId = $this->unseal($reference, $owner);

        try {
            // Lakeview reads the ETags from storage, so the browser does not have to send them.
            $session = $this->lakeview->uploads()->resumeSession($sessionId);
        } catch (LakeviewException $exception) {
            return match ($exception->status) {
                404 => throw UploadProblem::ended('expired', $exception),
                409 => $this->videoOf($sessionId, $exception),
                default => throw $exception,
            };
        }

        $stored = $session->completedParts ?? [];

        if (count($stored) !== $session->totalParts) {
            throw UploadProblem::notYet(count($stored)." of {$session->totalParts} parts are stored.");
        }

        try {
            return $this->finalize($session, $stored);
        } catch (LakeviewException $exception) {
            $isRefusal = $exception->status >= 400 && $exception->status < 500 && $exception->status !== 409;

            // Any other error can arrive after Lakeview made the Video.
            return $isRefusal ? throw $this->findRefusalOfFile($exception) ?? $exception : $this->videoOf($sessionId, $exception);
        }
    }

    /** @throws LakeviewException When Lakeview gives no clear answer. */
    public function has(string $videoId): bool
    {
        // The ID comes from a browser. It goes into an address, so only the form of an ID may pass.
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $videoId) !== 1) {
            return false;
        }

        try {
            $this->lakeview->videos()->get($videoId);
        } catch (LakeviewException $exception) {
            return $exception->status === 404 ? false : throw $exception;
        }

        return true;
    }

    /** @return array{partSize: int, parts: list<array{number: int, url: string}>} */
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

    private function findRefusalOfFile(LakeviewException $exception): ?UploadProblem
    {
        return match ($exception->status) {
            402 => UploadProblem::notAccepted('Your Lakeview plan has no room for this video.', $exception),
            // Lakeview says which limit of the plan the file does not meet.
            422 => UploadProblem::notAccepted($exception->detail ?? "Lakeview doesn't accept this file.", $exception),
            default => null,
        };
    }

    /** @param  list<UploadSessionCompletedPartsData>  $parts */
    private function finalize(UploadSessionData $session, array $parts): string
    {
        return $this->lakeview->uploads()->finalize($session->id, [
            'parts' => array_map(
                static fn (UploadSessionCompletedPartsData $part): array => ['part_number' => $part->partNumber, 'etag' => $part->etag],
                $parts,
            ),
        ])->id;
    }

    /** The Video that an earlier finalize made. */
    private function videoOf(string $sessionId, LakeviewException $cause): string
    {
        $session = $this->lakeview->uploads()->get($sessionId);

        return match ($session->status) {
            'completed' => $session->videoId ?? throw $cause,
            'uploading', 'finalizing' => throw UploadProblem::notYet("The Upload Session is {$session->status}.", $cause),
            default => throw UploadProblem::ended($session->status, $cause),
        };
    }

    private function seal(string $sessionId, string $owner): string
    {
        return $this->encrypter->encryptString(json_encode(['upload' => $sessionId, 'owner' => $owner], JSON_THROW_ON_ERROR));
    }

    private function unseal(string $reference, string $owner): string
    {
        try {
            $content = json_decode($this->encrypter->decryptString($reference), true);
        } catch (DecryptException $exception) {
            throw UploadProblem::refused('The reference to the Upload Session was changed.', $exception);
        }

        if (! is_array($content) || ($content['owner'] ?? null) !== $owner || ! is_string($content['upload'] ?? null)) {
            throw UploadProblem::refused('The reference to the Upload Session belongs to another person.');
        }

        return $content['upload'];
    }
}
