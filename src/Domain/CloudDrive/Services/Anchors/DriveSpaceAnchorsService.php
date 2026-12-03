<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Anchors;

use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveDeletedLabelTemplate;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Infrastructure\Services\Service;

/**
 * The host's hooks for the records its spaces stand for (anchors). Override this service in the application
 * (same-path subclass, aliased in services.yaml) to tell the package which record a space belongs to; the package then
 * builds from it, with no host code of its own:
 *
 * | What | Where in the package |
 * |---|---|
 * | the list item's name, group and nesting (`displayName`, `displayGroup`, `parentGroupKey`, `roleKey`, …) | DriveSpacesService::buildSpaceDisplayName() and the other label hooks |
 * | "Deleted <kind> · <title>" for a space whose record is gone, the stored title for one the caller may not read | DriveSpacesService |
 * | the title stored on a space (in {@see self::getStoredTitleLanguageCode()}), at creation and after a rename of its record | DriveSpaceTitlesService, `app:clouddrive:spaces:backfill-titles` |
 * | the clean-up of empty spaces whose record is gone | DriveOrphanSpacesService, `app:clouddrive:spaces:purge-orphans` |
 * | which spaces an operator may rename (`POST …/spaces/{id}/title`) | {@see self::getSpaceKindsWithSystemTitle()} |
 *
 * The defaults resolve no anchor: every space keeps the package's labels (its title, its kind's group).
 *
 * Minimal host (a person's own drive per agent space):
 *
 * ```php
 * class DriveSpaceAnchorsService extends \DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService
 * {
 *     public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
 *     {
 *         $agentSpaceId = DriveSpaceMountResolverService::parseAgentSpaceIdOfSpaceKey($driveSpace->spaceKey ?? null);
 *         if ($agentSpaceId === null) {
 *             return null;
 *         }
 *         $account = $this->findAccountOfAgentSpace($agentSpaceId); // the host's lookup, under the caller's rights
 *         return $account !== null
 *             ? DriveSpaceAnchor::withLabel(DriveSpaceAnchor::KIND_PERSON, (int)$account->id, 'Personal · %name%', ['name' => $account->name])
 *             : DriveSpaceAnchor::gone(DriveSpaceAnchor::KIND_PERSON, null, 'AGENT_SPACE_DELETED');
 *     }
 *
 *     public function findSpaceKeysOfAnchor(string $anchorKind, int $anchorId): array
 *     {
 *         return $anchorKind === DriveSpaceAnchor::KIND_PERSON ? [DriveSpaceMountResolverService::buildOwnDriveSpaceKey($this->findAgentSpaceIdOfAccount($anchorId))] : [];
 *     }
 * }
 * ```
 */
class DriveSpaceAnchorsService extends Service
{
    /** @var string The generic template of a space whose record is gone; %kind% = {@see self::getAnchorKindLabel()} */
    public const string LABEL_DELETED_ANCHOR = 'Deleted %kind% · %name%';

    /**
     * The record of a space as the caller may see it: null for a space without anchor (the package's labels), an anchor
     * with a label, an unreadable one ({@see DriveSpaceAnchor::unreadable()}) or a gone one
     * ({@see DriveSpaceAnchor::gone()}). Called under the caller's rights; with rights switched off (stored titles,
     * the clean-up) it answers every record that exists. Answers at most once per space and request (the package
     * memoises it).
     */
    public function resolveAnchor(DriveSpace $driveSpace): ?DriveSpaceAnchor
    {
        return null;
    }

    /**
     * The keys of the spaces whose label names a record (after its rename, their stored titles follow): e.g.
     * `agentSpace:<id>` of a person's own space. Answers nothing by default.
     *
     * @return string[]
     */
    public function findSpaceKeysOfAnchor(string $anchorKind, int $anchorId): array
    {
        return [];
    }

    /**
     * Whether a record of this kind may name spaces at all, asked before a rename is announced
     * ({@see DriveSpaceTitlesService::dispatchTitleRefresh()}): a cheap check that spares a message for every save of a
     * record that names nothing (e.g. an account without a personal space). The default: yes.
     */
    public function mayAnchorNameSpaces(string $anchorKind, int $anchorId): bool
    {
        return true;
    }

    /**
     * The anchor kinds a rename may be announced for ({@see DriveSpaceTitlesService::dispatchTitleRefresh()}); a message
     * of another kind is dropped. Empty = every kind.
     *
     * @return string[]
     */
    public function getRenamableAnchorKinds(): array
    {
        return [];
    }

    /**
     * The space kinds whose spaces stand for a record: the backfill of stored titles and the clean-up look at them. The
     * default: the own drives of agent spaces (key `agentSpace:<id>`).
     *
     * @return string[]
     */
    public function getAnchoredSpaceKinds(): array
    {
        return [DriveSpace::OWN_DRIVE_SPACE_KIND];
    }

    /**
     * The space kinds whose title the host or the drive sets: an operator never renames them (400). The default: the
     * own drives of agent spaces, eval scratch spaces and connected drives; a host adds its anchored kinds.
     *
     * @return string[]
     */
    public function getSpaceKindsWithSystemTitle(): array
    {
        return [
            DriveSpace::OWN_DRIVE_SPACE_KIND,
            DriveSpace::EVAL_SCRATCH_SPACE_KIND,
            DriveSpace::EXTERNAL_SPACE_KIND,
        ];
    }

    /**
     * The language of the titles stored on anchored spaces (they stay understandable once the record is gone); null =
     * the English templates as they are.
     */
    public function getStoredTitleLanguageCode(): ?string
    {
        return null;
    }

    /** The name of an anchor kind in "Deleted <kind> · <title>" (an English text, translated by the package) */
    public function getAnchorKindLabel(string $anchorKind): string
    {
        return strtolower(str_replace('_', ' ', $anchorKind));
    }

    /**
     * The label template of a space whose record is gone, with `%name%` (the stored title): the generic
     * {@see self::LABEL_DELETED_ANCHOR} with the kind's name, or a host's own text per kind (languages whose adjective
     * follows the noun's gender need one).
     */
    public function getDeletedLabelTemplate(string $anchorKind): DriveDeletedLabelTemplate
    {
        return DriveDeletedLabelTemplate::create(static::LABEL_DELETED_ANCHOR, ['kind' => $this->getAnchorKindLabel($anchorKind)]);
    }
}
