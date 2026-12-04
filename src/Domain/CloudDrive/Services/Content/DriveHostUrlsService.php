<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Content;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveContentTokensService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;

/**
 * The host's URLs in the drive's answers (the service answers no URL): the content URL of a
 * grant, a file card and a list item's thumbnail (a token of the host, {@see DriveContentTokensService}, for the
 * signed-in account and the current audience), and the deep link into the host's drive screen
 * (`CloudDrive.settings.adminLinkTemplate`). Every method only fills what is empty, so calling it twice changes
 * nothing. The client services that answer grants, cards or list items to the application use it as well.
 */
class DriveHostUrlsService extends Service
{
    /** @var string The scan status of a released blob ({@see \DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob::SCAN_STATUS_CLEAN}) */
    public const string SCAN_STATUS_CLEAN = 'CLEAN';

    /** @var string[] File card states without content URLs */
    public const array CARD_STATES_WITHOUT_CONTENT = ['pending scan', 'blocked'];

    /**
     * The host's content URL of a version (null or 0 = the current released version at fetch time) for a purpose,
     * for the signed-in account and the current audience; valid for `transfer.tokenLifetimeSeconds`
     */
    public function mintContentUrl(int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): string
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = $driveNodeId;
        $driveContentToken->driveFileVersionId = $driveFileVersionId ?? 0;
        $driveContentToken->purpose = $purpose;
        $driveCallContextsService = $this->getDriveCallContextsService();
        $driveContentToken->accountId = $this->findCurrentAccountId();
        $driveContentToken->audience = $driveCallContextsService->getCurrentAudience();
        $driveContentToken->onBehalfOfAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findOnBehalfOfPrincipalKey());
        $actingAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findActingPrincipalKey());
        // impersonation: the staff member acts with the signed-in account's rights
        $driveContentToken->actingAccountId = $actingAccountId !== null && $actingAccountId !== $driveContentToken->accountId ? $actingAccountId : null;
        $driveContentToken->expiresAt = $expiresAt ?? (time() + $driveContentTokensService->getTokenLifetimeSeconds());
        return $driveContentTokensService->buildContentUrl($driveContentTokensService->createToken($driveContentToken));
    }

    /** The grant's `url` (the service answers it empty) and its `expiresAt` as the host URL's */
    public function applyToGrant(?DriveContentGrant $driveContentGrant): ?DriveContentGrant
    {
        if ($driveContentGrant === null || $driveContentGrant->url !== '' || $driveContentGrant->driveNodeId === null) {
            return $driveContentGrant;
        }
        $expiresAt = time() + $this->getDriveContentTokensService()->getTokenLifetimeSeconds();
        $driveContentGrant->url = $this->mintContentUrl($driveContentGrant->driveNodeId, $driveContentGrant->driveFileVersionId, $driveContentGrant->purpose, $expiresAt);
        $driveContentGrant->expiresAt = DateTime::fromTimestamp($expiresAt);
        return $driveContentGrant;
    }

    /**
     * The thumbnail URL of every list item that shows a released raster image (JPEG, PNG, GIF, WebP); the fetch checks
     * the rights and the variant rule again
     */
    public function applyToListItems(?DriveNodeListItems $driveNodeListItems): void
    {
        if ($driveNodeListItems === null) {
            return;
        }
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            $this->applyToListItem($driveNodeListItem);
        }
    }

    public function applyToListItem(?DriveNodeListItem $driveNodeListItem): void
    {
        if ($driveNodeListItem === null || ($driveNodeListItem->thumbnailUrl ?? null) !== null || $driveNodeListItem->nodeType !== DriveNode::NODE_TYPE_FILE) {
            return;
        }
        if ($driveNodeListItem->scanStatus !== self::SCAN_STATUS_CLEAN || !UntrustedContentHeaders::isInlineContentType($driveNodeListItem->contentType)) {
            return;
        }
        $driveNodeListItem->thumbnailUrl = $this->mintContentUrl($driveNodeListItem->id, null, DriveContentGrant::PURPOSE_THUMBNAIL);
    }

    /** Download, inline and thumbnail URLs of every readable file card, and the deep link of every card */
    public function applyToFileCards(?DriveFileCards $driveFileCards): void
    {
        if ($driveFileCards === null) {
            return;
        }
        foreach ($driveFileCards->getElements() as $driveFileCard) {
            $this->applyToFileCard($driveFileCard);
        }
    }

    public function applyToFileCard(DriveFileCard $driveFileCard): void
    {
        $driveNodeId = preg_match('#^drive/(\d+)$#', $driveFileCard->reference, $referenceMatches) === 1 ? (int)$referenceMatches[1] : null;
        if ($driveNodeId === null) {
            return;
        }
        $driveFileCard->adminLink ??= $this->buildAdminLink($driveFileCard->driveSpaceId, $driveNodeId, $driveFileCard->isFolder ? $driveNodeId : null, $driveFileCard->path);
        if ($driveFileCard->isFolder || in_array($driveFileCard->state, self::CARD_STATES_WITHOUT_CONTENT, true) || $driveFileCard->downloadUrl !== null) {
            return;
        }
        $expiresAt = time() + $this->getDriveContentTokensService()->getTokenLifetimeSeconds();
        $driveFileCard->downloadUrl = $this->mintContentUrl($driveNodeId, null, DriveContentGrant::PURPOSE_DOWNLOAD, $expiresAt);
        $driveFileCard->inlineUrl = $this->mintContentUrl($driveNodeId, null, DriveContentGrant::PURPOSE_INLINE, $expiresAt);
        $driveFileCard->urlsExpireAt = DateTime::fromTimestamp($expiresAt);
        if (UntrustedContentHeaders::isInlineContentType($driveFileCard->contentType)) {
            $driveFileCard->thumbnailUrl = $driveFileCard->inlineUrl;
        }
    }

    /**
     * The host's deep link into its drive screen (`CloudDrive.settings.adminLinkTemplate`: `{spaceId}`, `{nodeId}`,
     * `{folderNodeId}`, `{path}`); null without a template. A file links to its folder with the file opened
     * (`{folderNodeId}` its parent folder, empty when unknown); a folder (`$folderNodeId` = `$driveNodeId`) opens as the
     * folder ({@see fillAdminLinkTemplate()}).
     */
    public function buildAdminLink(int $driveSpaceId, ?int $driveNodeId, ?int $folderNodeId, string $path): ?string
    {
        $adminLinkTemplate = $this->getAdminLinkTemplate();
        if ($adminLinkTemplate === null) {
            return null;
        }
        return static::fillAdminLinkTemplate($adminLinkTemplate, $driveSpaceId, $driveNodeId, $folderNodeId, $path);
    }

    /**
     * Fills a link template: `{spaceId}`, `{nodeId}`, `{folderNodeId}` (empty when unknown) and `{path}` (the path with
     * a leading slash, URL-encoded as one value). The one rule of every deep link: a FOLDER (its node is its own
     * folder, `$folderNodeId` = `$driveNodeId`) fills `{nodeId}` empty, since a template's `{nodeId}` opens a file
     * (`file={nodeId}` would open the folder as a file that is not found); it is reached by `{folderNodeId}` and
     * `{path}`. A file fills all three.
     */
    public static function fillAdminLinkTemplate(string $adminLinkTemplate, int $driveSpaceId, ?int $driveNodeId, ?int $folderNodeId, string $path): string
    {
        $isFolder = $driveNodeId !== null && $driveNodeId === $folderNodeId;
        return strtr($adminLinkTemplate, [
            '{spaceId}' => (string)$driveSpaceId,
            '{nodeId}' => $driveNodeId !== null && !$isFolder ? (string)$driveNodeId : '',
            '{folderNodeId}' => $folderNodeId !== null ? (string)$folderNodeId : '',
            '{path}' => rawurlencode('/' . ltrim($path, '/')),
        ]);
    }

    /** The deep link of a node (a file opens in its folder, a folder as the folder); null without a template */
    public function buildAdminLinkOfNode(DriveNode $driveNode, string $path): ?string
    {
        $folderNodeId = $driveNode->isFolder() ? (int)$driveNode->id : ($driveNode->parentNodeId !== null ? (int)$driveNode->parentNodeId : null);
        return $this->buildAdminLink((int)$driveNode->driveSpaceId, (int)$driveNode->id, $folderNodeId, $path);
    }

    /** The deep link of a list item (a file links to its parent folder, a folder opens as the folder) */
    public function buildAdminLinkOfListItem(DriveNodeListItem $driveNodeListItem, string $path): ?string
    {
        $isFolder = $driveNodeListItem->nodeType === DriveNode::NODE_TYPE_FOLDER;
        return $this->buildAdminLink($driveNodeListItem->driveSpaceId, $driveNodeListItem->id, $isFolder ? $driveNodeListItem->id : $driveNodeListItem->parentNodeId, $path);
    }

    /** `CloudDrive.settings.adminLinkTemplate`, null when unset or empty */
    public function getAdminLinkTemplate(): ?string
    {
        $adminLinkTemplate = Config::get('CloudDrive.settings.adminLinkTemplate');
        return is_string($adminLinkTemplate) && trim($adminLinkTemplate) !== '' ? trim($adminLinkTemplate) : null;
    }

    /** The signed-in account a content token is made for; null without one (a command, a job) */
    protected function findCurrentAccountId(): ?int
    {
        $authAccount = AuthService::instance()->getAccount();
        return $authAccount !== null && isset($authAccount->id) ? (int)$authAccount->id : null;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
