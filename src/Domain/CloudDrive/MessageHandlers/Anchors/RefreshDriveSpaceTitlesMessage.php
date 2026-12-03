<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers\Anchors;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessage;

/**
 * A record that names drive spaces was renamed: their stored titles follow
 * ({@see \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceTitlesService::refreshTitlesOfAnchor()}). Rare, a few drive
 * calls each: the host routes it to a transport of small background jobs in its messenger.yaml (without a route it
 * runs synchronously in the request that renamed the record).
 */
class RefreshDriveSpaceTitlesMessage extends AppMessage
{
    public static string $messageHandler = RefreshDriveSpaceTitlesHandler::class;

    /** @var string|null The host's anchor kind (DriveSpaceAnchor::$anchorKind, e.g. PERSON or the host's WORLD) */
    public ?string $anchorKind = null;

    /** @var int|null The id of the renamed record */
    public ?int $anchorId = null;

    public function __construct(?string $anchorKind = null, ?int $anchorId = null)
    {
        parent::__construct();
        $this->anchorKind = $anchorKind;
        $this->anchorId = $anchorId;
    }
}
