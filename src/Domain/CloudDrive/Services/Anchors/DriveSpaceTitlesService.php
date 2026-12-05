<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Anchors;

use DDD\Domain\AI\Services\Connections\AgentConnectionDriveReleasesService;
use DDD\Domain\AI\Services\Connections\AgentConnectionsService;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\External\DriveExternalSpaces;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceTitleChange;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceTitleChanges;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveSpacesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The stored titles of anchored spaces: the label of such a space is built live from its record
 * ({@see DriveSpaceAnchorsService::resolveAnchor()}), and the package also stores it as the space's title, in the
 * host's language ({@see DriveSpaceAnchorsService::getStoredTitleLanguageCode()}), so the space stays understandable
 * once its record is gone. The title is set when the space is created ({@see DriveSpacesService::buildStoredTitleOfSpaceKey()})
 * and follows a rename of its record here:
 *
 * 1. The host's service of the record compares the columns its label reads before and after a save
 *    ({@see self::readLabelColumnsOfRecord()}, {@see self::dispatchTitleRefreshIfLabelColumnsChanged()}) or calls
 *    {@see self::dispatchTitleRefresh()} itself ("anchor X renamed").
 * 2. {@see RefreshDriveSpaceTitlesMessage} (the host routes it to a transport of small background jobs) runs
 *    {@see self::refreshTitlesOfAnchor()}: the spaces of {@see DriveSpaceAnchorsService::findSpaceKeysOfAnchor()}.
 * 3. `app:clouddrive:spaces:backfill-titles` runs {@see self::backfillTitles()} over every anchored kind and
 *    {@see self::backfillExternalDriveTitles()} over the connected drives.
 *
 * A title already right is not written. Every drive call runs as SYSTEM (job {@see self::SYSTEM_JOB}): the title is
 * the host's, whoever renamed the record.
 */
class DriveSpaceTitlesService extends Service
{
    /**
     * @var int The delay of a refresh after a rename (ms): the save's transaction is committed by then, so the worker
     * reads the new name
     */
    public const int REFRESH_DELAY_MILLISECONDS = 10000;

    /**
     * @var string The bus a refresh is dispatched on: the service id AppMessage::dispatch() uses (public in every
     * application's container; the MessageBusInterface alias is private there)
     */
    public const string MESSAGE_BUS_SERVICE_ID = 'messenger.default_bus';

    /** @var string The SYSTEM job of the title writes */
    public const string SYSTEM_JOB = 'space-titles';

    /** @var string The title was written */
    public const string OUTCOME_UPDATED = 'UPDATED';

    /** @var string The title would be written (dry run) */
    public const string OUTCOME_WOULD_UPDATE = 'WOULD_UPDATE';

    /** @var string The title is already right */
    public const string OUTCOME_UNCHANGED = 'UNCHANGED';

    /** @var string No readable record names the space (deleted, no anchor): its title stays */
    public const string OUTCOME_NO_ANCHOR = 'NO_ANCHOR';

    /**
     * Announces that a record was renamed: the titles of the spaces it names follow asynchronously
     * ({@see RefreshDriveSpaceTitlesMessage}, delayed {@see self::REFRESH_DELAY_MILLISECONDS}); the save of the record
     * never waits for the drive service. A record that names no space ({@see DriveSpaceAnchorsService::mayAnchorNameSpaces()})
     * dispatches nothing.
     */
    public function dispatchTitleRefresh(string $anchorKind, ?int $anchorId): void
    {
        if ($anchorKind === '' || $anchorId === null || $anchorId <= 0 || !$this->getDriveSpaceAnchorsService()->mayAnchorNameSpaces($anchorKind, $anchorId)) {
            return;
        }
        $this->getMessageBus()->dispatch(new RefreshDriveSpaceTitlesMessage($anchorKind, $anchorId), [new DelayStamp(static::REFRESH_DELAY_MILLISECONDS)]);
    }

    /**
     * The message bus of the application ({@see self::MESSAGE_BUS_SERVICE_ID}).
     */
    protected function getMessageBus(): MessageBusInterface
    {
        /** @var MessageBusInterface $messageBus */
        $messageBus = DDDService::instance()->getService(static::MESSAGE_BUS_SERVICE_ID);
        return $messageBus;
    }

    /**
     * The columns a label reads of a stored record, as one comparable text (e.g. the name of a World; the name and the
     * World of a campaign): read before and after a save, a difference means the label of its spaces changed. Null for
     * a record not stored yet. Identifiers are quoted for the connection's database (MariaDB or PostgreSQL). A JSON
     * value (a Translatable name) is compared by content: key order and spacing as the database writes them back do
     * not count as a change.
     *
     * @param string[] $columnNames
     */
    public function readLabelColumnsOfRecord(string $tableName, ?int $recordId, array $columnNames): ?string
    {
        if ($recordId === null || $recordId <= 0 || $columnNames === []) {
            return null;
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $quotedColumnNames = implode(', ', array_map(static fn(string $columnName): string => $connection->quoteIdentifier($columnName), $columnNames));
        $row = $connection->fetchAssociative(
            'SELECT ' . $quotedColumnNames . ' FROM ' . $connection->quoteIdentifier($tableName) . ' WHERE ' . $connection->quoteIdentifier('id') . ' = :recordId',
            ['recordId' => $recordId]
        );
        return $row === false ? null : static::buildComparableLabelColumns(array_values($row));
    }

    /**
     * The values of the label columns as one text: a value that is a JSON object or list is decoded and its keys
     * sorted at every level, so the same content gives the same text however the database stored it.
     *
     * @param array $columnValues Scalars of one row, in column order (method-local, wrapped at once)
     */
    public static function buildComparableLabelColumns(array $columnValues): string
    {
        $comparableValues = [];
        foreach ($columnValues as $columnValue) {
            $decodedValue = is_string($columnValue) && $columnValue !== '' && ($columnValue[0] === '{' || $columnValue[0] === '[')
                ? json_decode($columnValue, true)
                : null;
            $comparableValues[] = is_array($decodedValue) ? static::sortKeysRecursively($decodedValue) : $columnValue;
        }
        return (string)json_encode($comparableValues, JSON_UNESCAPED_UNICODE);
    }

    protected static function sortKeysRecursively(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $element) {
            if (is_array($element)) {
                $value[$key] = static::sortKeysRecursively($element);
            }
        }
        return $value;
    }

    /**
     * After the save of a record: dispatches the title refresh when the columns its label reads changed
     * ({@see self::readLabelColumnsOfRecord()} before the save, passed in, and after it).
     *
     * @param string[] $columnNames
     */
    public function dispatchTitleRefreshIfLabelColumnsChanged(string $anchorKind, ?int $recordId, ?string $labelColumnsBefore, string $tableName, array $columnNames): void
    {
        if ($labelColumnsBefore === null || $recordId === null) {
            return;
        }
        if ($this->readLabelColumnsOfRecord($tableName, $recordId, $columnNames) !== $labelColumnsBefore) {
            $this->dispatchTitleRefresh($anchorKind, $recordId);
        }
    }

    /**
     * Brings the stored titles of the spaces a record names ({@see DriveSpaceAnchorsService::findSpaceKeysOfAnchor()})
     * in line with their labels.
     */
    public function refreshTitlesOfAnchor(string $anchorKind, int $anchorId, bool $isDryRun = false): DriveSpaceTitleChanges
    {
        $driveSpaces = $this->findSpacesOfAnchor($anchorKind, $anchorId);
        if ($driveSpaces->count() === 0) {
            return new DriveSpaceTitleChanges();
        }
        if (!$isDryRun) {
            $this->alignAccessOfSpaces($driveSpaces);
        }
        return $this->refreshTitlesOfSpaces($driveSpaces, $isDryRun);
    }

    /**
     * Aligns the access of the spaces a record names at once, in the save of the record (the titles may follow
     * asynchronously; access must not wait for them): a record that moved between scopes (e.g. under another parent
     * record) takes its spaces along before the save returns, so nobody who lost the scope reads them meanwhile.
     * Errors of the drive service reach the caller.
     */
    public function alignAccessOfAnchor(string $anchorKind, int $anchorId): void
    {
        $driveSpaces = $this->findSpacesOfAnchor($anchorKind, $anchorId);
        if ($driveSpaces->count() > 0) {
            $this->alignAccessOfSpaces($driveSpaces);
        }
    }

    /** The spaces a record names ({@see DriveSpaceAnchorsService::findSpaceKeysOfAnchor()}, read with rights off), read as SYSTEM */
    protected function findSpacesOfAnchor(string $anchorKind, int $anchorId): DriveSpaces
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $spaceKeys = $this->getDriveSpaceAnchorsService()->findSpaceKeysOfAnchor($anchorKind, $anchorId);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if ($spaceKeys === []) {
            return new DriveSpaces();
        }
        $driveSpacesService = $this->getDriveSpacesService();
        /** @var DriveSpaces $driveSpaces */
        $driveSpaces = $driveSpacesService->runAsSystem(static::SYSTEM_JOB, $driveSpacesService->findSpacesByKeys(...), $spaceKeys);
        return $driveSpaces;
    }

    /**
     * The record of a space moved (e.g. a child record under another parent record): each space takes the scope keys
     * and the audience's write lock its record now asks for
     * ({@see DriveSpaceAnchorsService::findScopeKeysOfAnchoredSpace()},
     * {@see DriveSpaceAnchorsService::findAudienceWriteLockOfAnchoredSpace()}; null = leave it), so whoever lost the
     * record's scope loses the space and whoever gained it reads it. Keys compared as sets; written as SYSTEM, only
     * what differs.
     */
    public function alignAccessOfSpaces(DriveSpaces $driveSpaces): void
    {
        $driveSpaceAnchorsService = $this->getDriveSpaceAnchorsService();
        $driveSpacesService = $this->getDriveSpacesService();
        foreach ($driveSpaces->getElements() as $driveSpace) {
            DDDService::instance()->deactivateEntityRightsRestrictions();
            try {
                $scopeKeys = $driveSpaceAnchorsService->findScopeKeysOfAnchoredSpace($driveSpace);
                $isAudienceWriteLocked = $driveSpaceAnchorsService->findAudienceWriteLockOfAnchoredSpace($driveSpace);
            } finally {
                DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            }
            if ($scopeKeys !== null) {
                $scopeKeysAfter = array_values(array_unique(array_map('strval', $scopeKeys)));
                $scopeKeysBefore = array_values(array_unique(array_map('strval', $driveSpace->scopeKeys ?? [])));
                sort($scopeKeysAfter);
                sort($scopeKeysBefore);
                if ($scopeKeysAfter !== $scopeKeysBefore) {
                    $driveSpacesService->replaceScopeKeys($driveSpace, $scopeKeysAfter);
                    $driveSpace->scopeKeys = $scopeKeysAfter;
                }
            }
            if ($isAudienceWriteLocked !== null && $isAudienceWriteLocked !== (bool)($driveSpace->isAudienceWriteLocked ?? false)) {
                $driveSpacesService->updateSpaceLimits($driveSpace, null, null, $isAudienceWriteLocked, null);
                $driveSpace->isAudienceWriteLocked = $isAudienceWriteLocked;
            }
        }
    }

    /**
     * Every space of an anchored kind ({@see DriveSpaceAnchorsService::getAnchoredSpaceKinds()}): its stored title after
     * {@see DriveSpacesService::buildStoredTitleOfSpace()}; spaces whose record is gone keep their title. Ordered by
     * space id per anchored kind.
     */
    public function backfillTitles(bool $isDryRun): DriveSpaceTitleChanges
    {
        $driveSpacesService = $this->getDriveSpacesService();
        $driveSpaceTitleChanges = new DriveSpaceTitleChanges();
        foreach ($this->getDriveSpaceAnchorsService()->getAnchoredSpaceKinds() as $spaceKind) {
            /** @var DriveSpaces $driveSpaces */
            $driveSpaces = $driveSpacesService->runAsSystem(static::SYSTEM_JOB, $driveSpacesService->findSpacesByKind(...), $spaceKind);
            foreach ($this->refreshTitlesOfSpaces($driveSpaces, $isDryRun)->getElements() as $driveSpaceTitleChange) {
                $driveSpaceTitleChanges->add($driveSpaceTitleChange);
            }
        }
        return $driveSpaceTitleChanges;
    }

    /**
     * The spaces of connected drives (kind `externalDrive`, bound to connection and root in DriveExternalSpaces): a root
     * stored with a generic name (a shared drive's "Drive", from before ddd-agents read the drive's own name) or
     * without a kind is read once more at the provider and stored (AgentConnectionDriveReleasesService::resolveUnknownRootKinds()),
     * then the titles of the connection's spaces follow (ExternalDriveSpacesService::syncSpacesOfConnection()). A dry run
     * reads the provider and writes nothing: the line names the root's name before and after. A connection that is not
     * usable (expired, revoked) is skipped. Without ddd-agents (no connected drives) nothing.
     */
    public function backfillExternalDriveTitles(bool $isDryRun): DriveSpaceTitleChanges
    {
        if (!class_exists(AgentConnectionsService::class)) {
            // connected drives need AgentConnections of ddd-agents
            return new DriveSpaceTitleChanges();
        }
        $driveSpacesService = $this->getDriveSpacesService();
        /** @var DriveSpaces $driveSpaces */
        $driveSpaces = $driveSpacesService->runAsSystem(static::SYSTEM_JOB, $driveSpacesService->findSpacesByKind(...), DriveSpace::EXTERNAL_SPACE_KIND);
        $driveSpacesById = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $driveSpacesById[(int)$driveSpace->id] = $driveSpace;
        }
        // the host's bindings name connection and root (spaces from before 0.10 carry no key)
        $spacesByConnectionId = [];
        foreach ($this->findAllExternalSpaceBindings()->getElements() as $driveExternalSpace) {
            $driveSpace = $driveSpacesById[(int)$driveExternalSpace->driveSpaceId] ?? null;
            if ($driveSpace !== null) {
                $spacesByConnectionId[(int)$driveExternalSpace->agentConnectionId][(string)$driveExternalSpace->externalRootItemId] = $driveSpace;
            }
        }
        /** @var AgentConnectionsService $agentConnectionsService */
        $agentConnectionsService = DDDService::instance()->getService(AgentConnectionsService::class);
        /** @var AgentConnectionDriveReleasesService $agentConnectionDriveReleasesService */
        $agentConnectionDriveReleasesService = DDDService::instance()->getService(AgentConnectionDriveReleasesService::class);
        /** @var ExternalDriveSpacesService $externalDriveSpacesService */
        $externalDriveSpacesService = DDDService::instance()->getService(ExternalDriveSpacesService::class);
        $titleChanges = [];
        ksort($spacesByConnectionId);
        foreach ($spacesByConnectionId as $agentConnectionId => $spacesByRootItemId) {
            $agentConnection = $agentConnectionsService->findIgnoringRights($agentConnectionId);
            if ($agentConnection === null || !$agentConnection->isUsable()) {
                continue;
            }
            $agentConnectionDriveRoots = $agentConnectionDriveReleasesService->findRootsOfConnection($agentConnection);
            $rootNamesBefore = [];
            foreach ($agentConnectionDriveRoots->getElements() as $agentConnectionDriveRoot) {
                $rootNamesBefore[(string)$agentConnectionDriveRoot->itemId] = (string)($agentConnectionDriveRoot->itemName ?? '');
            }
            $agentConnectionDriveReleasesService->resolveUnknownRootKinds($agentConnection, $agentConnectionDriveRoots, !$isDryRun);
            if ($isDryRun) {
                foreach ($agentConnectionDriveRoots->getElements() as $agentConnectionDriveRoot) {
                    $rootItemId = (string)$agentConnectionDriveRoot->itemId;
                    $driveSpace = $spacesByRootItemId[$rootItemId] ?? null;
                    $rootNameAfter = (string)($agentConnectionDriveRoot->itemName ?? '');
                    if ($driveSpace === null) {
                        continue;
                    }
                    $titleChanges[] = DriveSpaceTitleChange::create(
                        (int)$driveSpace->id,
                        DriveSpace::EXTERNAL_SPACE_KIND,
                        ($driveSpace->title ?? '') . ' [root ' . ($rootNamesBefore[$rootItemId] ?? '') . ']',
                        '[root ' . $rootNameAfter . ']',
                        $rootNameAfter !== ($rootNamesBefore[$rootItemId] ?? '') ? static::OUTCOME_WOULD_UPDATE : static::OUTCOME_UNCHANGED
                    );
                }
                continue;
            }
            $syncedSpacesById = [];
            foreach ($externalDriveSpacesService->syncSpacesOfConnection($agentConnection)->getElements() as $syncedSpace) {
                $syncedSpacesById[(int)$syncedSpace->id] = $syncedSpace;
            }
            foreach ($spacesByRootItemId as $driveSpace) {
                $titleBefore = $driveSpace->title ?? null;
                $titleAfter = isset($syncedSpacesById[(int)$driveSpace->id]) ? ($syncedSpacesById[(int)$driveSpace->id]->title ?? null) : $titleBefore;
                $titleChanges[] = DriveSpaceTitleChange::create(
                    (int)$driveSpace->id,
                    DriveSpace::EXTERNAL_SPACE_KIND,
                    $titleBefore,
                    $titleAfter,
                    $titleAfter !== $titleBefore ? static::OUTCOME_UPDATED : static::OUTCOME_UNCHANGED
                );
            }
        }
        return $this->buildTitleChangesBySpaceId($titleChanges);
    }

    /** Brings the stored title of one space in line with its label (a dry run writes nothing) */
    public function refreshTitleOfSpace(DriveSpace $driveSpace, bool $isDryRun = false): DriveSpaceTitleChange
    {
        $driveSpacesService = $this->getDriveSpacesService();
        $titleBefore = $driveSpace->title ?? null;
        $titleAfter = $driveSpacesService->buildStoredTitleOfSpace($driveSpace);
        $outcome = match (true) {
            $titleAfter === null => static::OUTCOME_NO_ANCHOR,
            $titleAfter === $titleBefore => static::OUTCOME_UNCHANGED,
            $isDryRun => static::OUTCOME_WOULD_UPDATE,
            default => static::OUTCOME_UPDATED,
        };
        if ($outcome === static::OUTCOME_UPDATED) {
            $driveSpacesService->updateStoredTitle($driveSpace, (string)$titleAfter);
        }
        return DriveSpaceTitleChange::create((int)$driveSpace->id, (string)($driveSpace->spaceKind ?? ''), $titleBefore, $titleAfter ?? $titleBefore, $outcome);
    }

    /** {@see self::refreshTitleOfSpace()} for each space, by space id */
    protected function refreshTitlesOfSpaces(DriveSpaces $driveSpaces, bool $isDryRun): DriveSpaceTitleChanges
    {
        $titleChanges = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $titleChanges[] = $this->refreshTitleOfSpace($driveSpace, $isDryRun);
        }
        return $this->buildTitleChangesBySpaceId($titleChanges);
    }

    /**
     * The title changes of a run as a set ordered by space id
     *
     * @param DriveSpaceTitleChange[] $titleChanges the method's own list, wrapped here
     */
    protected function buildTitleChangesBySpaceId(array $titleChanges): DriveSpaceTitleChanges
    {
        usort($titleChanges, [DriveSpaceTitleChange::class, 'compareBySpaceId']);
        $driveSpaceTitleChanges = new DriveSpaceTitleChanges();
        foreach ($titleChanges as $driveSpaceTitleChange) {
            $driveSpaceTitleChanges->add($driveSpaceTitleChange);
        }
        return $driveSpaceTitleChanges;
    }

    /** Every binding of a connected drive's space (host table DriveExternalSpaces), rights off */
    protected function findAllExternalSpaceBindings(): DriveExternalSpaces
    {
        $repository = DriveExternalSpaces::getRepoClassInstance();
        $queryBuilder = $repository::createQueryBuilder(true);
        $queryBuilder->orderBy($repository::getBaseModelAlias() . '.id', 'ASC');
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveExternalSpaces = $repository->find($queryBuilder, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveExternalSpaces instanceof DriveExternalSpaces ? $driveExternalSpaces : DriveExternalSpaces::newInstance();
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveSpaceAnchorsService(): DriveSpaceAnchorsService
    {
        /** @var DriveSpaceAnchorsService $driveSpaceAnchorsService */
        $driveSpaceAnchorsService = DDDService::instance()->getService(DriveSpaceAnchorsService::class);
        return $driveSpaceAnchorsService;
    }
}
