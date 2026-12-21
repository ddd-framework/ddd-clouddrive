<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\WorkingCopies;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a commit did: the committed files (with their new version), the conflicts it left uncommitted and the paths
 * it refused (with the reason). Nothing is ever overwritten silently.
 */
class DriveCommitResult extends ValueObject
{
    public ?DriveWorkingCopyFiles $committedFiles = null;

    public ?DriveWorkingCopyFiles $conflictedFiles = null;

    /** @var string[] path: reason */
    public array $refusedLines = [];

    /**
     * @var string[] `path vN: <sentence>` of each committed version above the scan limit: stored, but locked until a
     *     scan with a higher limit ({@see \DDD\Domain\CloudDrive\Entities\Settings\DriveScanLimitBreach}); filled by
     *     the client from the service's limit, never by the service
     */
    public array $lockedLines = [];

    /** @var string How the line of a conflicted path starts (followed by the path and ` — `) */
    public const string CONFLICT_LINE_PREFIX = 'conflict: ';

    public function buildSummaryLine(): string
    {
        $committedParts = [];
        foreach (($this->committedFiles?->getElements() ?? []) as $committedFile) {
            $committedParts[] = $committedFile->path . ' ' . match ($committedFile->changeKind) {
                DriveWorkingCopyEntry::CHANGE_ADDED => 'new',
                DriveWorkingCopyEntry::CHANGE_DELETED => 'trashed',
                DriveWorkingCopyEntry::CHANGE_MOVED => 'moved',
                default => 'v' . $committedFile->versionNumber,
            };
        }
        $summaryLines = [$committedParts === [] ? 'nothing committed' : sprintf('committed %d files: %s', count($committedParts), implode(' · ', $committedParts))];
        foreach (($this->conflictedFiles?->getElements() ?? []) as $conflictedFile) {
            $summaryLines[] = self::CONFLICT_LINE_PREFIX . $conflictedFile->path . ' — ' . $conflictedFile->conflictReason
                . '. Resolve with theirs (drop yours), both:<new name> (keep yours beside it) or mine (yours replaces the'
                . ' drive\'s version: read that version first, the side file `drive status` names or the file in the drive,'
                . ' and carry over what should stay)';
        }
        foreach ($this->refusedLines as $refusedLine) {
            $summaryLines[] = 'refused: ' . $refusedLine;
        }
        foreach ($this->lockedLines as $lockedLine) {
            $summaryLines[] = 'locked: ' . $lockedLine;
        }
        return implode("\n", $summaryLines);
    }
}
