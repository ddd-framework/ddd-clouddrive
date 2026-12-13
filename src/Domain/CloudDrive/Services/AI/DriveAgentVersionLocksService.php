<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI;

use DDD\Domain\AI\Entities\Conversations\AIConversation;
use DDD\Domain\AI\Entities\MCPPackages\ToolResultUntrustedSegments;
use DDD\Domain\AI\Repo\DB\Conversations\FileChanges\DBAIConversationFileChangeModel;
use DDD\Domain\AI\Repo\DB\Conversations\Messages\DBAIConversationMessageModel;
use DDD\Domain\AI\Services\Conversations\Agent\AIConversationTurnSignalsService;
use DDD\Domain\AI\Services\Conversations\AIConversationsService;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\AI\Conversations\SignalSources\CloudDriveConversationSignalSource;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Settings\DriveScanLimitBreach;
use DDD\Domain\CloudDrive\Services\DriveServiceSettingsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use stdClass;
use Throwable;

/**
 * Tells an agent conversation that the drive locked a version its agent wrote: the feed's `BLOCKED` event (the
 * malware scan refused the version: above the scan limit, the type rules, malware) becomes ONE signal
 * {@see CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED} in each conversation whose recorded file changes name
 * the version (the root of the conversation tree, never a finished sub-agent). The agent then repairs or reports
 * instead of leaving "done" over a version the owner never sees.
 *
 * Exactly once per conversation and version: the signal carries the marker {@see buildVersionMarker()} and a
 * conversation that holds it already gets none (the feed is read at least once; a repeated page notes nothing new).
 * Fail-open: a note that cannot be written is logged, the feed goes on. Needs mgamadeus/ddd-agents with the record
 * of file changes; callers check {@see isAvailable()}.
 */
class DriveAgentVersionLocksService extends Service
{
    /** The source label of the file's path in the note (names are written by people, also by third parties) */
    public const string UNTRUSTED_SOURCE = 'drive file name';

    /** @var string The marker of the version in the note (`%d` the version id): the key of the exactly-once check */
    public const string VERSION_MARKER = '[drive version %d]';

    /** @var string The note (`%1$s` the path, `%2$s` the reference, `%3$d` the version, `%4$s` why, `%5$s` what the owner sees, `%6$s` the marker, first: a cut of a long text keeps it) */
    public const string NOTE_TEXT = '%6$s The drive locked %1$s (%2$s) version %3$d: %4$s. %5$s Make it right (for a file that is too large: make it smaller, downscale the pictures to their printed size, and save it again) or tell the owner what happened; do not leave it reported as done.';

    /** Whether the agent package with its record of file changes is installed (the drive runs without it) */
    public static function isAvailable(): bool
    {
        return class_exists(AIConversationTurnSignalsService::class) && class_exists(DBAIConversationFileChangeModel::class);
    }

    /**
     * Notes every `BLOCKED` event of a feed page in the conversations that wrote its version; answers how many notes
     * were written. Never throws: a failed note is logged and the page goes on.
     *
     * @param stdClass[] $events the page's events
     */
    public function noteLockedVersionsOfEvents(array $events): int
    {
        if (!static::isAvailable()) {
            return 0;
        }
        $writtenNotes = 0;
        foreach ($events as $event) {
            if ((string)($event->eventType ?? '') !== DriveChangeEvent::EVENT_BLOCKED || (int)($event->driveFileVersionId ?? 0) <= 0) {
                continue;
            }
            try {
                $writtenNotes += $this->noteLockedVersion($event);
            } catch (Throwable $noteFailure) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] a locked version was not noted in its conversations', [
                    'driveFileVersionId' => (int)$event->driveFileVersionId,
                    'reason' => $noteFailure->getMessage(),
                ]);
            }
        }
        return $writtenNotes;
    }

    /**
     * Notes one locked version in each conversation that wrote it and holds no note of it yet; answers how many notes
     * were written
     */
    public function noteLockedVersion(stdClass $event): int
    {
        $driveFileVersionId = (int)$event->driveFileVersionId;
        $conversationIds = $this->findConversationIdsThatWroteVersion($driveFileVersionId);
        if ($conversationIds === []) {
            return 0;
        }
        $versionState = $this->findVersionState($driveFileVersionId, isset($event->driveSpaceId) ? (int)$event->driveSpaceId : null);
        $noteText = $this->buildLockedVersionNote($event, $versionState);
        $writtenNotes = 0;
        foreach ($conversationIds as $conversationId) {
            if ($this->hasNoteOfVersion($conversationId, $driveFileVersionId)) {
                continue;
            }
            $aIConversation = $this->findConversation($conversationId);
            if ($aIConversation === null) {
                continue;
            }
            /** @var AIConversationTurnSignalsService $aIConversationTurnSignalsService */
            $aIConversationTurnSignalsService = DDDService::instance()->getService(AIConversationTurnSignalsService::class);
            $aIConversationTurnSignalsService->injectSignal($aIConversation, $noteText, CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED->value);
            $writtenNotes++;
        }
        return $writtenNotes;
    }

    /**
     * The note: the file by path and reference, the version, why it is locked (above the scan limit with the sizes,
     * the type rules, malware), what the owner sees instead, the repair, and the version's marker
     *
     * @param stdClass|null $versionState the version's state (D5 `versions/query`); null when it could not be read
     */
    public function buildLockedVersionNote(stdClass $event, ?stdClass $versionState): string
    {
        $versionNumber = (int)($versionState->driveFileVersion->versionNumber ?? 0);
        $sizeBytes = isset($versionState->driveFileVersion->sizeBytes) ? (int)$versionState->driveFileVersion->sizeBytes : null;
        $reasonCode = isset($versionState->blobStateReasonCode) ? (string)$versionState->blobStateReasonCode : null;
        $previousVersionNumber = $versionNumber > 1 ? $versionNumber - 1 : null;
        $reasonText = match ($reasonCode) {
            DriveBlob::STATE_REASON_CODE_SCAN_INFECTED => 'the malware scan found malware in it, nobody can read it',
            DriveBlob::STATE_REASON_CODE_TYPE_POLICY, DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH => 'the drive\'s type rules refused it',
            DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE => $this->buildTooLargeReason($sizeBytes, $previousVersionNumber),
            default => 'the drive refused it',
        };
        return sprintf(
            self::NOTE_TEXT,
            ToolResultUntrustedSegments::wrapSingleLine(self::UNTRUSTED_SOURCE, (string)($event->path ?? '')),
            isset($event->driveNodeId) ? 'drive/' . (int)$event->driveNodeId : 'drive',
            max(1, $versionNumber),
            $reasonText,
            $previousVersionNumber !== null ? sprintf('The owner keeps seeing version %d.', $previousVersionNumber) : 'The owner does not see the file.',
            static::buildVersionMarker((int)$event->driveFileVersionId)
        );
    }

    /** Why a version above the scan limit is locked, with its size and the limit when known */
    protected function buildTooLargeReason(?int $sizeBytes, ?int $previousVersionNumber): string
    {
        /** @var DriveServiceSettingsService $driveServiceSettingsService */
        $driveServiceSettingsService = DDDService::instance()->getService(DriveServiceSettingsService::class);
        $maxScannableFileBytes = $driveServiceSettingsService->findMaxScannableFileBytes();
        if ($sizeBytes === null || $maxScannableFileBytes === null) {
            return 'it is too large for the malware scan and stays locked until a scan with a higher limit';
        }
        return sprintf(
            '%s is above the scan limit of %s, it stays locked until a scan with a higher limit',
            DriveScanLimitBreach::formatMegabytes($sizeBytes),
            DriveScanLimitBreach::formatMegabytes($maxScannableFileBytes)
        );
    }

    public static function buildVersionMarker(int $driveFileVersionId): string
    {
        return sprintf(self::VERSION_MARKER, $driveFileVersionId);
    }

    /**
     * The conversations whose recorded file changes name the version: the root of each conversation tree (a sub-agent's
     * change belongs to the conversation the owner talks to)
     *
     * @return int[]
     */
    public function findConversationIdsThatWroteVersion(int $driveFileVersionId): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $rootConversationIdColumn = $connection->quoteIdentifier('rootConversationId');
        $conversationIdColumn = $connection->quoteIdentifier('aiConversationId');
        $conversationIds = $connection->fetchFirstColumn(
            'SELECT DISTINCT COALESCE(' . $rootConversationIdColumn . ', ' . $conversationIdColumn . ') FROM '
            . $connection->quoteIdentifier(DBAIConversationFileChangeModel::getTableName())
            . ' WHERE ' . $connection->quoteIdentifier('driveFileVersionId') . ' = ?',
            [$driveFileVersionId]
        );
        $positiveConversationIds = [];
        foreach ($conversationIds as $conversationId) {
            if ((int)$conversationId > 0) {
                $positiveConversationIds[] = (int)$conversationId;
            }
        }
        return $positiveConversationIds;
    }

    /** Whether the conversation holds the note of the version already (the exactly-once check) */
    public function hasNoteOfVersion(int $conversationId, int $driveFileVersionId): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $marker = static::buildVersionMarker($driveFileVersionId);
        $foundNote = $connection->fetchOne(
            'SELECT 1 FROM ' . $connection->quoteIdentifier(DBAIConversationMessageModel::getTableName())
            . ' WHERE ' . $connection->quoteIdentifier('aiConversationId') . ' = ? AND ' . $connection->quoteIdentifier('signalSource') . ' = ?'
            . ' AND ' . $connection->quoteIdentifier('message') . ' LIKE ?',
            [$conversationId, CloudDriveConversationSignalSource::DRIVE_VERSION_LOCKED->value, '%' . addcslashes($marker, '%_\\') . '%']
        );
        return $foundNote !== false;
    }

    /** The version's state (blob state, reason code, size, number); null when the service does not answer it */
    protected function findVersionState(int $driveFileVersionId, ?int $driveSpaceId): ?stdClass
    {
        try {
            /** @var AgentDriveServiceCallsService $agentDriveServiceCallsService */
            $agentDriveServiceCallsService = DDDService::instance()->getService(AgentDriveServiceCallsService::class);
            $versionState = $agentDriveServiceCallsService->findVersionStates([$driveFileVersionId], $driveSpaceId)[$driveFileVersionId] ?? null;
        } catch (Throwable) {
            return null;
        }
        return $versionState instanceof stdClass ? $versionState : null;
    }

    /** The conversation, read without the entity rights (the feed consumer works as the system) */
    protected function findConversation(int $conversationId): ?AIConversation
    {
        /** @var AIConversationsService $aIConversationsService */
        $aIConversationsService = DDDService::instance()->getService(AIConversationsService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $aIConversation = $aIConversationsService->find($conversationId);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $aIConversation instanceof AIConversation ? $aIConversation : null;
    }
}
