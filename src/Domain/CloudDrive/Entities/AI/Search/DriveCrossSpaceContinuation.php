<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Search;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Where a page of the search across several spaces of ours (`GET /search` with `spaceIds`) goes on: the continuation of
 * the joint search (`jointContinuation`, the drive server's `nextContinuation`) and, for a space searched alone, how
 * many of its hits the pages so far showed (`offsetBySpaceId`; a space not named showed none). Every space of a grouped
 * page gets the SAME continuation, so ddd-agents asks the next page of all of them as one request again
 * ({@see \DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService::isGroupableContinuation()});
 * a space that goes on alone searches from its own offset (the space search C3 takes it as its continuation).
 *
 * Text form: `x<joint>` and, when a space showed hits, `:<space id>-<offset>` joined by `,` (`x40:12-3,15-17`).
 */
class DriveCrossSpaceContinuation extends ValueObject
{
    /** @var string The first character of the text form */
    public const string PREFIX = 'x';

    /** @var string The joint search's continuation (an offset in its ranking) */
    public string $jointContinuation = '';

    /** @var array<int, int> The hits each space showed on the pages so far, by space id (implementation detail of the text form) */
    public array $offsetBySpaceId = [];

    /** The continuation of a grouped page; null for any other continuation (a space's own, a provider's) */
    public static function fromContinuation(?string $continuation): ?static
    {
        if ($continuation === null || preg_match('/^' . static::PREFIX . '(\d+)(?::((?:\d+-\d+)(?:,\d+-\d+)*))?$/', $continuation, $matches) !== 1) {
            return null;
        }
        $driveCrossSpaceContinuation = new static();
        $driveCrossSpaceContinuation->jointContinuation = $matches[1];
        foreach (($matches[2] ?? '') !== '' ? explode(',', $matches[2]) : [] as $spaceOffset) {
            [$driveSpaceId, $offset] = array_map('intval', explode('-', $spaceOffset));
            $driveCrossSpaceContinuation->offsetBySpaceId[$driveSpaceId] = $offset;
        }
        return $driveCrossSpaceContinuation;
    }

    /**
     * @param array<int, int> $offsetBySpaceId the hits each space showed so far (zeros are left out)
     */
    public static function create(string $jointContinuation, array $offsetBySpaceId): static
    {
        $driveCrossSpaceContinuation = new static();
        $driveCrossSpaceContinuation->jointContinuation = $jointContinuation;
        foreach ($offsetBySpaceId as $driveSpaceId => $offset) {
            if ((int)$offset > 0) {
                $driveCrossSpaceContinuation->offsetBySpaceId[(int)$driveSpaceId] = (int)$offset;
            }
        }
        ksort($driveCrossSpaceContinuation->offsetBySpaceId);
        return $driveCrossSpaceContinuation;
    }

    /** The hits of this space the pages so far showed (its continuation when it is searched alone) */
    public function findOffsetOfSpace(int $driveSpaceId): int
    {
        return $this->offsetBySpaceId[$driveSpaceId] ?? 0;
    }

    /** The text form (`x40:12-3,15-17`) */
    public function toContinuation(): string
    {
        $spaceOffsets = [];
        foreach ($this->offsetBySpaceId as $driveSpaceId => $offset) {
            $spaceOffsets[] = $driveSpaceId . '-' . $offset;
        }
        return static::PREFIX . $this->jointContinuation . ($spaceOffsets !== [] ? ':' . implode(',', $spaceOffsets) : '');
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->toContinuation());
    }
}
