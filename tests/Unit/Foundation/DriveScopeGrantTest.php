<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use PHPUnit\Framework\TestCase;

class DriveScopeGrantTest extends TestCase
{
    public function testAHigherRightImpliesTheLowerOnesAndNotTheReverse(): void
    {
        $this->assertSame(['READ', 'WRITE', 'MANAGE'], DriveScopeGrant::withImpliedRights(['MANAGE']));
        $this->assertSame(['READ', 'WRITE'], DriveScopeGrant::withImpliedRights(['WRITE', 'READ']));
        $this->assertSame(['READ'], DriveScopeGrant::withImpliedRights(['READ', 'UNKNOWN']));
        $this->assertSame([], DriveScopeGrant::withImpliedRights([]));
        $writeGrant = DriveScopeGrant::create(['worldFiles:12'], ['WRITE']);
        $this->assertTrue($writeGrant->grants('worldFiles:12', 'READ'));
        $this->assertTrue($writeGrant->grants('worldFiles:12', 'WRITE'));
        $this->assertFalse($writeGrant->grants('worldFiles:12', 'MANAGE'));
        $this->assertFalse($writeGrant->grants('worldFiles:13', 'READ'));
    }

    public function testAKeyEndingInStarMatchesByPrefixOnly(): void
    {
        $prefixGrant = DriveScopeGrant::create(['worldFiles:*'], ['READ']);
        $this->assertTrue($prefixGrant->grants('worldFiles:7', 'READ'));
        $this->assertFalse($prefixGrant->grants('worldFilesX:7', 'READ'));
        $this->assertFalse($prefixGrant->grants('agentDrive:world:7', 'READ'));
    }

    public function testClaimsOfAUserCarryGrantsAndOfSystemNone(): void
    {
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:5';
        $driveCallContext->onBehalfOfPrincipalKey = 'account:9';
        $driveCallContext->unrestrictedRights = ['WRITE'];
        $driveScopeGrant = DriveScopeGrant::create(['library'], ['READ']);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        $claims = $driveCallContext->toClaims();
        $this->assertSame('USER', $claims['mode']);
        $this->assertSame(['READ', 'WRITE'], $claims['unrestrictedRights']);
        $this->assertSame([['scopeKeys' => ['library'], 'rights' => ['READ']]], $claims['scopeGrants']);
        $this->assertSame('account:9', $claims['onBehalfOfPrincipalKey']);
        $this->assertTrue($driveCallContext->holdsRight(['anything'], 'WRITE'));
        $this->assertFalse($driveCallContext->holdsRight(['anything'], 'MANAGE'));
        $systemClaims = DriveCallContext::forSystem('customer-files-purge')->toClaims();
        $this->assertSame(['mode' => 'SYSTEM', 'principalKey' => 'system:customer-files-purge', 'audience' => 'INTERNAL'], $systemClaims);
        $this->assertSame(12, DriveCallContext::accountIdOfPrincipalKey('account:12'));
        $this->assertNull(DriveCallContext::accountIdOfPrincipalKey('system:x'));
    }
}
