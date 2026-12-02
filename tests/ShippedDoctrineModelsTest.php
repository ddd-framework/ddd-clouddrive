<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive;

use DDD\Testing\Modules\ShippedDoctrineModelsTestCase;

/**
 * Every DB repository of the client (the mirror tables of connected drives, the host's feed cursor and outbox) ships
 * its Doctrine model; the drive's own entities have none (they are REMOTE).
 */
class ShippedDoctrineModelsTest extends ShippedDoctrineModelsTestCase
{
    protected function getPackageRootDirectory(): string
    {
        return dirname(__DIR__);
    }
}
