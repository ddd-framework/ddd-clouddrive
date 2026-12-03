<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers\Anchors;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Brings the stored titles of the drive spaces a renamed record names in line with their labels
 * ({@see DriveSpaceTitlesService::refreshTitlesOfAnchor()}). A drive service failure is retried by Messenger; a message
 * without a record or of a kind the host does not rename ({@see DriveSpaceAnchorsService::getRenamableAnchorKinds()})
 * is dropped (unrecoverable). Bound to no transport: the host routes the message.
 */
#[AsMessageHandler]
class RefreshDriveSpaceTitlesHandler extends AppMessageHandler
{
    public function __invoke(RefreshDriveSpaceTitlesMessage $message): void
    {
        $this->setAuthAccountFromMessage($message);
        $anchorKind = (string)($message->anchorKind ?? '');
        $anchorId = (int)($message->anchorId ?? 0);
        $renamableAnchorKinds = $this->getDriveSpaceAnchorsService()->getRenamableAnchorKinds();
        if ($anchorKind === '' || $anchorId <= 0 || ($renamableAnchorKinds !== [] && !in_array($anchorKind, $renamableAnchorKinds, true))) {
            throw new UnrecoverableMessageHandlingException("Drive space titles: unknown record {$anchorKind} #{$anchorId}.");
        }
        $driveSpaceTitleChanges = $this->getDriveSpaceTitlesService()->refreshTitlesOfAnchor($anchorKind, $anchorId);
        foreach ($driveSpaceTitleChanges->getElements() as $driveSpaceTitleChange) {
            if ($driveSpaceTitleChange->outcome === DriveSpaceTitlesService::OUTCOME_UPDATED) {
                $this->getLogger()->info(sprintf(
                    'Drive space %d (%s of %s #%d): title "%s" → "%s"',
                    $driveSpaceTitleChange->driveSpaceId,
                    $driveSpaceTitleChange->spaceKind,
                    $anchorKind,
                    $anchorId,
                    (string)$driveSpaceTitleChange->titleBefore,
                    (string)$driveSpaceTitleChange->titleAfter
                ));
            }
        }
    }

    protected function getDriveSpaceTitlesService(): DriveSpaceTitlesService
    {
        /** @var DriveSpaceTitlesService $driveSpaceTitlesService */
        $driveSpaceTitlesService = DDDService::instance()->getService(DriveSpaceTitlesService::class);
        return $driveSpaceTitlesService;
    }

    protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
    {
        /** @var DriveSpaceAnchorsService $driveSpaceAnchorsService */
        $driveSpaceAnchorsService = DDDService::instance()->getService(DriveSpaceAnchorsService::class);
        return $driveSpaceAnchorsService;
    }
}
