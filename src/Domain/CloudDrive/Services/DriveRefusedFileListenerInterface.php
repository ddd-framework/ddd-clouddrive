<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services;

use DDD\Domain\CloudDrive\Entities\Feed\DriveRefusedFile;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The host's report of a file the drive refused after its write (registered by this tag, autoconfigured): the malware
 * scan runs after every write into the drive (browser upload, the agent's save and copy, imports, copies from a
 * connected drive, the browser sink, files of tools), so a refusal arrives later, through the feed
 * ({@see \DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService}, `BLOCKED` events). The host tells the owner
 * ({@see DriveRefusedFile::findOwnerPrincipalKey()}) its own way (a notice, a mail); the agent that wrote the file is
 * told by the drive itself ({@see \DDD\Domain\CloudDrive\Services\AI\DriveAgentVersionLocksService}).
 *
 * The feed is read at least once: a version may be reported again (a repeated page). Key on
 * {@see DriveRefusedFile::$driveFileVersionId}. A listener that throws is logged to the issue log; the feed goes on.
 */
#[AutoconfigureTag(DriveRefusedFileListenerInterface::TAG)]
interface DriveRefusedFileListenerInterface
{
    public const string TAG = 'clouddrive.refused_file_listener';

    public function onFileRefused(DriveRefusedFile $driveRefusedFile): void;
}
