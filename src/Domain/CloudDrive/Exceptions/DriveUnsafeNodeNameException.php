<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Infrastructure\Exceptions\BadRequestException;

/**
 * 400 for a new name with a control, text-direction or invisible character
 * ({@see DriveNode::findUnsafeNameCharactersReason()}), refused by this client before any card or provider call: a
 * name created in a connected drive (a new folder, a rename, an upload, a copy). `reasonCode` is the drive service's
 * `NAME_UNSAFE_CHARACTERS` ({@see DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE}); the message writes the characters
 * as `<U+202E>`.
 *
 * @phpstan-consistent-constructor
 */
class DriveUnsafeNodeNameException extends BadRequestException
{
    /** @var string The code a screen decides by: {@see DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE} */
    public string $reasonCode = DriveNode::UNSAFE_NAME_CHARACTERS_REASON_CODE;

    /**
     * The refusal of `$name` when it breaks the character rule of new names; null when it does not
     *
     * @param string $messagePrefix put in front of the reason (`"rename" refused: `); empty for none
     */
    public static function findForNewName(string $name, string $messagePrefix = ''): ?static
    {
        $unsafeNameCharactersReason = DriveNode::findUnsafeNameCharactersReason($name);
        return $unsafeNameCharactersReason !== null ? new static($messagePrefix . $unsafeNameCharactersReason . '.') : null;
    }
}
