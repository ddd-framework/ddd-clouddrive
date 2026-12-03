<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Anchors;

use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveOrphanSpaceDecision;
use DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveOrphanSpaceDecisions;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Services\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Erases the drive spaces nobody needs any more (`app:clouddrive:spaces:purge-orphans`):
 *
 * | Kind | Erased when | Kept (reported) |
 * |---|---|---|
 * | an anchored kind ({@see DriveSpaceAnchorsService::getAnchoredSpaceKinds()}) | its record is gone ({@see DriveSpaceAnchorsService::resolveAnchor()} answers {@see \DDD\Domain\CloudDrive\Entities\Spaces\Anchors\DriveSpaceAnchor::gone()}) and it holds no file | it holds files or bytes |
 * | `evalScratch` | created and last changed more than {@see self::DEFAULT_EVAL_SCRATCH_MIN_AGE_HOURS} hours ago (a throwaway space: also with its seed files) | younger: an eval may still run in it; age unknown |
 *
 * Spaces whose record exists (or that have no anchor) are not listed. Every listed space has an action and a reason
 * (the anchor's gone reason). With `$isDryRun` nothing is erased (action `WOULD_ERASE`). Erasing is the drive
 * service's K8 as SYSTEM; one failing space never stops the others (`ERROR` with the message).
 */
class DriveOrphanSpacesService extends Service
{
    /** @var string The SYSTEM job of the reads and erases */
    public const string SYSTEM_JOB = 'orphan-spaces';

    /** @var int An eval scratch space younger than this may belong to a running eval */
    public const int DEFAULT_EVAL_SCRATCH_MIN_AGE_HOURS = 24;

    /** @var string The reason of a gone anchor that named no reason */
    public const string REASON_ANCHOR_GONE = 'ANCHOR_GONE';

    public const string ACTION_ERASED = 'ERASED';
    public const string ACTION_WOULD_ERASE = 'WOULD_ERASE';
    public const string ACTION_KEEP_HAS_CONTENT = 'KEEP_HAS_CONTENT';
    public const string ACTION_KEEP_RECENT = 'KEEP_RECENT';
    public const string ACTION_ERROR = 'ERROR';

    /** Every listed space with its action and reason, by space id ({@see self::decideAboutSpace()}) */
    public function purgeOrphanSpaces(bool $isDryRun, int $evalScratchMinAgeHours = self::DEFAULT_EVAL_SCRATCH_MIN_AGE_HOURS): DriveOrphanSpaceDecisions
    {
        $driveSpacesService = $this->getDriveSpacesService();
        $spaceKinds = array_values(array_unique([
            ...$this->getDriveSpaceAnchorsService()->getAnchoredSpaceKinds(),
            DriveSpace::EVAL_SCRATCH_SPACE_KIND,
        ]));
        $decisionList = [];
        foreach ($spaceKinds as $spaceKind) {
            /** @var DriveSpaces $driveSpaces */
            $driveSpaces = $driveSpacesService->runAsSystem(static::SYSTEM_JOB, $driveSpacesService->findSpacesByKind(...), $spaceKind, true);
            foreach ($driveSpaces->getElements() as $driveSpace) {
                $driveOrphanSpaceDecision = $this->decideAboutSpace($driveSpace, $isDryRun, $evalScratchMinAgeHours);
                if ($driveOrphanSpaceDecision !== null) {
                    $decisionList[] = $driveOrphanSpaceDecision;
                }
            }
        }
        usort($decisionList, [DriveOrphanSpaceDecision::class, 'compareBySpaceId']);
        $driveOrphanSpaceDecisions = new DriveOrphanSpaceDecisions();
        foreach ($decisionList as $driveOrphanSpaceDecision) {
            $driveOrphanSpaceDecisions->add($driveOrphanSpaceDecision);
        }
        return $driveOrphanSpaceDecisions;
    }

    /** The action of one space, null for a space that stays without question (its record exists, no anchor) */
    public function decideAboutSpace(DriveSpace $driveSpace, bool $isDryRun, int $evalScratchMinAgeHours = self::DEFAULT_EVAL_SCRATCH_MIN_AGE_HOURS): ?DriveOrphanSpaceDecision
    {
        $fileCount = (int)($driveSpace->fileCount ?? 0);
        $usedBytes = (int)($driveSpace->usedBytes ?? 0);
        if (($driveSpace->spaceKind ?? null) === DriveSpace::EVAL_SCRATCH_SPACE_KIND) {
            $lastTouchedAt = $this->findLastTouchedAt($driveSpace);
            if ($lastTouchedAt === null) {
                $driveOrphanSpaceDecision = DriveOrphanSpaceDecision::ofSpace($driveSpace, static::ACTION_KEEP_RECENT, 'EVAL_SCRATCH_AGE_UNKNOWN');
            } elseif ($lastTouchedAt->getTimestamp() > time() - $evalScratchMinAgeHours * 3600) {
                $driveOrphanSpaceDecision = DriveOrphanSpaceDecision::ofSpace($driveSpace, static::ACTION_KEEP_RECENT, 'EVAL_SCRATCH_YOUNGER_THAN_' . $evalScratchMinAgeHours . 'H');
            } else {
                $driveOrphanSpaceDecision = DriveOrphanSpaceDecision::ofSpace($driveSpace, static::ACTION_WOULD_ERASE, 'EVAL_SCRATCH_OLDER_THAN_' . $evalScratchMinAgeHours . 'H');
            }
        } else {
            $goneAnchorReason = $this->findGoneAnchorReason($driveSpace);
            if ($goneAnchorReason === null) {
                return null;
            }
            $driveOrphanSpaceDecision = DriveOrphanSpaceDecision::ofSpace(
                $driveSpace,
                $fileCount > 0 || $usedBytes > 0 ? static::ACTION_KEEP_HAS_CONTENT : static::ACTION_WOULD_ERASE,
                $goneAnchorReason
            );
        }
        if ($driveOrphanSpaceDecision->action === static::ACTION_WOULD_ERASE && !$isDryRun) {
            $this->eraseSpace($driveSpace, $driveOrphanSpaceDecision);
        }
        return $driveOrphanSpaceDecision;
    }

    /**
     * Why the record of a space is gone, null while it exists (whoever may read it) or the space has no anchor: the
     * host's anchor read with rights off.
     */
    public function findGoneAnchorReason(DriveSpace $driveSpace): ?string
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveSpaceAnchor = $this->getDriveSpaceAnchorsService()->resolveAnchor($driveSpace);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if ($driveSpaceAnchor === null || !$driveSpaceAnchor->isGone) {
            return null;
        }
        $goneReason = trim((string)($driveSpaceAnchor->goneReason ?? ''));
        return $goneReason !== '' ? $goneReason : static::REASON_ANCHOR_GONE;
    }

    /** Erases the space: the decision's action becomes `ERASED`, or `ERROR` with the service's message after its reason */
    protected function eraseSpace(DriveSpace $driveSpace, DriveOrphanSpaceDecision $driveOrphanSpaceDecision): void
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        try {
            $driveMaintenanceService->runAsSystem(static::SYSTEM_JOB, $driveMaintenanceService->eraseSpace(...), $driveSpace);
        } catch (Throwable $throwable) {
            // one space the service refuses is reported; the others are erased
            $driveOrphanSpaceDecision->action = static::ACTION_ERROR;
            $driveOrphanSpaceDecision->reason .= ': ' . $throwable->getMessage();
            return;
        }
        $driveOrphanSpaceDecision->action = static::ACTION_ERASED;
    }

    /** The later of the space's creation and last change, null when the service named neither */
    protected function findLastTouchedAt(DriveSpace $driveSpace): ?DateTime
    {
        $createdAt = $driveSpace->getCreatedTime();
        $modifiedAt = $driveSpace->getModifiedTime();
        if ($createdAt === null) {
            return $modifiedAt;
        }
        return $modifiedAt !== null && $modifiedAt > $createdAt ? $modifiedAt : $createdAt;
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
