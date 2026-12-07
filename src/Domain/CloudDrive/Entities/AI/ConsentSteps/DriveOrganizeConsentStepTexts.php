<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\AI\ConsentSteps;

/**
 * The consequence lines of the owner's consent step of `organizeDriveFiles` that moves or renames a file of a space
 * people outside the staff see (`CloudDriveManagementMCPPackage::buildOrganizeConsentConsequenceLine()`): where the
 * file goes (`%destination%`, the target folder's workspace path) and its new name (`%newName%`), then who sees the
 * change (`%audience%`, `AgentDriveMount::$audienceDescription`). English text keys with `%name%` placeholders
 * (ddd-agents `OwnerConsentLine`); the package's text export lists them as server messages, so the owner's screen
 * translates them. A step that only tags or describes keeps the mount's own line
 * (`AgentDriveMount::buildWriteConsentConsequenceLine()`).
 */
class DriveOrganizeConsentStepTexts
{
    public const string ORGANIZE_MOVE_AUDIENCE_CONSEQUENCE_LINE_MESSAGE = 'it moves into %destination%; people of that space (%audience%) see the change';

    public const string ORGANIZE_MOVE_CONSEQUENCE_LINE_MESSAGE = 'it moves into %destination%; people of that space (outside the staff) see the change';

    public const string ORGANIZE_RENAME_AUDIENCE_CONSEQUENCE_LINE_MESSAGE = 'its new name is %newName%; people of that space (%audience%) see the change';

    public const string ORGANIZE_RENAME_CONSEQUENCE_LINE_MESSAGE = 'its new name is %newName%; people of that space (outside the staff) see the change';

    public const string ORGANIZE_MOVE_AND_RENAME_AUDIENCE_CONSEQUENCE_LINE_MESSAGE =
        'it moves into %destination% under the new name %newName%; people of that space (%audience%) see the change';

    public const string ORGANIZE_MOVE_AND_RENAME_CONSEQUENCE_LINE_MESSAGE =
        'it moves into %destination% under the new name %newName%; people of that space (outside the staff) see the change';
}
