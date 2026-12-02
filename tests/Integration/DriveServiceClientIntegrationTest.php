<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Tests\CloudDrive\Integration\Support\DriveServerTestCase;

/**
 * The transport against the real server: credential, signed context with `cb`, large contexts registered (A1),
 * operation keys with replay, the client's exceptions for 401/403/404 and SYSTEM_ONLY.
 */
class DriveServiceClientIntegrationTest extends DriveServerTestCase
{
    public function testSystemCreatesASpaceByKeyAndAReplayAnswersTheSameSpace(): void
    {
        $spaceKey = static::uniqueKey('test');
        $body = ['spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Smoke', 'scopeKeys' => ['smoke:' . $spaceKey]];
        $operationKey = static::getDriveServiceClient()->newOperationKey('k1');
        $first = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], $body, $operationKey));
        $second = $this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], $body, $operationKey));
        /** @var DriveSpace $driveSpace */
        $driveSpace = $first->hydrate('driveSpace', DriveSpace::class);
        $this->assertInstanceOf(DriveSpace::class, $driveSpace);
        $this->assertSame($spaceKey, $driveSpace->spaceKey ?? null);
        $this->assertSame($driveSpace->id, $second->hydrate('driveSpace', DriveSpace::class)->id);
        $this->assertTrue($second->isReplayed());
    }

    public function testAUserWithoutAGrantGets404AndAUserCallOnASystemRouteGets403(): void
    {
        $spaceKey = static::uniqueKey('test');
        $driveSpaceId = $this->createSpace($spaceKey, ['scope:' . $spaceKey]);
        $this->asUser('account:1', ['scope:other'], [DriveScopeGrant::RIGHT_READ], function () use ($driveSpaceId): void {
            try {
                static::getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId);
                $this->fail('A space without a grant must answer 404.');
            } catch (DriveServiceNotFoundException $exception) {
                $this->assertSame(404, $exception->serviceStatus);
            }
        });
        $this->asUser('account:1', ['scope:' . $spaceKey], [DriveScopeGrant::RIGHT_READ], function () use ($driveSpaceId, $spaceKey): void {
            $this->assertSame($driveSpaceId, (int)static::getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId)->hydrate('driveSpace', DriveSpace::class)->id);
            try {
                static::getDriveServiceClient()->requestJson('GET', '/system/spaces/keys/' . rawurlencode($spaceKey));
                $this->fail('A USER call on a SYSTEM route must answer 403.');
            } catch (DriveServiceForbiddenException $exception) {
                $this->assertSame('SYSTEM_ONLY', $exception->reasonCode);
            }
        });
    }

    public function testALargeContextIsRegisteredAndSentById(): void
    {
        $spaceKey = static::uniqueKey('test');
        $driveSpaceId = $this->createSpace($spaceKey, ['scope:' . $spaceKey]);
        $manyScopeKeys = array_map(static fn(int $index): string => 'worldFiles:' . (100000 + $index), range(1, 400));
        $manyScopeKeys[] = 'scope:' . $spaceKey;
        $driveCallContext = new DriveCallContext();
        $driveCallContext->principalKey = 'account:2';
        $driveScopeGrant = DriveScopeGrant::create($manyScopeKeys, [DriveScopeGrant::RIGHT_READ]);
        $driveCallContext->scopeGrants->add($driveScopeGrant);
        $jws = static::getDriveServiceClient()->getDriveCallContextSigner()->sign($driveCallContext, 'GET', '/api/drive/spaces/' . $driveSpaceId);
        $this->assertGreaterThanOrEqual(DriveServiceClient::CONTEXT_REGISTRATION_THRESHOLD_BYTES, strlen($jws));
        $driveServiceResponse = static::getDriveServiceClient()->requestJson('GET', '/spaces/' . $driveSpaceId, [], null, null, $driveCallContext);
        $this->assertSame($driveSpaceId, (int)$driveServiceResponse->hydrate('driveSpace', DriveSpace::class)->id);
    }

    public function testAnUnknownCredentialIsRefusedAsUnavailable(): void
    {
        $driveServiceClient = static::getDriveServiceClient();
        $driveServiceClient->setSettings(['credential' => 'not-the-credential'] + $this->driveTestServer->buildClientSettings());
        $this->expectException(DriveServiceUnavailableException::class);
        $this->asSystem(fn() => $driveServiceClient->requestJson('GET', '/settings'));
    }

    /** @param string[] $scopeKeys */
    protected function createSpace(string $spaceKey, array $scopeKeys): int
    {
        return (int)$this->asSystem(fn() => static::getDriveServiceClient()->requestJson('PUT', '/system/spaces/keys/' . rawurlencode($spaceKey), [], [
            'spaceKind' => 'default', 'audience' => 'INTERNAL', 'title' => 'Test ' . $spaceKey, 'scopeKeys' => $scopeKeys,
        ], DriveServiceClient::OPERATION_KEY_AUTO))->hydrate('driveSpace', DriveSpace::class)->id;
    }
}
