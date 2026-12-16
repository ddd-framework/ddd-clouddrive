<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Usage;

use DDD\Domain\AI\Entities\UsageLogs\Enums\AIUsageInitiator;
use DDD\Domain\AI\Services\AIUsageEnvelopesService;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidate;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidatesPage;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope;
use DDD\Domain\CloudDrive\Services\Search\DriveSearchQueryTranslationService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Presentation\Api\Admin\CloudDrive\CloudDriveControllerTrait;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveCrossSpaceSearchGetResponseDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodesGetResponseDto;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Tests\CloudDrive\Unit\Captions\ScriptedDriveCaptionsService;
use PHPUnit\Framework\TestCase;

/**
 * The drive's model calls outside an agent turn run in an AI usage envelope of their own, so a host gate that refuses
 * calls without one lets them through: the caption run opens `ENVELOPE.CLOUDDRIVE.CAPTIONS` (billing no account) and
 * closes it; inside an open envelope no new one is opened; the screen's search gets its query translated under
 * `ENVELOPE.CLOUDDRIVE.SEARCH.QUERY_TRANSLATION`; a call the gate refuses is not cached as a failed translation; the
 * rerank runs under `ENVELOPE.CLOUDDRIVE.SEARCH.RERANK`.
 */
class DriveAIUsageEnvelopesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(CloudDriveModule::AI_USAGE_ENVELOPES_SERVICE_CLASS) || !class_exists(CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS)) {
            self::markTestSkipped('mgamadeus/ddd-ai with usage envelopes and image captions is not installed');
        }
        static::getAIUsageEnvelopesService()->reset();
        EnvelopeGatedArgusDriveQueryTranslation::resetRecordings();
    }

    protected function tearDown(): void
    {
        if (class_exists(CloudDriveModule::AI_USAGE_ENVELOPES_SERVICE_CLASS)) {
            static::getAIUsageEnvelopesService()->reset();
        }
        parent::tearDown();
    }

    public function testACaptionRunWithoutAnOpenEnvelopeOpensTheDrivesOwnAndClosesIt(): void
    {
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->candidatesPages = [static::buildCandidatesPage([11, 12])];

        $driveCaptionRun = $driveCaptionsService->generateCaptions();

        self::assertSame(['CAPTIONED' => 2], $driveCaptionRun->entries->countByOutcome());
        self::assertSame(
            [DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_CAPTIONS, DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_CAPTIONS],
            $driveCaptionsService->scriptedAIImageCaptionService->envelopeScopesOfCalls,
            'one envelope of the drive around every model call of the run'
        );
        self::assertFalse(static::getAIUsageEnvelopesService()->hasActiveEnvelope(), 'closed after the run');
    }

    public function testACaptionRunInsideAnOpenEnvelopeOpensNoNewOne(): void
    {
        $aIUsageEnvelopesService = static::getAIUsageEnvelopesService();
        $outerEnvelopeContext = $aIUsageEnvelopesService->openEnvelope(7, 'ENVELOPE.HOST.JOB', AIUsageInitiator::MESSENGER);
        $driveCaptionsService = new ScriptedDriveCaptionsService();
        $driveCaptionsService->candidatesPages = [static::buildCandidatesPage([21])];

        $driveCaptionsService->generateCaptions();

        self::assertSame(['ENVELOPE.HOST.JOB'], $driveCaptionsService->scriptedAIImageCaptionService->envelopeScopesOfCalls);
        self::assertSame(1, $aIUsageEnvelopesService->getNestingDepth(), 'the outer envelope stays open, no inner one');
        self::assertSame($outerEnvelopeContext->envelopeId, $aIUsageEnvelopesService->getCurrentEnvelopeId());
    }

    public function testTheScreensSearchGetsItsQueryTranslatedUnderTheDrivesEnvelope(): void
    {
        $driveSearchQueryTranslationService = new ModelServiceDriveSearchQueryTranslationService();
        $driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model'];
        $controller = static::buildRecordingController($driveSearchQueryTranslationService);

        $firstResponseDto = $controller->searchDriveNodesAcrossSpaces(static::buildCrossSpaceRequestDto('auge', true));
        self::assertTrue($firstResponseDto->queryTranslationPending);
        $driveSearchQueryTranslationService->terminate();

        self::assertSame([DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_QUERY_TRANSLATION], EnvelopeGatedArgusDriveQueryTranslation::$envelopeScopesOfCalls);
        self::assertSame([null], EnvelopeGatedArgusDriveQueryTranslation::$envelopeAccountIdsOfCalls, 'tenant-wide: no billed account');
        self::assertFalse(static::getAIUsageEnvelopesService()->hasActiveEnvelope(), 'closed after the call');

        $secondResponseDto = $controller->searchDriveNodesAcrossSpaces(static::buildCrossSpaceRequestDto('auge', null));
        self::assertFalse($secondResponseDto->queryTranslationPending);
        self::assertSame('eye|eyes', $controller->forwardedQuery['translatedTerms'] ?? null, 'translated, not searched untranslated');
    }

    public function testATranslationInsideAnOpenEnvelopeStaysInIt(): void
    {
        $aIUsageEnvelopesService = static::getAIUsageEnvelopesService();
        $aIUsageEnvelopesService->openEnvelope(5, 'ENVELOPE.AI.CONVERSATION.TURN');
        $driveSearchQueryTranslationService = new ModelServiceDriveSearchQueryTranslationService();
        $driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model'];

        self::assertSame(['eye', 'eyes'], $driveSearchQueryTranslationService->translateQuery('auge')->terms);
        self::assertSame(['ENVELOPE.AI.CONVERSATION.TURN'], EnvelopeGatedArgusDriveQueryTranslation::$envelopeScopesOfCalls);
        self::assertSame(1, $aIUsageEnvelopesService->getNestingDepth());
    }

    public function testACallTheGateRefusesIsNotCachedAsAFailedTranslation(): void
    {
        EnvelopeGatedArgusDriveQueryTranslation::$isRefusingEveryCall = true;
        $driveSearchQueryTranslationService = new ModelServiceDriveSearchQueryTranslationService();
        $driveSearchQueryTranslationService->settings = ['model' => 'cheap-text-model'];

        $refusedTranslation = $driveSearchQueryTranslationService->translateQuery('auge');
        self::assertSame([], $refusedTranslation->terms);
        self::assertSame([], $driveSearchQueryTranslationService->cachedValuesByKey, 'no failure kept for the refusal');
        self::assertFalse(static::getAIUsageEnvelopesService()->hasActiveEnvelope(), 'the envelope is closed after the throw');

        EnvelopeGatedArgusDriveQueryTranslation::$isRefusingEveryCall = false;
        self::assertSame(['eye', 'eyes'], $driveSearchQueryTranslationService->translateQuery('auge')->terms, 'the next search asks again');
        self::assertSame(2, $driveSearchQueryTranslationService->modelCallCount);
    }

    public function testTheRerankRunsUnderTheDrivesEnvelopeWhenNoneIsOpen(): void
    {
        $recordingDriveSearchPassageRerankService = new RecordingDriveSearchPassageRerankService();

        self::assertSame([1, 0], $recordingDriveSearchPassageRerankService->rerankPassageIndicesWithinDeadline('auge', ['a', 'b'], 0));
        self::assertSame([DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_RERANK], $recordingDriveSearchPassageRerankService->envelopeScopesOfCalls);
        self::assertFalse(static::getAIUsageEnvelopesService()->hasActiveEnvelope());
    }

    public function testEveryEnvelopeScopeIsAnEnvelopeScope(): void
    {
        foreach (DriveAIUsageScope::ENVELOPE_SCOPES as $envelopeScope) {
            self::assertStringStartsWith('ENVELOPE.CLOUDDRIVE.', $envelopeScope);
        }
        self::assertCount(3, array_unique(DriveAIUsageScope::ENVELOPE_SCOPES));
    }

    /** @param int[] $driveNodeIds */
    protected static function buildCandidatesPage(array $driveNodeIds): DriveCaptionCandidatesPage
    {
        $driveCaptionCandidatesPage = new DriveCaptionCandidatesPage();
        $driveCaptionCandidatesPage->captionsEnabled = true;
        foreach ($driveNodeIds as $driveNodeId) {
            $driveCaptionCandidate = new DriveCaptionCandidate();
            $driveCaptionCandidate->driveNodeId = $driveNodeId;
            $driveCaptionCandidate->driveBlobId = 1000 + $driveNodeId;
            $driveCaptionCandidate->driveFileVersionId = 2000 + $driveNodeId;
            $driveCaptionCandidate->name = 'picture-' . $driveNodeId . '.jpg';
            $driveCaptionCandidatesPage->candidates->add($driveCaptionCandidate);
        }
        return $driveCaptionCandidatesPage;
    }

    protected static function buildCrossSpaceRequestDto(string $query, ?bool $translateQuery): DriveCrossSpaceSearchGetRequestDto
    {
        $requestDto = new DriveCrossSpaceSearchGetRequestDto();
        $requestDto->query = $query;
        $requestDto->inContent = true;
        $requestDto->translateQuery = $translateQuery;
        return $requestDto;
    }

    protected static function buildRecordingController(DriveSearchQueryTranslationService $driveSearchQueryTranslationService): object
    {
        return new class ($driveSearchQueryTranslationService) {
            use CloudDriveControllerTrait;

            /** @var array<string, mixed> the query the service would receive */
            public array $forwardedQuery = [];

            public function __construct(protected DriveSearchQueryTranslationService $recordingDriveSearchQueryTranslationService)
            {
            }

            protected function getDriveSearchQueryTranslationService(): DriveSearchQueryTranslationService
            {
                return $this->recordingDriveSearchQueryTranslationService;
            }

            protected function prepareCloudDriveAction(): void
            {
            }

            protected function applyHostStepsToListItems(?iterable $driveNodeListItems): void
            {
            }

            protected function forwardToDriveService(
                string $method,
                string $path,
                ?RequestDto $requestDto,
                string $responseDtoClass,
                bool $isMutating = false,
                array $excludedParameterNames = [],
                array $extraQuery = []
            ): RestResponseDto {
                $driveServiceRequestParts = $requestDto !== null ? static::buildDriveServiceRequestParts($requestDto, $excludedParameterNames) : null;
                $this->forwardedQuery = $extraQuery + ($driveServiceRequestParts?->query ?? []);
                $responseDto = new $responseDtoClass();
                if ($responseDto instanceof DriveCrossSpaceSearchGetResponseDto || $responseDto instanceof DriveNodesGetResponseDto) {
                    $responseDto->items = new DriveNodeListItems();
                }
                return $responseDto;
            }
        };
    }

    protected static function getAIUsageEnvelopesService(): AIUsageEnvelopesService
    {
        /** @var AIUsageEnvelopesService $aIUsageEnvelopesService */
        $aIUsageEnvelopesService = DDDService::instance()->getService(AIUsageEnvelopesService::class);
        return $aIUsageEnvelopesService;
    }
}
