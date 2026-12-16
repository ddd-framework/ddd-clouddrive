<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Usage;

use DDD\Domain\AI\Services\AIUsageEnvelopesService;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\CloudDrive\Services\Search\Rerank\DriveSearchPassageRerankService;
use DDD\Infrastructure\Services\DDDService;

/** The drive's rerank with a scripted verdict (every index reversed) that records the envelope open at the call */
class RecordingDriveSearchPassageRerankService extends DriveSearchPassageRerankService
{
    /** @var array<int, string|null> The envelope scope of each rerank (null: none open) */
    public array $envelopeScopesOfCalls = [];

    public function rerankPassageIndices(string $query, array $passageTexts, ?Account $budgetAccount = null, ?Entity $billingEntity = null): array
    {
        /** @var AIUsageEnvelopesService $aIUsageEnvelopesService */
        $aIUsageEnvelopesService = DDDService::instance()->getService(AIUsageEnvelopesService::class);
        $this->envelopeScopesOfCalls[] = $aIUsageEnvelopesService->getCurrentEnvelopeContext()?->scope;
        return array_reverse(array_keys($passageTexts));
    }
}
