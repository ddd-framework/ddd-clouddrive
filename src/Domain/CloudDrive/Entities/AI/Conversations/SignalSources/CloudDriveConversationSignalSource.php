<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\Conversations\SignalSources;

use DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSource;
use DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSourceDefaultAnswers;

/**
 * The cloud drive's signal sources: the stored
 * {@see \DDD\Domain\AI\Entities\Conversations\Messages\AIConversationMessage::$signalSource} values the drive writes
 * into an agent conversation. Found by {@see \DDD\Domain\AI\Entities\Conversations\SignalSources\ConversationSignalSources}
 * through the folder convention (`Domain/<Domain>/Entities/AI/Conversations/SignalSources/`).
 */
enum CloudDriveConversationSignalSource: string implements ConversationSignalSource
{
    use ConversationSignalSourceDefaultAnswers;

    /**
     * A PERSON wrote a version of a drive file beside the conversation (the file is open in the chat's canvas and was
     * edited there): the platform notes the file, the version before and the new one, so the agent's next turn knows
     * that what it read of the file is outdated. A NOTE, not work: it never starts a turn and owes no answer; written
     * by the server from the write's own facts ({@see \DDD\Domain\CloudDrive\Services\AI\DriveAgentConversationNotesService}),
     * never posted by a client.
     */
    case DRIVE_FILE_CHANGED_BY_PERSON = 'DRIVE_FILE_CHANGED_BY_PERSON';

    /**
     * The drive's malware scan blocked or quarantined a version an agent of the conversation wrote (above the scan limit,
     * refused by the type rules, malware found): the version before stays current. WORK: the agent repairs (a smaller
     * file) or tells the owner, instead of leaving "done" over a version nobody sees. Written once per conversation and
     * version by the host's feed consumer ({@see \DDD\Domain\CloudDrive\Services\AI\DriveAgentVersionLocksService}).
     */
    case DRIVE_VERSION_LOCKED = 'DRIVE_VERSION_LOCKED';

    // --- basic questions ---

    /** A person's edit is a note the owed-turn walks see through; a locked version is work. */
    public function owesWork(): bool
    {
        return $this === self::DRIVE_VERSION_LOCKED;
    }

    /** A running turn takes a locked version over at its next model call; idle, the signal starts a turn. */
    public function isPickedUpByRunningTurn(): bool
    {
        return $this === self::DRIVE_VERSION_LOCKED;
    }

    /**
     * Each locked version is a fact of its own: while a turn runs, a second locked version waits in its own row instead
     * of replacing the first one's note (ddd-agents 2.13 on), so every version reaches the model and keeps its marker.
     */
    public function keepsEachTextWhileWaiting(): bool
    {
        return $this === self::DRIVE_VERSION_LOCKED;
    }

    /** The file changed although no tool of the conversation wrote it: a read of it before the note no longer holds. */
    public function invalidatesEarlierReads(): bool
    {
        return $this === self::DRIVE_FILE_CHANGED_BY_PERSON;
    }
}
