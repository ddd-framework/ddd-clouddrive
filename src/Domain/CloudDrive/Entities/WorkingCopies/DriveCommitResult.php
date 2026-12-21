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
            $summaryLines[] = 'conflict: ' . $conflictedFile->path . ' — ' . $conflictedFile->conflictReason . ' (look at `drive diff ' . $conflictedFile->path . '` first, then resolve: mine replaces the drive\'s version — carry its changes you keep into your file before —, theirs drops yours, both keeps yours under another name)';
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
