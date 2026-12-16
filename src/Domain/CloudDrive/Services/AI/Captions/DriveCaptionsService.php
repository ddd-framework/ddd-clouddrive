<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\Captions;

use DDD\Domain\AI\Entities\ImageCaptions\AIImageCaption;
use DDD\Domain\AI\Services\ImageCaptions\AIImageCaptionService;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidate;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidates;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidatesPage;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRun;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionRunEntry;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentToken;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Services\Anchors\DriveSpaceAnchorsService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Domain\CloudDrive\Services\Usage\DriveAIUsageEnvelopesService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Machine captions of the drive's pictures without description, written by the host's vision model (mgamadeus/ddd-ai
 * `AIImageCaptionService`, needed for this class: {@see \DDD\Modules\CloudDrive\CloudDriveModule::AI_IMAGE_CAPTION_SERVICE_CLASS}).
 * The drive service lists the pictures (K19: no description, a READY TILE, no caption yet), this service reads each
 * picture's TILE (or PREVIEW) through E3 under a SYSTEM context, asks the model and writes the caption back (K20); the
 * service then indexes it with the file's facts, so the search finds the picture by what it shows.
 *
 * - **On by default** wherever a vision model resolves (`AI.imageCaption.model` / `AI.vision.defaultModel`); off by
 *   `CloudDrive.settings.captions.enabled` false, or per tenant at the service (`contentIndex.captions.enabled`).
 * - Input `captions.inputKind` (TILE, about 960 px; PREVIEW, about 2048 px); with
 *   `captions.secondPassWithPreviewWhenTextVisible` a picture whose TILE showed text is read once more from its PREVIEW
 *   and the second caption is kept. Language `captions.languageCode`, else the host's ({@see findCaptionLanguageCode()}).
 * - Every model call is booked by ddd-ai under `AI.IMAGE.CAPTION.<INPUT KIND>` (model, tokens, cost); a re-run with
 *   another model or input (`$modelName`, `$inputKind`, `$driveNodeIds`, `$sampleSize`) replaces the caption.
 * - The model calls of a run (not of a dry run) go out inside the usage envelope
 *   {@see DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_CAPTIONS} when none is open, else inside the open one
 *   ({@see DriveAIUsageEnvelopesService}): a host gate that refuses calls without an envelope lets them through.
 */
class DriveCaptionsService extends Service
{
    /** @var string The SYSTEM job of the service calls */
    public const string SYSTEM_JOB = 'captions';

    /** @var string Setting: captions on (true by default) */
    public const string SETTING_ENABLED = 'CloudDrive.settings.captions.enabled';

    /** @var string Setting: TILE or PREVIEW */
    public const string SETTING_INPUT_KIND = 'CloudDrive.settings.captions.inputKind';

    /** @var string Setting: a second look at the PREVIEW when the TILE showed text */
    public const string SETTING_SECOND_PASS = 'CloudDrive.settings.captions.secondPassWithPreviewWhenTextVisible';

    /** @var string Setting: the language of the captions; null = the host's */
    public const string SETTING_LANGUAGE_CODE = 'CloudDrive.settings.captions.languageCode';

    /** @var string Setting: pictures of one run when the caller names no limit */
    public const string SETTING_LIMIT = 'CloudDrive.settings.captions.limit';

    /** @var int Default of `captions.limit` */
    public const int DEFAULT_LIMIT = 100;

    /** @var int K19's page */
    public const int CANDIDATES_PAGE_SIZE = 200;

    /** @var int Node ids of one K19 call (the service takes at most 500) */
    public const int MAX_NODE_IDS_PER_CALL = 500;

    /** @var int Pages a sample is drawn from */
    public const int MAX_SAMPLE_PAGES = 25;

    /** @var int The largest picture read (a TILE or PREVIEW is a WebP far below it) */
    public const int MAX_PICTURE_BYTES = 8388608;

    /** @var string The language when neither the setting nor the host names one */
    public const string FALLBACK_LANGUAGE_CODE = 'en';

    /**
     * One caption run: pictures of K19 (or `$driveNodeIds`, or a stable sample of `$sampleSize` pictures, captioned or
     * not), each read, captioned and written back; `$isDryRun` lists them without a model call.
     *
     * @param int[] $driveNodeIds Only these files (a comparison on chosen pictures); they may have a caption
     */
    public function generateCaptions(
        ?int $limit = null,
        bool $isDryRun = false,
        ?string $modelName = null,
        ?string $inputKind = null,
        array $driveNodeIds = [],
        ?int $sampleSize = null
    ): DriveCaptionRun {
        $driveCaptionRun = new DriveCaptionRun();
        $driveCaptionRun->isDryRun = $isDryRun;
        $driveCaptionRun->inputKind = $this->resolveInputKind($inputKind);
        $aiImageCaptionService = $this->getAIImageCaptionService();
        $driveCaptionRun->model = $aiImageCaptionService->resolveCaptionModelName($modelName);
        $driveCaptionRun->offReason = $this->findCaptionsOffReason($modelName);
        if ($driveCaptionRun->offReason !== null) {
            return $driveCaptionRun;
        }
        $limit = max(1, $limit ?? $sampleSize ?? $this->getDefaultLimit());
        $driveCaptionCandidates = $this->findCandidatesOfRun($limit, $driveNodeIds, $sampleSize, $driveCaptionRun);
        if ($driveCaptionRun->offReason !== null) {
            return $driveCaptionRun;
        }
        $languageCode = $this->findCaptionLanguageCode();
        if ($isDryRun) {
            foreach ($driveCaptionCandidates->getElements() as $driveCaptionCandidate) {
                $driveCaptionRunEntry = $this->buildEntry($driveCaptionCandidate, DriveCaptionRunEntry::OUTCOME_WOULD_CAPTION, null);
                $driveCaptionRun->entries->add($driveCaptionRunEntry);
            }
            return $driveCaptionRun;
        }
        $this->getDriveAIUsageEnvelopesService()->runInEnvelopeUnlessOneIsOpen(
            DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_CAPTIONS,
            function () use ($driveCaptionCandidates, $driveCaptionRun, $languageCode, $modelName): void {
                foreach ($driveCaptionCandidates->getElements() as $driveCaptionCandidate) {
                    $driveCaptionRunEntry = $this->captionCandidate($driveCaptionCandidate, $languageCode, $driveCaptionRun->inputKind, $modelName);
                    $driveCaptionRun->entries->add($driveCaptionRunEntry);
                }
            }
        );
        return $driveCaptionRun;
    }

    /** Why the host makes no captions: its switch, no vision model (ddd-ai's reason); null when it does */
    public function findCaptionsOffReason(?string $modelName = null): ?string
    {
        if (Config::getSetting(self::SETTING_ENABLED) === false) {
            return 'captions are switched off on the host (' . self::SETTING_ENABLED . ')';
        }
        return $this->getAIImageCaptionService()->findCaptionsOffReason($modelName);
    }

    /** One picture: read, captioned (a second look at the PREVIEW when due), written back */
    protected function captionCandidate(DriveCaptionCandidate $driveCaptionCandidate, string $languageCode, string $inputKind, ?string $modelName): DriveCaptionRunEntry
    {
        $aiImageCaption = $this->captionPictureOfCandidate($driveCaptionCandidate, $languageCode, $inputKind, $modelName);
        $isSecondPass = false;
        if ($aiImageCaption->isWorthASecondPassWithPreview() && $driveCaptionCandidate->hasPreview && $this->isSecondPassWithPreviewOn()) {
            $previewCaption = $this->captionPictureOfCandidate($driveCaptionCandidate, $languageCode, AIImageCaption::INPUT_KIND_PREVIEW, $modelName);
            if ($previewCaption->isGenerated) {
                $previewCaption->inputTokens = ($previewCaption->inputTokens ?? 0) + ($aiImageCaption->inputTokens ?? 0);
                $previewCaption->outputTokens = ($previewCaption->outputTokens ?? 0) + ($aiImageCaption->outputTokens ?? 0);
                $previewCaption->costInUSD = ($previewCaption->costInUSD ?? 0.0) + ($aiImageCaption->costInUSD ?? 0.0);
                $aiImageCaption = $previewCaption;
                $isSecondPass = true;
            }
        }
        if (!$aiImageCaption->isGenerated) {
            return $this->buildEntry($driveCaptionCandidate, DriveCaptionRunEntry::OUTCOME_FAILED, $aiImageCaption->failureReason, $aiImageCaption);
        }
        try {
            $this->writeCaption($driveCaptionCandidate, $aiImageCaption);
        } catch (DriveServiceConflictException $driveServiceConflictException) {
            $outcome = $driveServiceConflictException->reasonCode === DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED
                ? DriveCaptionRunEntry::OUTCOME_CHANGED
                : DriveCaptionRunEntry::OUTCOME_FAILED;
            return $this->buildEntry($driveCaptionCandidate, $outcome, $driveServiceConflictException->getMessage(), $aiImageCaption);
        } catch (Throwable $throwable) {
            return $this->buildEntry($driveCaptionCandidate, DriveCaptionRunEntry::OUTCOME_FAILED, 'the caption was not written: ' . $throwable->getMessage(), $aiImageCaption);
        }
        $driveCaptionRunEntry = $this->buildEntry($driveCaptionCandidate, DriveCaptionRunEntry::OUTCOME_CAPTIONED, null, $aiImageCaption);
        $driveCaptionRunEntry->isSecondPass = $isSecondPass;
        return $driveCaptionRunEntry;
    }

    /** The caption of the candidate's TILE or PREVIEW; a picture that cannot be read is a caption with its reason */
    protected function captionPictureOfCandidate(DriveCaptionCandidate $driveCaptionCandidate, string $languageCode, string $inputKind, ?string $modelName): AIImageCaption
    {
        try {
            $pictureBytes = $this->readPictureOfCandidate($driveCaptionCandidate, $inputKind);
        } catch (Throwable $throwable) {
            return AIImageCaption::notGenerated('the ' . $inputKind . ' could not be read: ' . $throwable->getMessage(), $modelName, $inputKind);
        }
        if ($pictureBytes === null) {
            return AIImageCaption::notGenerated('the ' . $inputKind . ' is not ready', $modelName, $inputKind);
        }
        return $this->getAIImageCaptionService()->generateImageCaption(
            $pictureBytes,
            $languageCode,
            $inputKind,
            $modelName,
            AuthService::instance()->getAccount()
        );
    }

    /** The bytes of the candidate's TILE or PREVIEW (E3 under SYSTEM); null while it is not READY */
    protected function readPictureOfCandidate(DriveCaptionCandidate $driveCaptionCandidate, string $inputKind): ?string
    {
        $driveNode = new DriveNode();
        $driveNode->id = $driveCaptionCandidate->driveNodeId;
        $derivativeKind = $inputKind === AIImageCaption::INPUT_KIND_PREVIEW ? DriveContentToken::DERIVATIVE_PREVIEW : DriveContentToken::DERIVATIVE_TILE;
        return $this->getDriveCallContextsService()->runAsSystem(
            self::SYSTEM_JOB,
            $this->getDriveContentStreamsService()->readDerivativeContent(...),
            $driveNode,
            $driveCaptionCandidate->driveFileVersionId,
            $derivativeKind,
            self::MAX_PICTURE_BYTES
        );
    }

    /** K20: the caption for the candidate's blob */
    protected function writeCaption(DriveCaptionCandidate $driveCaptionCandidate, AIImageCaption $aiImageCaption): void
    {
        $this->getDriveCallContextsService()->runAsSystem(
            self::SYSTEM_JOB,
            $this->getDriveServiceClient()->requestJson(...),
            'PUT',
            '/system/nodes/' . $driveCaptionCandidate->driveNodeId . '/caption',
            [],
            [
                'driveBlobId' => $driveCaptionCandidate->driveBlobId,
                'text' => $aiImageCaption->text,
                'keywords' => $aiImageCaption->keywords,
                'visibleText' => $aiImageCaption->visibleText,
                'containsText' => $aiImageCaption->containsText,
                'languageCode' => $aiImageCaption->languageCode,
                'model' => $aiImageCaption->model,
                'inputKind' => $aiImageCaption->inputKind,
            ]
        );
    }

    /**
     * The pictures of a run: the named files, a stable sample (the same pictures on every run: lowest crc32 of the node
     * id among up to {@see MAX_SAMPLE_PAGES} pages, captioned ones included) or K19's pages up to `$limit`. The service's
     * refusal (tenant switch) is set as the run's off reason.
     *
     * @param int[] $driveNodeIds
     */
    protected function findCandidatesOfRun(int $limit, array $driveNodeIds, ?int $sampleSize, DriveCaptionRun $driveCaptionRun): DriveCaptionCandidates
    {
        $driveCaptionCandidates = new DriveCaptionCandidates();
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn (int $driveNodeId): bool => $driveNodeId > 0)));
        if ($driveNodeIds !== []) {
            foreach (array_chunk($driveNodeIds, self::MAX_NODE_IDS_PER_CALL) as $driveNodeIdsOfCall) {
                $driveCaptionCandidatesPage = $this->findCandidatesPage(self::MAX_NODE_IDS_PER_CALL, null, $driveNodeIdsOfCall, true);
                if (!$driveCaptionCandidatesPage->captionsEnabled) {
                    $driveCaptionRun->offReason = 'the drive service takes no captions: ' . $driveCaptionCandidatesPage->captionsOffReason;
                    return $driveCaptionCandidates;
                }
                foreach ($driveCaptionCandidatesPage->candidates->getElements() as $driveCaptionCandidate) {
                    if ($driveCaptionCandidates->count() < $limit) {
                        $driveCaptionCandidates->add($driveCaptionCandidate);
                    }
                }
            }
            return $driveCaptionCandidates;
        }
        $isSample = $sampleSize !== null;
        $collectedCandidates = [];
        $afterNodeId = null;
        for ($pageNumber = 0; $pageNumber < ($isSample ? self::MAX_SAMPLE_PAGES : PHP_INT_MAX); $pageNumber++) {
            $driveCaptionCandidatesPage = $this->findCandidatesPage(self::CANDIDATES_PAGE_SIZE, $afterNodeId, [], $isSample);
            if (!$driveCaptionCandidatesPage->captionsEnabled) {
                $driveCaptionRun->offReason = 'the drive service takes no captions: ' . $driveCaptionCandidatesPage->captionsOffReason;
                return $driveCaptionCandidates;
            }
            foreach ($driveCaptionCandidatesPage->candidates->getElements() as $driveCaptionCandidate) {
                $collectedCandidates[] = $driveCaptionCandidate;
            }
            $afterNodeId = $driveCaptionCandidatesPage->nextAfterNodeId;
            if ($afterNodeId === null || (!$isSample && count($collectedCandidates) >= $limit)) {
                break;
            }
        }
        if ($isSample) {
            usort($collectedCandidates, static fn (DriveCaptionCandidate $candidate, DriveCaptionCandidate $otherCandidate): int => [crc32((string)$candidate->driveNodeId), $candidate->driveNodeId] <=> [crc32((string)$otherCandidate->driveNodeId), $otherCandidate->driveNodeId]);
        }
        foreach (array_slice($collectedCandidates, 0, $limit) as $driveCaptionCandidate) {
            $driveCaptionCandidates->add($driveCaptionCandidate);
        }
        return $driveCaptionCandidates;
    }

    /**
     * K19, one page
     *
     * @param int[] $driveNodeIds
     */
    protected function findCandidatesPage(int $limit, ?int $afterNodeId, array $driveNodeIds, bool $includeCaptioned): DriveCaptionCandidatesPage
    {
        $query = ['limit' => $limit];
        if ($afterNodeId !== null) {
            $query['afterNodeId'] = $afterNodeId;
        }
        if ($driveNodeIds !== []) {
            $query['nodeIds'] = implode(',', $driveNodeIds);
        }
        if ($includeCaptioned) {
            $query['includeCaptioned'] = 'true';
        }
        $driveServiceResponse = $this->getDriveCallContextsService()->runAsSystem(
            self::SYSTEM_JOB,
            $this->getDriveServiceClient()->requestJson(...),
            'GET',
            '/system/captions/candidates',
            $query
        );
        /** @var DriveCaptionCandidatesPage $driveCaptionCandidatesPage */
        $driveCaptionCandidatesPage = $driveServiceResponse->hydrateBody(DriveCaptionCandidatesPage::class);
        return $driveCaptionCandidatesPage;
    }

    protected function buildEntry(DriveCaptionCandidate $driveCaptionCandidate, string $outcome, ?string $reason, ?AIImageCaption $aiImageCaption = null): DriveCaptionRunEntry
    {
        $driveCaptionRunEntry = new DriveCaptionRunEntry();
        $driveCaptionRunEntry->driveNodeId = $driveCaptionCandidate->driveNodeId;
        $driveCaptionRunEntry->name = $driveCaptionCandidate->name;
        $driveCaptionRunEntry->outcome = $outcome;
        $driveCaptionRunEntry->reason = $reason;
        if ($aiImageCaption !== null) {
            $driveCaptionRunEntry->model = $aiImageCaption->model;
            $driveCaptionRunEntry->inputKind = $aiImageCaption->inputKind;
            $driveCaptionRunEntry->inputTokens = $aiImageCaption->inputTokens;
            $driveCaptionRunEntry->outputTokens = $aiImageCaption->outputTokens;
            $driveCaptionRunEntry->costInUSD = $aiImageCaption->costInUSD;
            $driveCaptionRunEntry->captionText = $aiImageCaption->isGenerated ? $aiImageCaption->text : null;
        }
        return $driveCaptionRunEntry;
    }

    /** TILE unless the caller or `captions.inputKind` names PREVIEW */
    public function resolveInputKind(?string $inputKind = null): string
    {
        $inputKind = strtoupper((string)($inputKind ?? Config::getSetting(self::SETTING_INPUT_KIND) ?? AIImageCaption::INPUT_KIND_TILE));
        return in_array($inputKind, AIImageCaption::INPUT_KINDS, true) ? $inputKind : AIImageCaption::INPUT_KIND_TILE;
    }

    /** `captions.secondPassWithPreviewWhenTextVisible` (false by default) */
    public function isSecondPassWithPreviewOn(): bool
    {
        return Config::getSetting(self::SETTING_SECOND_PASS) === true;
    }

    /** `captions.limit` */
    public function getDefaultLimit(): int
    {
        $limit = Config::getSetting(self::SETTING_LIMIT);
        return is_numeric($limit) && (int)$limit > 0 ? (int)$limit : self::DEFAULT_LIMIT;
    }

    /**
     * The language of the captions: `captions.languageCode`, else the host's language of stored titles
     * ({@see DriveSpaceAnchorsService::getStoredTitleLanguageCode()}), else English. A host with a language per tenant
     * overrides this.
     */
    public function findCaptionLanguageCode(): string
    {
        $languageCode = Config::getSetting(self::SETTING_LANGUAGE_CODE);
        if (is_string($languageCode) && $languageCode !== '') {
            return $languageCode;
        }
        try {
            /** @var DriveSpaceAnchorsService $driveSpaceAnchorsService */
            $driveSpaceAnchorsService = DDDService::instance()->getService(DriveSpaceAnchorsService::class);
            $languageCode = $driveSpaceAnchorsService->getStoredTitleLanguageCode();
        } catch (Throwable) {
            $languageCode = null;
        }
        return is_string($languageCode) && $languageCode !== '' ? $languageCode : self::FALLBACK_LANGUAGE_CODE;
    }

    public function getAIImageCaptionService(): AIImageCaptionService
    {
        /** @var AIImageCaptionService $aiImageCaptionService */
        $aiImageCaptionService = DDDService::instance()->getService(AIImageCaptionService::class);
        return $aiImageCaptionService;
    }

    public function getDriveAIUsageEnvelopesService(): DriveAIUsageEnvelopesService
    {
        /** @var DriveAIUsageEnvelopesService $driveAIUsageEnvelopesService */
        $driveAIUsageEnvelopesService = DDDService::instance()->getService(DriveAIUsageEnvelopesService::class);
        return $driveAIUsageEnvelopesService;
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    public function getDriveContentStreamsService(): DriveContentStreamsService
    {
        /** @var DriveContentStreamsService $driveContentStreamsService */
        $driveContentStreamsService = DDDService::instance()->getService(DriveContentStreamsService::class);
        return $driveContentStreamsService;
    }

    public function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
