<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Completes an upload into a file: a new file, or a new version of the file of that name. */
class DriveUploadCompleteRequestDto extends RequestDto
{
    /** @var int The upload (blob) id */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    /** @var int|null The target folder; omitted = the root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $folderNodeId = null;

    /** @var string The file name */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $name = '';

    /** @var string|null The version comment */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $comment = null;

    /** @var int|null The version the upload replaces (compare and swap); omitted for a new file */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $expectedLatestVersionId = null;

    /** @var bool|null Write on top of whatever version is there */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $replaceExisting = null;

    /**
     * @var int|null The agent conversation this write happens beside (the file is open in its canvas): the new version
     * is noted there for the agent's next turn. Only a conversation the caller may read gets a note; ignored without
     * mgamadeus/ddd-agents.
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $agentConversationId = null;

    /** @var string|null A folder path of the upload's space, created when missing (instead of `folderNodeId`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folderPath = null;

    /**
     * @var array<string, mixed>|null The write fields of the version (`DriveFileWriteFields`: `origin`,
     * `isContentUntrusted`, `conversationKey`, `workingCopyKey`, `ignoresExpectedVersion`, `isBulk`, the import fields;
     * `copiedFrom*` only for a system call)
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $fileWrite = null;

    /** @var string|null ISO 8601: the maintenance deletes the file then (a file of a system folder) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $expiresAt = null;

    /**
     * @var int|null Ignored by the host's route: the malware scan runs after the call on every path into the drive
     *     (the answer shows the file pending until the scan released it). Kept so an older client's request stays valid
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $scanWaitSeconds = null;
}
