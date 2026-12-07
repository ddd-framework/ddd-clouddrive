<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Domain\AI\Exceptions\Connections\AgentConnectionExpiredException;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionGrantRevokedException;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionProviderException;
use DDD\Domain\AI\Exceptions\Connections\AgentConnectionRefusedException;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalAccessDeniedAtProviderException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalNotFoundAtProviderException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalProviderUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveExternalSpaceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Error answers of the host's drive routes: the service's internals (release, status, ids) only for an administrator,
 * the one shape of a connected drive's refusals with its `reasonCode`, and the search kind TEXT taking CODE files.
 */
class DriveErrorAnswersUnitTest extends TestCase
{
    public function testServiceInternalsAreLeftOutForEveryoneButAnAdministrator(): void
    {
        $forPartner = DriveServiceNotFoundException::fromServiceAnswer(404, 'Node 17770 not found in space 9. [drive service release 0.1.1-dev.20261203.1]', null);
        $forPartner->serviceRelease = '0.1.1-dev.20261203.1';
        DriveServiceClient::applyAnswerAudience($forPartner, false);
        $partnerAnswer = static::answerOf($forPartner);
        $this->assertSame('Node not found in space.', $partnerAnswer['error']);
        $this->assertArrayNotHasKey('serviceRelease', $partnerAnswer);
        $this->assertArrayNotHasKey('serviceStatus', $partnerAnswer);
        $this->assertArrayNotHasKey('epoch', $partnerAnswer);
        $this->assertStringContainsString('17770', $forPartner->getMessage(), 'the logs keep everything');
        $this->assertStringContainsString('0.1.1-dev', $forPartner->getMessage());

        $forAdministrator = DriveServiceNotFoundException::fromServiceAnswer(404, 'Node 17770 not found. [drive service release 0.1.1-dev.20261203.1]', null);
        $forAdministrator->serviceRelease = '0.1.1-dev.20261203.1';
        DriveServiceClient::applyAnswerAudience($forAdministrator, true);
        $administratorAnswer = static::answerOf($forAdministrator);
        $this->assertSame('Node 17770 not found. [drive service release 0.1.1-dev.20261203.1]', $administratorAnswer['error']);
        $this->assertSame('0.1.1-dev.20261203.1', $administratorAnswer['serviceRelease']);
        $this->assertSame(404, $administratorAnswer['serviceStatus']);

        $serviceFailure = DriveServiceUnavailableException::fromServiceAnswer(500, 'The drive service answered 500. [drive service release 0.1.1-dev.20261203.1]', null);
        DriveServiceClient::applyAnswerAudience($serviceFailure, false);
        $this->assertSame('The drive service answered 500.', static::answerOf($serviceFailure)['error'], 'the status sentence stays, the release goes');

        $locationNotFound = DriveLocationNotFoundException::forMissingSegment(9, 'Berichte/2026', '2026', null);
        $locationNotFound->serviceRelease = '0.1.1';
        DriveServiceClient::applyAnswerAudience($locationNotFound, false);
        $this->assertArrayNotHasKey('serviceRelease', static::answerOf($locationNotFound));
    }

    public function testIdsAndPrincipalKeysLeaveTheSentence(): void
    {
        $cases = [
            'Item 999999999 not found.' => 'Item not found.',
            'The node #5 is locked by transfer 77.' => 'The node is locked by transfer.',
            'Created by account:7 in space 12 (id 3).' => 'Created by … in space.',
            'Versions 4, 5 of file 18 are gone.' => 'Versions of file are gone.',
            'At most 200 node ids per list.' => 'At most 200 node ids per list.',
            'The file is larger than 104857600 bytes.' => 'The file is larger than 104857600 bytes.',
            '[drive service release 0.1.1]' => 'The file service refused the request.',
        ];
        foreach ($cases as $message => $expected) {
            $this->assertSame($expected, DriveServiceClient::removeInternalsFromMessage($message), $message);
        }
    }

    public function testACommandOrWorkerWithoutAPersonMaySeeTheInternals(): void
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        $this->assertTrue($driveCallContextsService->mayExposeServiceInternals(), 'no signed-in person on the command line: the output is a log');
    }

    public function testEveryRefusalOfAConnectedDriveHasOneShapeWithAReasonCode(): void
    {
        $externalDriveAdminService = new class extends ExternalDriveAdminService {
            public ?Throwable $unavailable = null;

            protected function throwIfSpaceUnavailable(DriveSpace $driveSpace, int $accountId): void
            {
                if ($this->unavailable !== null) {
                    throw $this->unavailable;
                }
            }

            protected function completeRefusal(
                DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException $refusal,
                DriveSpace $driveSpace,
                ?int $driveExternalItemId
            ): DriveExternalSpaceUnavailableException|DriveExternalNotFoundAtProviderException|DriveExternalAccessDeniedAtProviderException|DriveExternalProviderUnavailableException {
                $refusal->driveSpaceId ??= (int)$driveSpace->id;
                $refusal->driveExternalItemId ??= $driveExternalItemId;
                $refusal->agentConnectionId ??= 41;
                return $refusal;
            }

            public function runRead(DriveSpace $driveSpace, ?int $driveExternalItemId, string $notFoundReasonCode, callable $read): mixed
            {
                return $this->runPlaceRead($driveSpace, 7, $driveExternalItemId, $notFoundReasonCode, $read);
            }

            /** The gate wraps a provider's failure: the status is read through the chain */
            public function throwWrappedProviderFailure(): never
            {
                throw new AgentConnectionProviderException('The provider of "Drive" answered with an error.', previous: AgentConnectionProviderException::withProviderStatus('The drive provider failed (404): File not found.', 404));
            }

            public function throwUnknownFolder(): never
            {
                throw DriveExternalNotFoundAtProviderException::forReason(DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER, 'Folder not found in this drive.', null, 101, 500);
            }
        };
        $driveSpace = new DriveSpace();
        $driveSpace->id = 101;
        $folderReason = DriveExternalNotFoundAtProviderException::REASON_FOLDER_NOT_FOUND_AT_PROVIDER;

        $folderGone = $externalDriveAdminService->translateProviderFailure(AgentConnectionRefusedException::withProviderStatus('The drive provider refused (404): File not found: 1abc.', 404), $driveSpace, 7, 413, $folderReason);
        $this->assertInstanceOf(DriveExternalNotFoundAtProviderException::class, $folderGone);
        $this->assertSame(404, $folderGone->getCode());
        $this->assertSame(
            ['error' => 'The folder no longer exists at the provider.', 'reasonCode' => 'FOLDER_NOT_FOUND_AT_PROVIDER', 'agentConnectionId' => 41, 'driveSpaceId' => 101, 'driveExternalItemId' => 413],
            static::shapeOf($folderGone),
            'the one shape'
        );

        $itemGone = $externalDriveAdminService->translateProviderFailure(AgentConnectionRefusedException::withProviderStatus('The drive provider refused (410): gone', 410), $driveSpace, 7, 418, DriveExternalNotFoundAtProviderException::REASON_ITEM_NOT_FOUND_AT_PROVIDER);
        $this->assertSame('ITEM_NOT_FOUND_AT_PROVIDER', $itemGone->reasonCode);

        $denied = $externalDriveAdminService->translateProviderFailure(AgentConnectionRefusedException::withProviderStatus('The drive provider refused (403): The user does not have sufficient permissions.', 403), $driveSpace, 7, 413, $folderReason);
        $this->assertInstanceOf(DriveExternalAccessDeniedAtProviderException::class, $denied);
        $this->assertSame(403, $denied->getCode());
        $this->assertSame('ACCESS_DENIED_AT_PROVIDER', static::shapeOf($denied)['reasonCode']);
        $this->assertStringContainsString('sufficient permissions', $denied->getMessage());

        $failed = $externalDriveAdminService->translateProviderFailure(AgentConnectionProviderException::withProviderStatus('The drive provider failed (503): backend error', 503), $driveSpace, 7, null, $folderReason);
        $this->assertInstanceOf(DriveExternalProviderUnavailableException::class, $failed);
        $this->assertSame(502, $failed->getCode());
        $this->assertSame(['reasonCode' => 'PROVIDER_UNAVAILABLE', 'agentConnectionId' => 41, 'driveSpaceId' => 101, 'driveExternalItemId' => null], array_slice(static::shapeOf($failed), 1, null, true));

        $expired = $externalDriveAdminService->translateProviderFailure(new AgentConnectionExpiredException('Google refused the refresh (invalid_grant): connect again.'), $driveSpace, 7, 413, $folderReason);
        $this->assertInstanceOf(DriveExternalSpaceUnavailableException::class, $expired);
        $this->assertSame('CONNECTION_EXPIRED', $expired->reasonCode);
        $this->assertSame(403, $expired->getCode());
        $this->assertStringContainsString('has expired', $expired->getMessage());

        // a refused refresh (GRANT_REVOKED) asks for the same step, with its own sentence
        $revoked = $externalDriveAdminService->translateProviderFailure(new AgentConnectionGrantRevokedException('Google refused the refresh (invalid_grant): connect again.'), $driveSpace, 7, 413, $folderReason);
        $this->assertInstanceOf(DriveExternalSpaceUnavailableException::class, $revoked);
        $this->assertSame('CONNECTION_EXPIRED', $revoked->reasonCode);
        $this->assertSame(403, $revoked->getCode());
        $this->assertStringContainsString('revoked at the provider', $revoked->getMessage());

        // the gate marked the connection expired during the call: its state wins over the provider's sentence
        $externalDriveAdminService->unavailable = DriveExternalSpaceUnavailableException::forReason(DriveExternalSpaceUnavailableException::REASON_CONNECTION_EXPIRED, 'The connection "Drive" has expired.', 41, 101);
        $expiredDuringCall = $externalDriveAdminService->translateProviderFailure(new AgentConnectionRefusedException('The connection "Drive" has expired: its owner must connect it again.'), $driveSpace, 7, 413, $folderReason);
        $this->assertSame(['error' => 'The connection "Drive" has expired.', 'reasonCode' => 'CONNECTION_EXPIRED', 'agentConnectionId' => 41, 'driveSpaceId' => 101, 'driveExternalItemId' => 413], static::shapeOf($expiredDuringCall));
        $externalDriveAdminService->unavailable = null;

        $guard = new AgentConnectionRefusedException('The level of this connection does not allow writing.');
        $this->assertSame($guard, $externalDriveAdminService->translateProviderFailure($guard, $driveSpace, 7, null, $folderReason), 'a guard\'s refusal stays itself');

        try {
            $externalDriveAdminService->runRead($driveSpace, 413, $folderReason, $externalDriveAdminService->throwWrappedProviderFailure(...));
            $this->fail('the read is refused');
        } catch (DriveExternalNotFoundAtProviderException $notFoundAtProvider) {
            $this->assertSame(413, $notFoundAtProvider->driveExternalItemId);
        }
        try {
            $externalDriveAdminService->runRead($driveSpace, 500, $folderReason, $externalDriveAdminService->throwUnknownFolder(...));
            $this->fail('the read is refused');
        } catch (DriveExternalNotFoundAtProviderException $unknownFolder) {
            $this->assertSame(41, $unknownFolder->agentConnectionId, 'a refusal of our own gets the connection filled in');
        }
        $this->assertNull(ExternalDriveAdminService::findProviderStatus(new AgentConnectionRefusedException('The drive provider refused (404): x')), 'the sentence is never read');
        $this->assertSame(401, ExternalDriveAdminService::findProviderStatus(AgentConnectionProviderException::withProviderStatus('x', 401)));
        $this->assertInstanceOf(
            DriveExternalAccessDeniedAtProviderException::class,
            $externalDriveAdminService->translateProviderFailure(AgentConnectionProviderException::withProviderStatus('The drive provider failed (401): invalid credentials', 401), $driveSpace, 7, null, $folderReason),
            'a 401 is no outage'
        );
        $unknownStatus = $externalDriveAdminService->translateProviderFailure(new AgentConnectionProviderException('The drive provider did not answer: timeout'), $driveSpace, 7, null, $folderReason);
        $this->assertInstanceOf(DriveExternalProviderUnavailableException::class, $unknownStatus, 'no answer: unavailable');
    }

    public function testTheTextKindTakesCodeFiles(): void
    {
        $this->assertSame(['TEXT', 'CODE'], DriveSearchRequest::findFamiliesOfKind(DriveSearchRequest::KIND_TEXT));
        $this->assertSame(['PDF'], DriveSearchRequest::findFamiliesOfKind(DriveSearchRequest::KIND_PDF));
        $this->assertSame([], DriveSearchRequest::findFamiliesOfKind(DriveSearchRequest::KIND_FOLDER));
        $this->assertSame([], DriveSearchRequest::findFamiliesOfKind(DriveSearchRequest::KIND_GOOGLE_DOC));
    }

    /** @return array<string, mixed> the error answer's JSON of an exception */
    protected static function answerOf(Exception $exception): array
    {
        return (array)json_decode((string)json_encode($exception->toObject()), true);
    }

    /** @return array<string, mixed> the fields of the one refusal shape, in that order */
    protected static function shapeOf(Throwable $refusal): array
    {
        $answer = $refusal instanceof Exception ? static::answerOf($refusal) : [];
        $shape = [];
        foreach (['error', 'reasonCode', 'agentConnectionId', 'driveSpaceId', 'driveExternalItemId'] as $key) {
            $shape[$key] = $answer[$key] ?? null;
        }
        return $shape;
    }
}
