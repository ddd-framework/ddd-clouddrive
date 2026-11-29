<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\Fakes;

use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;

/** The content route's service without the accounts table: the account a token is entered as is recorded */
class ExternalTestDriveContentStreamsService extends DriveContentStreamsService
{
    /** @var int[] the accounts of the tokens that were fetched */
    public array $enteredAccountIds = [];

    protected function enterAccountOfToken(DriveContentToken $driveContentToken): void
    {
        $this->enteredAccountIds[] = (int)$driveContentToken->accountId;
    }
}
