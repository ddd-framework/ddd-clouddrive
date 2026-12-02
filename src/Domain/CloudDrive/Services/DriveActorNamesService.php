<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\Base\Entities\ObjectSet;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * Names beside the principal keys of the drive service's answers (contract decision 2): the service knows no names, so
 * the client fills every `…Name` next to a `…PrincipalKey` in one batch per answer — list items (creator, who trashed),
 * history entries (actor, for whom), version items (author, for whom) and copy origins (who copied).
 *
 * The audience decides what a reader sees: {@see self::buildActorDisplayName()} is the host's hook (a host may show
 * its staff under the host's name to partners). For the SHARED audience the principal keys are removed from the answer after the
 * names are set: a partner reads names, never the host's account keys.
 *
 * Plain names come from {@see self::findAccountDisplayNames()} (default: the host's
 * `DriveNodesService::findAccountDisplayNames()` override, none in the package).
 */
class DriveActorNamesService extends Service
{
    /** @var array<string, string> property holding a principal key → property holding its name */
    public const array NAME_PROPERTIES = [
        'createdByPrincipalKey' => 'createdByName',
        'createdOnBehalfOfPrincipalKey' => 'createdOnBehalfOfName',
        'trashedByPrincipalKey' => 'trashedByName',
        'actorPrincipalKey' => 'actorName',
        'onBehalfOfPrincipalKey' => 'onBehalfOfName',
        'authorPrincipalKey' => 'authorName',
        'copiedByPrincipalKey' => 'copiedByName',
    ];

    /** @var array<string, string> the actor's key → the key of whom it acted for, on the same object */
    public const array ON_BEHALF_OF_PROPERTIES = [
        'createdByPrincipalKey' => 'createdOnBehalfOfPrincipalKey',
        'actorPrincipalKey' => 'onBehalfOfPrincipalKey',
        'authorPrincipalKey' => 'onBehalfOfPrincipalKey',
    ];

    /**
     * Fills the names of every item of one answer in one batch: `$items` are objects (list items, history entries,
     * version items, copy origins) or sets of them. SHARED: the principal keys are removed afterwards.
     *
     * @param iterable<object|ObjectSet|null> $items
     */
    public function fillNames(iterable $items, ?string $audience = null): void
    {
        $audience ??= $this->getDriveCallContextsService()->buildCurrentCallContext()->audience;
        $objects = [];
        foreach ($items as $item) {
            if ($item instanceof ObjectSet) {
                foreach ($item->getElements() as $element) {
                    $objects[] = $element;
                }
            } elseif (is_object($item)) {
                $objects[] = $item;
            }
        }
        $principalKeys = [];
        foreach ($objects as $object) {
            foreach (array_keys(self::NAME_PROPERTIES) as $keyProperty) {
                $principalKey = property_exists($object, $keyProperty) ? ($object->$keyProperty ?? null) : null;
                if (is_string($principalKey) && $principalKey !== '') {
                    $principalKeys[] = $principalKey;
                }
            }
        }
        $accountDisplayNames = $this->findAccountDisplayNamesOfPrincipalKeys($principalKeys);
        foreach ($objects as $object) {
            foreach (self::NAME_PROPERTIES as $keyProperty => $nameProperty) {
                if (!property_exists($object, $keyProperty) || !property_exists($object, $nameProperty)) {
                    continue;
                }
                $principalKey = $object->$keyProperty ?? null;
                $onBehalfOfProperty = self::ON_BEHALF_OF_PROPERTIES[$keyProperty] ?? null;
                $onBehalfOfPrincipalKey = $onBehalfOfProperty !== null && property_exists($object, $onBehalfOfProperty) ? ($object->$onBehalfOfProperty ?? null) : null;
                $object->$nameProperty = is_string($principalKey) && $principalKey !== ''
                    ? $this->buildActorDisplayName($principalKey, $onBehalfOfProperty !== null ? $onBehalfOfPrincipalKey : null, $audience, $accountDisplayNames)
                    : null;
            }
        }
        if ($audience === DriveCallContext::AUDIENCE_SHARED) {
            foreach ($objects as $object) {
                foreach (array_keys(self::NAME_PROPERTIES) as $keyProperty) {
                    if (property_exists($object, $keyProperty)) {
                        $object->$keyProperty = null;
                    }
                }
            }
        }
    }

    /**
     * Names of principals keyed by principal key, as the audience sees them ({@see self::buildActorDisplayName()} per key)
     *
     * @param string[] $principalKeys
     * @return array<string, string>
     */
    public function findActorDisplayNames(array $principalKeys, string $audience): array
    {
        $principalKeys = array_values(array_unique(array_filter(array_map('strval', $principalKeys))));
        $accountDisplayNames = $this->findAccountDisplayNamesOfPrincipalKeys($principalKeys);
        $actorDisplayNames = [];
        foreach ($principalKeys as $principalKey) {
            $actorDisplayName = $this->buildActorDisplayName($principalKey, null, $audience, $accountDisplayNames);
            if ($actorDisplayName !== null) {
                $actorDisplayNames[$principalKey] = $actorDisplayName;
            }
        }
        return $actorDisplayNames;
    }

    /**
     * The name `$audience` sees for an actor who may have acted for another principal. Default: the actor's plain name
     * ({@see self::findAccountDisplayNames()}); null for a system job, an unknown account or no actor. A host overrides
     * this for its staff rule (the SHARED audience sees staff under the host's name).
     *
     * @param array<int, string> $accountDisplayNames plain names already loaded, keyed by account id (else loaded here)
     */
    public function buildActorDisplayName(?string $actorPrincipalKey, ?string $onBehalfOfPrincipalKey, string $audience, array $accountDisplayNames = []): ?string
    {
        $actorAccountId = DriveCallContext::accountIdOfPrincipalKey($actorPrincipalKey);
        if ($actorAccountId === null) {
            return null;
        }
        if (!array_key_exists($actorAccountId, $accountDisplayNames)) {
            $accountDisplayNames += $this->findAccountDisplayNames([$actorAccountId]);
        }
        $actorDisplayName = $accountDisplayNames[$actorAccountId] ?? null;
        return is_string($actorDisplayName) && $actorDisplayName !== '' ? $actorDisplayName : null;
    }

    /**
     * Plain display names of accounts keyed by account id. The package knows no names: the default asks the host's
     * `DriveNodesService::findAccountDisplayNames()` (0.9's hook); a host may override this method instead.
     *
     * @param int[] $accountIds
     * @return array<int, string>
     */
    public function findAccountDisplayNames(array $accountIds): array
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if ($accountIds === []) {
            return [];
        }
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService->findAccountDisplayNames($accountIds);
    }

    /**
     * @param string[] $principalKeys
     * @return array<int, string>
     */
    protected function findAccountDisplayNamesOfPrincipalKeys(array $principalKeys): array
    {
        $accountIds = [];
        foreach ($principalKeys as $principalKey) {
            $accountId = DriveCallContext::accountIdOfPrincipalKey($principalKey);
            if ($accountId !== null) {
                $accountIds[] = $accountId;
            }
        }
        return $this->findAccountDisplayNames($accountIds);
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
