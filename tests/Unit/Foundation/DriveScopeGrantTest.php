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

    public function testTheEmptyTrashGrantAddsToWriteOnlyAndTravelsAsAnOptionalClaimKey(): void
    {
        $writeGrant = DriveScopeGrant::create(['worldFiles:12'], ['WRITE']);
        $this->assertFalse($writeGrant->grants('worldFiles:12', DriveScopeGrant::RIGHT_EMPTY_TRASH));
        $this->assertSame(['scopeKeys' => ['worldFiles:12'], 'rights' => ['READ', 'WRITE']], $writeGrant->toClaim(), 'no key without the grant');
        $emptyingGrant = DriveScopeGrant::create(['worldFiles:12'], ['WRITE'], true);
        $this->assertTrue($emptyingGrant->grants('worldFiles:12', DriveScopeGrant::RIGHT_EMPTY_TRASH));
        $this->assertFalse($emptyingGrant->grants('worldFiles:12', 'MANAGE'), 'nothing else of MANAGE');
        $this->assertFalse($emptyingGrant->grants('worldFiles:13', DriveScopeGrant::RIGHT_EMPTY_TRASH));
        $this->assertSame(['scopeKeys' => ['worldFiles:12'], 'rights' => ['READ', 'WRITE'], 'canEmptyTrash' => true], $emptyingGrant->toClaim());
        $namedGrant = DriveScopeGrant::create(['library'], [DriveScopeGrant::RIGHT_EMPTY_TRASH]);
        $this->assertSame(['READ', 'WRITE'], $namedGrant->rights, 'EMPTY_TRASH implies WRITE and is never a claimed right');
        $this->assertTrue($namedGrant->canEmptyTrash);
        $manageGrant = DriveScopeGrant::create(['library'], ['MANAGE'], true);
        $this->assertTrue($manageGrant->grants('library', DriveScopeGrant::RIGHT_EMPTY_TRASH));
        $this->assertArrayNotHasKey('canEmptyTrash', $manageGrant->toClaim(), 'MANAGE empties the trash already');
        $driveCallContext = new DriveCallContext();
        $driveCallContext->unrestrictedRights = ['WRITE'];
        $this->assertFalse($driveCallContext->holdsRight(['anything'], DriveScopeGrant::RIGHT_EMPTY_TRASH), 'unrestricted: through MANAGE only');
        $driveCallContext->scopeGrants->add($emptyingGrant);
        $this->assertTrue($driveCallContext->holdsRight(['worldFiles:12'], DriveScopeGrant::RIGHT_EMPTY_TRASH));
        $this->assertSame([$emptyingGrant->toClaim()], $driveCallContext->toClaims()['scopeGrants']);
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
