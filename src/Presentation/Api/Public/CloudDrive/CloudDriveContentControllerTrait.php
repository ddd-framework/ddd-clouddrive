<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Public\CloudDrive;

use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Presentation\Api\Public\CloudDrive\Dtos\DriveContentStreamRequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The host's content URLs of the drive (downloads, previews, thumbnails): every byte passes the
 * host's backend, never a link of the drive service. The URL carries the host's own signed, short-lived token instead
 * of a session, so it works in `<img>`, `<video>` and a plain link; on every fetch (every range request too) the host
 * asks the service for a fresh delivery under the token account's current rights, then streams it
 * (`CloudDrive.settings.content.deliveryMode` `stream`) or hands it to its nginx (`x-accel`,
 * {@see DriveContentStreamsService}).
 *
 * Mount it on a path WITHOUT authentication (the token is the authorisation) and point
 * `CloudDrive.settings.transfer.contentUrlPrefix` at the full path it answers on (default `/api/public/drive/content`),
 * e.g. in the application's public controllers (prefixed `/api/public` by the host's routing):
 * `#[Route('/drive/content')] class DriveContentController extends HttpController { use CloudDriveContentControllerTrait; }`.
 */
trait CloudDriveContentControllerTrait
{
    /**
     * The content of a host content URL (GET and HEAD; `Range`, `If-Range`, `If-None-Match`, `If-Modified-Since`
     * answer 206 / 304 / 416 as the service does).
     *
     * @throws ForbiddenException an invalid (`TOKEN_INVALID`) or expired (`TOKEN_EXPIRED`) link, revoked rights, a file no longer released
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    #[Get('/{contentToken}', requirements: ['contentToken' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+'])]
    #[Summary('DriveContent Stream')]
    public function streamDriveContent(
        DriveContentStreamRequestDto $requestDto,
        Request $request,
        DriveContentStreamsService $driveContentStreamsService
    ): Response {
        return $driveContentStreamsService->createContentStreamResponse($requestDto->contentToken, $request);
    }
}
