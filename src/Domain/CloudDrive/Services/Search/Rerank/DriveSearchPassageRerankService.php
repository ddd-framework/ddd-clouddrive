<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Search\Rerank;

use DDD\Domain\AI\Repo\Argus\Texts\Rerank\ArgusPassageRerank;
use DDD\Domain\AI\Services\Texts\Rerank\AIPassageRerankService;
use DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope;
use DDD\Domain\CloudDrive\Services\Usage\DriveAIUsageEnvelopesService;
use DDD\Infrastructure\Services\DDDService;

/**
 * ddd-ai's passage rerank with a deadline, for the drive's content search
 * ({@see \DDD\Domain\CloudDrive\Services\DriveSearchService::findRerankedPassageIndices()}): the model call gets the
 * deadline as its timeout, and a call that failed or timed out answers null instead of every index in input order, so
 * the search keeps its fused order and knows no verdict was given. The model call runs inside the usage envelope
 * {@see DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_RERANK} when none is open (the screen's search), else inside the
 * open one (an agent turn): {@see DriveAIUsageEnvelopesService}. Registered only beside ddd-ai
 * (`CloudDriveModule::getNamespacesRequiringClasses()`); everything else is ddd-ai's service unchanged (cap, cache).
 */
class DriveSearchPassageRerankService extends AIPassageRerankService
{
    /** @var float|null The timeout of the next model call in seconds; null = the call's own */
    protected ?float $callTimeoutSeconds = null;

    /** @var ArgusPassageRerank|null The model call of the running rerank (null: none was made, e.g. a cached verdict) */
    protected ?ArgusPassageRerank $lastPassageRerank = null;

    /**
     * The indices of the relevant passages, best-first ({@see rerankPassageIndices()}), with the model call limited to
     * `$deadlineMilliseconds` (0 = no limit); null when the model call failed or timed out
     *
     * @param string[] $passageTexts
     * @return int[]|null
     */
    public function rerankPassageIndicesWithinDeadline(string $query, array $passageTexts, int $deadlineMilliseconds): ?array
    {
        $this->callTimeoutSeconds = $deadlineMilliseconds > 0 ? $deadlineMilliseconds / 1000 : null;
        $this->lastPassageRerank = null;
        try {
            $rankedPassageIndices = $this->getDriveAIUsageEnvelopesService()->runInEnvelopeUnlessOneIsOpen(
                DriveAIUsageScope::ENVELOPE_CLOUDDRIVE_SEARCH_RERANK,
                fn (): array => $this->rerankPassageIndices($query, $passageTexts)
            );
        } finally {
            $this->callTimeoutSeconds = null;
        }
        $passageRerank = $this->lastPassageRerank;
        $this->lastPassageRerank = null;
        if ($passageRerank !== null && !$passageRerank->reranked) {
            return null;
        }
        return $rankedPassageIndices;
    }

    public function getDriveAIUsageEnvelopesService(): DriveAIUsageEnvelopesService
    {
        /** @var DriveAIUsageEnvelopesService $driveAIUsageEnvelopesService */
        $driveAIUsageEnvelopesService = DDDService::instance()->getService(DriveAIUsageEnvelopesService::class);
        return $driveAIUsageEnvelopesService;
    }

    protected function createPassageRerank(): ArgusPassageRerank
    {
        return $this->prepareModelCall(parent::createPassageRerank());
    }

    /** The model call with the deadline as its timeout, remembered to tell a failed call apart */
    protected function prepareModelCall(ArgusPassageRerank $passageRerank): ArgusPassageRerank
    {
        if ($this->callTimeoutSeconds !== null) {
            $passageRerank->getArgusSettings()->timeout = $this->callTimeoutSeconds;
        }
        $this->lastPassageRerank = $passageRerank;
        return $passageRerank;
    }
}
