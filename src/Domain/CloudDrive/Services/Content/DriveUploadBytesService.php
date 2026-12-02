<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Content;

use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadTarget;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceResponse;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * The upload direction of the host's byte path (bytes always pass the host): the browser PUTs to the
 * host's upload routes as before; the host streams the request body to the service's byte route F3 (whole content) or
 * F4 (one part) with its credential and the reservation's upload token in `X-Drive-Token`. The upload token never
 * reaches the browser and is never stored: for an upload of the drive's own spaces it is asked again from F2
 * (`POST /uploads/{driveBlobId}/parts`, which checks the caller's write right and answers a fresh token); an upload of
 * an EXTERNAL space takes it from K9/K17 (the External services).
 *
 * {@see self::sendRequestBody()} is the one place an upload's bytes leave the host.
 */
class DriveUploadBytesService extends Service
{
    /** @var string F3 when the reservation names none */
    public const string DEFAULT_CONTENT_PATH = DriveServiceClient::CONTENT_PREFIX . '/uploads/content';

    /** @var string F4's prefix when the reservation names none (`<prefix>/<partNumber>`) */
    public const string DEFAULT_PART_PATH_PREFIX = DriveServiceClient::CONTENT_PREFIX . '/uploads/parts';

    /** @var string[] Fields of a reservation that are the host's alone: removed before a reservation reaches a browser */
    public const array HOST_ONLY_RESERVATION_FIELDS = ['uploadUrl', 'partUploadUrlPrefix', 'uploadToken'];

    /**
     * The byte route and upload token of an own-drive upload, asked again from F2 under the current context (a blob
     * the caller may not write answers 404 / 403 there). A completed or given-up upload (F2 answers `isContentKnown`
     * without a token) is 409 `UPLOAD_COMPLETED`, the answer F3 gives to a PUT after the completion.
     *
     * @throws DriveServiceConflictException the upload is no longer open
     * @throws Exception
     */
    public function findUploadTarget(int $driveBlobId, ?int $partNumber = null): DriveUploadTarget
    {
        $driveServiceResponse = $this->getDriveServiceClient()->requestJson(
            'POST',
            '/uploads/' . $driveBlobId . '/parts',
            [],
            ['partNumbers' => $partNumber !== null ? [$partNumber] : []]
        );
        $reservation = $driveServiceResponse->get('reservation');
        $reservation = $reservation instanceof stdClass ? $reservation : new stdClass();
        if (($reservation->isContentKnown ?? false) === true) {
            throw DriveServiceConflictException::fromServiceAnswer(
                409,
                'This upload is complete or gone; reserve a new one.',
                DriveServiceConflictException::REASON_UPLOAD_COMPLETED
            );
        }
        return static::buildUploadTarget($reservation, $partNumber);
    }

    /**
     * The byte route and upload token of a reservation the host holds (K9 / K17 of an EXTERNAL space, F1 / F2)
     *
     * @throws BadRequestException
     */
    public function findUploadTargetOfReservation(DriveUploadReservation $driveUploadReservation, ?int $partNumber = null): DriveUploadTarget
    {
        $reservation = new stdClass();
        foreach (self::HOST_ONLY_RESERVATION_FIELDS as $fieldName) {
            $reservation->$fieldName = $driveUploadReservation->$fieldName ?? null;
        }
        return static::buildUploadTarget($reservation, $partNumber);
    }

    /**
     * THE upload byte step: streams the browser's request body (never read into memory, never buffered twice) to F3 or
     * F4 with the credential, `X-Drive-Token` and the browser's `Content-Length` / `Content-MD5`. The answer is the
     * service's `DriveUploadBytesResponseDto` (`driveBlobId`, `partNumber`, `sizeBytes`, `etag`).
     *
     * @throws BadRequestException without a `Content-Length`
     * @throws Exception the service's refusal (400 MD5 mismatch, 403 token, …)
     */
    public function sendRequestBody(Request $request, string $bytePath, string $uploadToken): DriveServiceResponse
    {
        $contentLength = static::requireContentLength($request);
        $headers = [];
        $contentMd5 = $request->headers->get('Content-MD5');
        if ($contentMd5 !== null && $contentMd5 !== '') {
            $headers['Content-MD5'] = $contentMd5;
        }
        return $this->getDriveServiceClient()->sendBytes('PUT', $bytePath, $request->getContent(true), $uploadToken, $contentLength, $headers);
    }

    /** A reservation as the browser sees it: without the service's byte routes and the upload token */
    public static function stripHostOnlyFields(?DriveUploadReservation $driveUploadReservation): ?DriveUploadReservation
    {
        if ($driveUploadReservation === null) {
            return null;
        }
        foreach (self::HOST_ONLY_RESERVATION_FIELDS as $fieldName) {
            if (property_exists($driveUploadReservation, $fieldName)) {
                $driveUploadReservation->$fieldName = null;
            }
        }
        return $driveUploadReservation;
    }

    /**
     * @throws BadRequestException
     */
    public static function requireContentLength(Request $request): int
    {
        $contentLength = $request->headers->get('Content-Length');
        if ($contentLength === null || !ctype_digit((string)$contentLength)) {
            throw new BadRequestException('Send the bytes with a Content-Length header.');
        }
        return (int)$contentLength;
    }

    /**
     * @throws BadRequestException
     */
    protected static function buildUploadTarget(stdClass $reservation, ?int $partNumber): DriveUploadTarget
    {
        $uploadToken = isset($reservation->uploadToken) && is_string($reservation->uploadToken) ? $reservation->uploadToken : '';
        if ($uploadToken === '') {
            throw new BadRequestException('The upload is not open for bytes (no upload token); reserve it again.');
        }
        if ($partNumber !== null) {
            $partPathPrefix = isset($reservation->partUploadUrlPrefix) && is_string($reservation->partUploadUrlPrefix) && $reservation->partUploadUrlPrefix !== ''
                ? $reservation->partUploadUrlPrefix : self::DEFAULT_PART_PATH_PREFIX;
            return DriveUploadTarget::create(rtrim($partPathPrefix, '/') . '/' . $partNumber, $uploadToken);
        }
        $contentPath = isset($reservation->uploadUrl) && is_string($reservation->uploadUrl) && $reservation->uploadUrl !== ''
            ? $reservation->uploadUrl : self::DEFAULT_CONTENT_PATH;
        return DriveUploadTarget::create($contentPath, $uploadToken);
    }

    protected function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
