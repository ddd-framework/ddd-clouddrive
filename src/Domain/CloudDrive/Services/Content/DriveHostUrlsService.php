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

    /** @var string The previews of a list item are made ({@see DriveNodeListItem::$previewState}) */
    public const string PREVIEW_STATE_READY = 'READY';

    public const int DEFAULT_PREVIEW_URL_WINDOW_SECONDS = 3600;

    /** @var int The shortest window of a preview URL (`content.previewUrlWindowSeconds`) */
    public const int MIN_PREVIEW_URL_WINDOW_SECONDS = 120;

    /**
     * The host's content URL of a version (null or 0 = the current released version at fetch time) for a purpose,
     * for the signed-in account and the current audience; valid for `transfer.tokenLifetimeSeconds`
     */
    public function mintContentUrl(int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): string
    {
        return $this->mintContentUrlOfToken($this->buildContentToken($driveNodeId, $driveFileVersionId, $purpose, $expiresAt));
    }

    /**
     * The host's URL of a preview of a version (`THUMBNAIL`, `TILE`, `PREVIEW`, {@see DriveContentToken::DERIVATIVE_KINDS})
     * for the signed-in account and the current audience, valid until the end of its window
     * ({@see findPreviewUrlExpiresAt()}): the same URL for half the window, so a browser serves it from its cache
     */
    public function mintPreviewUrl(int $driveNodeId, int $driveFileVersionId, string $derivativeKind, ?int $now = null): string
    {
        $driveContentToken = $this->buildContentToken($driveNodeId, $driveFileVersionId, DriveContentGrant::PURPOSE_THUMBNAIL, $this->findPreviewUrlExpiresAt($now));
        $driveContentToken->derivativeKind = $derivativeKind;
        return $this->mintContentUrlOfToken($driveContentToken);
    }

    /**
     * The end of the window of a preview URL made now: the window (`content.previewUrlWindowSeconds`) moves in steps of
     * half of it, and a URL lives from its step's start for the window plus one step, so it stays valid at least one
     * window after it was made and is the same URL during its step
     */
    public function findPreviewUrlExpiresAt(?int $now = null): int
    {
        $previewUrlWindowSeconds = $this->getPreviewUrlWindowSeconds();
        $stepSeconds = intdiv($previewUrlWindowSeconds, 2);
        $now ??= time();
        return intdiv($now, $stepSeconds) * $stepSeconds + $previewUrlWindowSeconds + $stepSeconds;
    }

    /** `CloudDrive.settings.content.previewUrlWindowSeconds` (default 3600, at least 120) */
    public function getPreviewUrlWindowSeconds(): int
    {
        $previewUrlWindowSeconds = Config::get('CloudDrive.settings.content.previewUrlWindowSeconds');
        return max(self::MIN_PREVIEW_URL_WINDOW_SECONDS, is_numeric($previewUrlWindowSeconds) ? (int)$previewUrlWindowSeconds : self::DEFAULT_PREVIEW_URL_WINDOW_SECONDS);
    }

    /** The token of a content URL for the signed-in account, the current audience and the acting account */
    protected function buildContentToken(int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): DriveContentToken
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
        return $driveContentToken;
    }

    protected function mintContentUrlOfToken(DriveContentToken $driveContentToken): string
    {
        $driveContentTokensService = $this->getDriveContentTokensService();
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
     * the rights and the variant rule again. With READY previews ({@see applyPreviewUrlsToListItem()}) the thumbnail is
     * the 320 px preview and `tileUrl` / `previewUrl` are set; otherwise the original as before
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
        if ($this->applyPreviewUrlsToListItem($driveNodeListItem)) {
            return;
        }
        if ($driveNodeListItem->scanStatus !== self::SCAN_STATUS_CLEAN || !UntrustedContentHeaders::isInlineContentType($driveNodeListItem->contentType)) {
            return;
        }
        $driveNodeListItem->thumbnailUrl = $this->mintContentUrl($driveNodeListItem->id, null, DriveContentGrant::PURPOSE_THUMBNAIL);
    }

    /**
     * The preview URLs of a list item whose previews are READY: `tileUrl` (TILE), `previewUrl` (PREVIEW) and, for a
     * JPEG, PNG, GIF or WebP, `thumbnailUrl` (THUMBNAIL), each for the READY kinds only. A HEIC or SVG picture gets no
     * `thumbnailUrl` from its previews: a screen takes a thumbnail as "the browser shows this file" and would open its
     * original inline. False (no thumbnail set) for any other item
     */
    public function applyPreviewUrlsToListItem(DriveNodeListItem $driveNodeListItem): bool
    {
        if ($driveNodeListItem->previewState !== self::PREVIEW_STATE_READY || $driveNodeListItem->previewVersionId === null || $driveNodeListItem->previewKinds === []) {
            return false;
        }
        $now = time();
        $previewKinds = $driveNodeListItem->previewKinds;
        if (in_array(DriveContentToken::DERIVATIVE_THUMBNAIL, $previewKinds, true) && UntrustedContentHeaders::isInlineContentType($driveNodeListItem->contentType)) {
            $driveNodeListItem->thumbnailUrl = $this->mintPreviewUrl($driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_THUMBNAIL, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_TILE, $previewKinds, true)) {
            $driveNodeListItem->tileUrl = $this->mintPreviewUrl($driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_TILE, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_PREVIEW, $previewKinds, true)) {
            $driveNodeListItem->previewUrl = $this->mintPreviewUrl($driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_PREVIEW, $now);
        }
        return ($driveNodeListItem->thumbnailUrl ?? null) !== null;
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
        $this->applyPreviewUrlsToFileCard($driveFileCard, $driveNodeId);
    }

    /**
     * The preview URLs of a file card whose previews are READY, as {@see applyPreviewUrlsToListItem()}: the thumbnail
     * becomes the 320 px preview (JPEG, PNG, GIF, WebP only), `tileUrl` / `previewUrl` the 960 / 2048 px ones
     */
    public function applyPreviewUrlsToFileCard(DriveFileCard $driveFileCard, int $driveNodeId): void
    {
        if ($driveFileCard->previewState !== self::PREVIEW_STATE_READY || $driveFileCard->previewVersionId === null || $driveFileCard->previewKinds === []) {
            return;
        }
        $now = time();
        $previewKinds = $driveFileCard->previewKinds;
        if (in_array(DriveContentToken::DERIVATIVE_THUMBNAIL, $previewKinds, true) && UntrustedContentHeaders::isInlineContentType($driveFileCard->contentType)) {
            $driveFileCard->thumbnailUrl = $this->mintPreviewUrl($driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_THUMBNAIL, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_TILE, $previewKinds, true)) {
            $driveFileCard->tileUrl = $this->mintPreviewUrl($driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_TILE, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_PREVIEW, $previewKinds, true)) {
            $driveFileCard->previewUrl = $this->mintPreviewUrl($driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_PREVIEW, $now);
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
