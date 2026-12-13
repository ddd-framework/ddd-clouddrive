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
use ReflectionMethod;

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
        return $this->mintContentUrlWithPrincipals(null, $driveNodeId, $driveFileVersionId, $purpose, $expiresAt);
    }

    /** {@see mintContentUrl()} for the principals of a whole list ({@see buildContentTokenPrincipals()}) */
    protected function mintContentUrlWithPrincipals(?DriveContentToken $contentTokenPrincipals, int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): string
    {
        return $this->mintContentUrlOfToken($this->buildContentTokenOfUrl($contentTokenPrincipals, $driveNodeId, $driveFileVersionId, $purpose, $expiresAt));
    }

    /**
     * The host's URL of a preview of a version (`THUMBNAIL`, `TILE`, `PREVIEW`, {@see DriveContentToken::DERIVATIVE_KINDS})
     * for the signed-in account and the current audience, valid until the end of its window
     * ({@see findPreviewUrlExpiresAt()}): the same URL for half the window, so a browser serves it from its cache
     */
    public function mintPreviewUrl(int $driveNodeId, int $driveFileVersionId, string $derivativeKind, ?int $now = null): string
    {
        return $this->mintPreviewUrlWithPrincipals(null, $driveNodeId, $driveFileVersionId, $derivativeKind, $now);
    }

    /** {@see mintPreviewUrl()} for the principals of a whole list ({@see buildContentTokenPrincipals()}) */
    protected function mintPreviewUrlWithPrincipals(?DriveContentToken $contentTokenPrincipals, int $driveNodeId, int $driveFileVersionId, string $derivativeKind, ?int $now = null): string
    {
        $driveContentToken = $this->buildContentTokenOfUrl($contentTokenPrincipals, $driveNodeId, $driveFileVersionId, DriveContentGrant::PURPOSE_THUMBNAIL, $this->findPreviewUrlExpiresAt($now));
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
        return $this->buildContentTokenWithPrincipals($this->buildContentTokenPrincipals(), $driveNodeId, $driveFileVersionId, $purpose, $expiresAt);
    }

    /**
     * Who the host's content tokens of this call are for: the signed-in account, the current audience, the account it
     * acts on behalf of and the acting account (a token without node, version and purpose). Each of them builds the
     * host's call context ({@see \DDD\Domain\CloudDrive\Services\DriveCallContextProvider::buildCallContext()}), so a list resolves them once for all
     * its URLs ({@see applyToListItems()}, {@see applyToFileCards()}) instead of once per URL.
     */
    protected function buildContentTokenPrincipals(): DriveContentToken
    {
        $driveCallContextsService = $this->getDriveCallContextsService();
        $contentTokenPrincipals = new DriveContentToken();
        $contentTokenPrincipals->accountId = $this->findCurrentAccountId();
        $contentTokenPrincipals->audience = $driveCallContextsService->getCurrentAudience();
        $contentTokenPrincipals->onBehalfOfAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findOnBehalfOfPrincipalKey());
        $actingAccountId = DriveCallContext::accountIdOfPrincipalKey($driveCallContextsService->findActingPrincipalKey());
        // impersonation: the staff member acts with the signed-in account's rights
        $contentTokenPrincipals->actingAccountId = $actingAccountId !== null && $actingAccountId !== $contentTokenPrincipals->accountId ? $actingAccountId : null;
        return $contentTokenPrincipals;
    }

    /**
     * The principals a list mints its URLs with ({@see buildContentTokenPrincipals()}, once for the list); null when
     * this class overrides {@see buildContentToken()}: then every token is built by that override, as before
     */
    protected function findContentTokenPrincipalsOfList(): ?DriveContentToken
    {
        return $this->isContentTokenBuildOverridden() ? null : $this->buildContentTokenPrincipals();
    }

    /**
     * The token of one URL: with principals of the list (the fast path, {@see buildContentTokenWithPrincipals()}),
     * else, and always where this class overrides {@see buildContentToken()}, through {@see buildContentToken()}
     */
    protected function buildContentTokenOfUrl(?DriveContentToken $contentTokenPrincipals, int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): DriveContentToken
    {
        if ($contentTokenPrincipals === null || $this->isContentTokenBuildOverridden()) {
            return $this->buildContentToken($driveNodeId, $driveFileVersionId, $purpose, $expiresAt);
        }
        return $this->buildContentTokenWithPrincipals($contentTokenPrincipals, $driveNodeId, $driveFileVersionId, $purpose, $expiresAt);
    }

    /**
     * Whether a subclass overrides {@see buildContentToken()} (claims added or restricted there): its lists then take
     * the per-URL path through the override. A host that wants the fast path moves its override to
     * {@see buildContentTokenWithPrincipals()} (and {@see buildContentTokenPrincipals()} for who the token is for)
     */
    protected function isContentTokenBuildOverridden(): bool
    {
        return (new ReflectionMethod($this, 'buildContentToken'))->getDeclaringClass()->getName() !== self::class;
    }

    /** {@see buildContentToken()} for principals resolved before ({@see buildContentTokenPrincipals()}) */
    protected function buildContentTokenWithPrincipals(DriveContentToken $contentTokenPrincipals, int $driveNodeId, ?int $driveFileVersionId, string $purpose, ?int $expiresAt = null): DriveContentToken
    {
        $driveContentToken = new DriveContentToken();
        $driveContentToken->driveNodeId = $driveNodeId;
        $driveContentToken->driveFileVersionId = $driveFileVersionId ?? 0;
        $driveContentToken->purpose = $purpose;
        $driveContentToken->accountId = $contentTokenPrincipals->accountId;
        $driveContentToken->audience = $contentTokenPrincipals->audience;
        $driveContentToken->onBehalfOfAccountId = $contentTokenPrincipals->onBehalfOfAccountId;
        $driveContentToken->actingAccountId = $contentTokenPrincipals->actingAccountId;
        $driveContentToken->expiresAt = $expiresAt ?? (time() + $this->getDriveContentTokensService()->getTokenLifetimeSeconds());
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
     * the 320 px preview and `tileUrl` / `previewUrl` are set; otherwise the original as before. Who the tokens are for
     * is resolved once for the list ({@see buildContentTokenPrincipals()})
     */
    public function applyToListItems(?DriveNodeListItems $driveNodeListItems): void
    {
        if ($driveNodeListItems === null) {
            return;
        }
        $contentTokenPrincipals = null;
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            if (!static::isListItemWithoutUrls($driveNodeListItem)) {
                $contentTokenPrincipals ??= $this->findContentTokenPrincipalsOfList();
                $this->applyToListItemWithPrincipals($driveNodeListItem, $contentTokenPrincipals);
            }
        }
    }

    public function applyToListItem(?DriveNodeListItem $driveNodeListItem): void
    {
        if ($driveNodeListItem === null || static::isListItemWithoutUrls($driveNodeListItem)) {
            return;
        }
        $this->applyToListItemWithPrincipals($driveNodeListItem, null);
    }

    /** {@see applyToListItem()} for principals resolved before ({@see buildContentTokenPrincipals()}) */
    protected function applyToListItemWithPrincipals(DriveNodeListItem $driveNodeListItem, ?DriveContentToken $contentTokenPrincipals): void
    {
        if (static::isListItemWithoutUrls($driveNodeListItem)) {
            return;
        }
        if ($this->applyPreviewUrlsToListItemWithPrincipals($driveNodeListItem, $contentTokenPrincipals)) {
            return;
        }
        if ($driveNodeListItem->scanStatus !== self::SCAN_STATUS_CLEAN || !UntrustedContentHeaders::isInlineContentType($driveNodeListItem->contentType)) {
            return;
        }
        $driveNodeListItem->thumbnailUrl = $this->mintContentUrlWithPrincipals($contentTokenPrincipals, $driveNodeListItem->id, null, DriveContentGrant::PURPOSE_THUMBNAIL);
    }

    /** A folder, or a file whose thumbnail URL is set already: the list item gets no URL */
    protected static function isListItemWithoutUrls(DriveNodeListItem $driveNodeListItem): bool
    {
        return ($driveNodeListItem->thumbnailUrl ?? null) !== null || $driveNodeListItem->nodeType !== DriveNode::NODE_TYPE_FILE;
    }

    /**
     * The preview URLs of a list item whose previews are READY: `tileUrl` (TILE), `previewUrl` (PREVIEW) and, for a
     * JPEG, PNG, GIF or WebP, `thumbnailUrl` (THUMBNAIL), each for the READY kinds only. A HEIC or SVG picture gets no
     * `thumbnailUrl` from its previews: a screen takes a thumbnail as "the browser shows this file" and would open its
     * original inline. False (no thumbnail set) for any other item
     */
    public function applyPreviewUrlsToListItem(DriveNodeListItem $driveNodeListItem): bool
    {
        if (!static::hasReadyPreviews($driveNodeListItem->previewState, $driveNodeListItem->previewVersionId, $driveNodeListItem->previewKinds)) {
            return false;
        }
        return $this->applyPreviewUrlsToListItemWithPrincipals($driveNodeListItem, null);
    }

    /** {@see applyPreviewUrlsToListItem()} for principals resolved before ({@see buildContentTokenPrincipals()}) */
    protected function applyPreviewUrlsToListItemWithPrincipals(DriveNodeListItem $driveNodeListItem, ?DriveContentToken $contentTokenPrincipals): bool
    {
        if (!static::hasReadyPreviews($driveNodeListItem->previewState, $driveNodeListItem->previewVersionId, $driveNodeListItem->previewKinds)) {
            return false;
        }
        $now = time();
        $previewKinds = $driveNodeListItem->previewKinds;
        if (in_array(DriveContentToken::DERIVATIVE_THUMBNAIL, $previewKinds, true) && UntrustedContentHeaders::isInlineContentType($driveNodeListItem->contentType)) {
            $driveNodeListItem->thumbnailUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_THUMBNAIL, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_TILE, $previewKinds, true)) {
            $driveNodeListItem->tileUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_TILE, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_PREVIEW, $previewKinds, true)) {
            $driveNodeListItem->previewUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeListItem->id, $driveNodeListItem->previewVersionId, DriveContentToken::DERIVATIVE_PREVIEW, $now);
        }
        return ($driveNodeListItem->thumbnailUrl ?? null) !== null;
    }

    /**
     * Whether an item's previews are made: READY, with the version they belong to and at least one kind
     *
     * @param string[]|null $previewKinds
     */
    protected static function hasReadyPreviews(?string $previewState, ?int $previewVersionId, ?array $previewKinds): bool
    {
        return $previewState === self::PREVIEW_STATE_READY && $previewVersionId !== null && $previewKinds !== null && $previewKinds !== [];
    }

    /** Download, inline and thumbnail URLs of every readable file card, and the deep link of every card */
    public function applyToFileCards(?DriveFileCards $driveFileCards): void
    {
        if ($driveFileCards === null) {
            return;
        }
        $contentTokenPrincipals = null;
        foreach ($driveFileCards->getElements() as $driveFileCard) {
            $contentTokenPrincipals ??= static::isFileCardWithContentUrls($driveFileCard) ? $this->findContentTokenPrincipalsOfList() : null;
            $this->applyToFileCardWithPrincipals($driveFileCard, $contentTokenPrincipals);
        }
    }

    public function applyToFileCard(DriveFileCard $driveFileCard): void
    {
        $this->applyToFileCardWithPrincipals($driveFileCard, null);
    }

    /**
     * {@see applyToFileCard()} for principals resolved before ({@see buildContentTokenPrincipals()}); null: each token
     * through {@see buildContentToken()}
     */
    protected function applyToFileCardWithPrincipals(DriveFileCard $driveFileCard, ?DriveContentToken $contentTokenPrincipals): void
    {
        $driveNodeId = static::findNodeIdOfFileCard($driveFileCard);
        if ($driveNodeId === null) {
            return;
        }
        $driveFileCard->adminLink ??= $this->buildAdminLink($driveFileCard->driveSpaceId, $driveNodeId, $driveFileCard->isFolder ? $driveNodeId : null, $driveFileCard->path);
        if (!static::isFileCardWithContentUrls($driveFileCard)) {
            return;
        }
        $expiresAt = time() + $this->getDriveContentTokensService()->getTokenLifetimeSeconds();
        $driveFileCard->downloadUrl = $this->mintContentUrlWithPrincipals($contentTokenPrincipals, $driveNodeId, null, DriveContentGrant::PURPOSE_DOWNLOAD, $expiresAt);
        $driveFileCard->inlineUrl = $this->mintContentUrlWithPrincipals($contentTokenPrincipals, $driveNodeId, null, DriveContentGrant::PURPOSE_INLINE, $expiresAt);
        $driveFileCard->urlsExpireAt = DateTime::fromTimestamp($expiresAt);
        if (UntrustedContentHeaders::isInlineContentType($driveFileCard->contentType)) {
            $driveFileCard->thumbnailUrl = $driveFileCard->inlineUrl;
        }
        $this->applyPreviewUrlsToFileCardWithPrincipals($driveFileCard, $driveNodeId, $contentTokenPrincipals);
    }

    /** The node id of a card's reference `drive/<id>`; null for any other reference */
    protected static function findNodeIdOfFileCard(DriveFileCard $driveFileCard): ?int
    {
        return preg_match('#^drive/(\d+)$#', $driveFileCard->reference, $referenceMatches) === 1 ? (int)$referenceMatches[1] : null;
    }

    /** A readable file card of the drive without its URLs yet: it gets download, inline and preview URLs */
    protected static function isFileCardWithContentUrls(DriveFileCard $driveFileCard): bool
    {
        return static::findNodeIdOfFileCard($driveFileCard) !== null && !$driveFileCard->isFolder
            && !in_array($driveFileCard->state, self::CARD_STATES_WITHOUT_CONTENT, true) && $driveFileCard->downloadUrl === null;
    }

    /**
     * The preview URLs of a file card whose previews are READY, as {@see applyPreviewUrlsToListItem()}: the thumbnail
     * becomes the 320 px preview (JPEG, PNG, GIF, WebP only), `tileUrl` / `previewUrl` the 960 / 2048 px ones
     */
    public function applyPreviewUrlsToFileCard(DriveFileCard $driveFileCard, int $driveNodeId): void
    {
        if (!static::hasReadyPreviews($driveFileCard->previewState, $driveFileCard->previewVersionId, $driveFileCard->previewKinds)) {
            return;
        }
        $this->applyPreviewUrlsToFileCardWithPrincipals($driveFileCard, $driveNodeId, null);
    }

    /** {@see applyPreviewUrlsToFileCard()} for principals resolved before ({@see buildContentTokenPrincipals()}) */
    protected function applyPreviewUrlsToFileCardWithPrincipals(DriveFileCard $driveFileCard, int $driveNodeId, ?DriveContentToken $contentTokenPrincipals): void
    {
        if (!static::hasReadyPreviews($driveFileCard->previewState, $driveFileCard->previewVersionId, $driveFileCard->previewKinds)) {
            return;
        }
        $now = time();
        $previewKinds = $driveFileCard->previewKinds;
        if (in_array(DriveContentToken::DERIVATIVE_THUMBNAIL, $previewKinds, true) && UntrustedContentHeaders::isInlineContentType($driveFileCard->contentType)) {
            $driveFileCard->thumbnailUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_THUMBNAIL, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_TILE, $previewKinds, true)) {
            $driveFileCard->tileUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_TILE, $now);
        }
        if (in_array(DriveContentToken::DERIVATIVE_PREVIEW, $previewKinds, true)) {
            $driveFileCard->previewUrl = $this->mintPreviewUrlWithPrincipals($contentTokenPrincipals, $driveNodeId, $driveFileCard->previewVersionId, DriveContentToken::DERIVATIVE_PREVIEW, $now);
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
