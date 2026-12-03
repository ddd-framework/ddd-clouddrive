<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\NotFoundException;

/**
 * 404 of a connected drive: the folder or file no longer exists at the provider (deleted, moved out of the released
 * folders, or never known to the mirror). Shape: {@see DriveExternalRefusalTrait}.
 *
 * @phpstan-consistent-constructor
 */
class DriveExternalNotFoundAtProviderException extends NotFoundException
{
    use DriveExternalRefusalTrait;

    public const string REASON_FOLDER_NOT_FOUND_AT_PROVIDER = 'FOLDER_NOT_FOUND_AT_PROVIDER';

    public const string REASON_ITEM_NOT_FOUND_AT_PROVIDER = 'ITEM_NOT_FOUND_AT_PROVIDER';

    public const array REASON_CODES = [self::REASON_FOLDER_NOT_FOUND_AT_PROVIDER, self::REASON_ITEM_NOT_FOUND_AT_PROVIDER];

    /** @var string One of REASON_CODES */
    public string $reasonCode = self::REASON_FOLDER_NOT_FOUND_AT_PROVIDER;
}
