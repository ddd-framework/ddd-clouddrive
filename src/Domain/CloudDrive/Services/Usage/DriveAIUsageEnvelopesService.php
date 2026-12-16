<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Usage;

use DDD\Domain\AI\Entities\UsageLogs\Enums\AIUsageInitiator;
use DDD\Domain\AI\Services\AIUsageEnvelopesService;
use DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The drive client's own AI usage envelopes (mgamadeus/ddd-ai `AIUsageEnvelopesService`): its model calls outside an
 * agent turn or another open envelope — the caption run of `app:clouddrive:captions:generate`, the query translation
 * of the screen's search (also after the response) and the rerank of content hits — run inside an envelope of their
 * own ({@see DriveAIUsageScope::ENVELOPE_SCOPES}), so a host whose AI model call gate refuses a call without an open
 * envelope lets them through and books their costs under the drive's scope. Inside an open envelope (an agent turn, a
 * request or job whose envelope the host opened) the call stays in that one: no new envelope.
 *
 * Tenant-wide infrastructure work: the envelope bills no account ({@see findBilledAccountIdOfEnvelope()}, null); a
 * host that bills it to an account overrides that method. Registered only beside ddd-ai
 * (`CloudDriveModule::getNamespacesRequiringClasses()`).
 */
class DriveAIUsageEnvelopesService extends Service
{
    /**
     * Runs `$work` inside an envelope of `$envelopeScope` when none is open, else inside the open one; the envelope it
     * opened is closed when `$work` returns or throws. Returns what `$work` returns.
     *
     * @param string $envelopeScope An `ENVELOPE.` scope ({@see DriveAIUsageScope})
     * @param callable(): mixed $work The model calls
     * @return mixed
     * @throws InternalErrorException when the envelope cannot be opened (no `ENVELOPE.` scope, the host's usage log
     *     refused the opening)
     */
    public function runInEnvelopeUnlessOneIsOpen(string $envelopeScope, callable $work): mixed
    {
        $aIUsageEnvelopesService = $this->getAIUsageEnvelopesService();
        if ($aIUsageEnvelopesService->hasActiveEnvelope()) {
            return $work();
        }
        $aIUsageEnvelopeContext = $aIUsageEnvelopesService->openEnvelope(
            $this->findBilledAccountIdOfEnvelope($envelopeScope),
            $envelopeScope,
            $this->findInitiatorOfEnvelope($envelopeScope)
        );
        try {
            return $work();
        } finally {
            $aIUsageEnvelopesService->closeEnvelope($aIUsageEnvelopeContext);
        }
    }

    /**
     * The account an envelope of the drive bills: none, the drive's model calls are tenant-wide infrastructure. A host
     * that bills them to an account (a tenant's owner) overrides this.
     */
    protected function findBilledAccountIdOfEnvelope(string $envelopeScope): ?int
    {
        return null;
    }

    /** Who started the work: CLI in a console process (commands, crons, workers), else SYSTEM (after a web response) */
    protected function findInitiatorOfEnvelope(string $envelopeScope): string
    {
        return PHP_SAPI === 'cli' ? AIUsageInitiator::CLI : AIUsageInitiator::SYSTEM;
    }

    public function getAIUsageEnvelopesService(): AIUsageEnvelopesService
    {
        /** @var AIUsageEnvelopesService $aIUsageEnvelopesService */
        $aIUsageEnvelopesService = DDDService::instance()->getService(AIUsageEnvelopesService::class);
        return $aIUsageEnvelopesService;
    }
}
