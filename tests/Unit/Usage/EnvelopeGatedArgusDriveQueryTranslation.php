<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Usage;

use DDD\Domain\AI\Exceptions\MissingAIEnvelopeException;
use DDD\Domain\AI\Services\AIUsageEnvelopesService;
use DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation\ArgusDriveQueryTranslation;
use DDD\Infrastructure\Services\DDDService;

/**
 * The query translation op behind a host gate that refuses a call without an open usage envelope (as a host's
 * `AIModelCallGateService::refuseModelCallWithoutUsageScopeOrEnvelope()` does); with one open it answers scripted
 * terms and records the envelope's scope and billed account. No model, no HTTP.
 */
class EnvelopeGatedArgusDriveQueryTranslation extends ArgusDriveQueryTranslation
{
    /** @var string[] The terms the "model" answers */
    public static array $scriptedTerms = ['eye', 'eyes'];

    /** Refuse every call, also inside an envelope (a gate that refuses for another reason) */
    public static bool $isRefusingEveryCall = false;

    /** @var array<int, string> The envelope scope of each call that went out */
    public static array $envelopeScopesOfCalls = [];

    /** @var array<int, int|null> The billed account of the envelope of each call that went out */
    public static array $envelopeAccountIdsOfCalls = [];

    public static function resetRecordings(): void
    {
        static::$scriptedTerms = ['eye', 'eyes'];
        static::$isRefusingEveryCall = false;
        static::$envelopeScopesOfCalls = [];
        static::$envelopeAccountIdsOfCalls = [];
    }

    public function useModelNamed(string $modelName): void
    {
    }

    public function argusLoad(
        bool $useArgusEntityCache = true,
        bool $useApiACallCache = true,
        bool $displayCall = false,
        bool $displayResponse = false,
        bool $autoloadCurrentObject = true,
        ?int $apiCallCacheLifetime = null
    ): void {
        /** @var AIUsageEnvelopesService $aIUsageEnvelopesService */
        $aIUsageEnvelopesService = DDDService::instance()->getService(AIUsageEnvelopesService::class);
        $aIUsageEnvelopeContext = $aIUsageEnvelopesService->getCurrentEnvelopeContext();
        if ($aIUsageEnvelopeContext === null || static::$isRefusingEveryCall) {
            throw new MissingAIEnvelopeException(static::class);
        }
        static::$envelopeScopesOfCalls[] = $aIUsageEnvelopeContext->scope;
        static::$envelopeAccountIdsOfCalls[] = $aIUsageEnvelopeContext->accountId;
        $this->terms = static::$scriptedTerms;
        $this->isTranslated = true;
    }
}
