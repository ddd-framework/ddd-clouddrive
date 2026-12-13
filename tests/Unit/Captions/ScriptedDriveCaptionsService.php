<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Captions;

use DDD\Domain\AI\Entities\ImageCaptions\AIImageCaption;
use DDD\Domain\AI\Services\ImageCaptions\AIImageCaptionService;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidate;
use DDD\Domain\CloudDrive\Entities\Captions\DriveCaptionCandidatesPage;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Services\AI\Captions\DriveCaptionsService;

/** The drive's caption runs against scripted K19 pages, pictures and K20 answers */
class ScriptedDriveCaptionsService extends DriveCaptionsService
{
    public ScriptedAIImageCaptionService $scriptedAIImageCaptionService;

    /** @var DriveCaptionCandidatesPage[] K19's pages, in order (the next call takes the next page) */
    public array $candidatesPages = [];

    /** @var array<int, mixed> The K19 queries asked: [limit, afterNodeId, nodeIds, includeCaptioned] */
    public array $candidatesQueries = [];

    /** @var int[] Node ids whose K20 answers 409 CAPTION_BLOB_CHANGED */
    public array $changedNodeIds = [];

    /** @var array<int, array<string, mixed>> The K20 bodies written, by node id */
    public array $writtenCaptions = [];

    public function __construct()
    {
        $this->scriptedAIImageCaptionService = new ScriptedAIImageCaptionService();
    }

    public function getAIImageCaptionService(): AIImageCaptionService
    {
        return $this->scriptedAIImageCaptionService;
    }

    public function findCaptionLanguageCode(): string
    {
        return 'de';
    }

    protected function findCandidatesPage(int $limit, ?int $afterNodeId, array $driveNodeIds, bool $includeCaptioned): DriveCaptionCandidatesPage
    {
        $this->candidatesQueries[] = [$limit, $afterNodeId, $driveNodeIds, $includeCaptioned];
        return array_shift($this->candidatesPages) ?? new DriveCaptionCandidatesPage();
    }

    protected function readPictureOfCandidate(DriveCaptionCandidate $driveCaptionCandidate, string $inputKind): ?string
    {
        return $driveCaptionCandidate->driveNodeId === 13 ? null : 'bytes-' . $driveCaptionCandidate->driveNodeId;
    }

    protected function writeCaption(DriveCaptionCandidate $driveCaptionCandidate, AIImageCaption $aiImageCaption): void
    {
        if (in_array($driveCaptionCandidate->driveNodeId, $this->changedNodeIds, true)) {
            throw DriveServiceConflictException::fromServiceAnswer(409, 'The file shows another blob now.', DriveServiceConflictException::REASON_CAPTION_BLOB_CHANGED);
        }
        $this->writtenCaptions[$driveCaptionCandidate->driveNodeId] = ['driveBlobId' => $driveCaptionCandidate->driveBlobId, 'text' => $aiImageCaption->text, 'inputKind' => $aiImageCaption->inputKind, 'languageCode' => $aiImageCaption->languageCode];
    }
}
