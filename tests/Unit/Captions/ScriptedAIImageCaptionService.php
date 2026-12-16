<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Captions;

use DDD\Domain\AI\Entities\ImageCaptions\AIImageCaption;
use DDD\Domain\AI\Services\AIUsageEnvelopesService;
use DDD\Domain\AI\Services\ImageCaptions\AIImageCaptionService;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Infrastructure\Services\DDDService;

/** ddd-ai's caption service with a scripted model: records each call, answers by input kind */
class ScriptedAIImageCaptionService extends AIImageCaptionService
{
    /** @var string|null Why captions are off; null = a model resolves */
    public ?string $scriptedOffReason = null;

    /** @var bool The TILE shows text (a second pass is due) */
    public bool $isTextVisibleOnTile = false;

    /** @var string[] `<inputKind>:<bytes>` of each call */
    public array $calls = [];

    /** @var array<int, string|null> The scope of the AI usage envelope open at each call (null: none open) */
    public array $envelopeScopesOfCalls = [];

    public function findCaptionsOffReason(?string $modelName = null): ?string
    {
        return $this->scriptedOffReason;
    }

    public function resolveCaptionModelName(?string $modelName = null): ?string
    {
        return $modelName ?? 'TEST.VISION';
    }

    public function generateImageCaption(string $imageBytes, string $languageCode, string $inputKind = AIImageCaption::INPUT_KIND_TILE, ?string $modelName = null, ?Account $budgetAccount = null, ?Entity $billingEntity = null): AIImageCaption
    {
        $this->calls[] = $inputKind . ':' . $imageBytes;
        /** @var AIUsageEnvelopesService $aIUsageEnvelopesService */
        $aIUsageEnvelopesService = DDDService::instance()->getService(AIUsageEnvelopesService::class);
        $this->envelopeScopesOfCalls[] = $aIUsageEnvelopesService->getCurrentEnvelopeContext()?->scope;
        $aiImageCaption = new AIImageCaption();
        $aiImageCaption->model = $this->resolveCaptionModelName($modelName);
        $aiImageCaption->inputKind = $inputKind;
        $aiImageCaption->languageCode = $languageCode;
        $aiImageCaption->inputTokens = 100;
        $aiImageCaption->outputTokens = 20;
        $aiImageCaption->costInUSD = 0.001;
        return $aiImageCaption->setAnswer(
            'A caption of the ' . strtolower($inputKind) . '.',
            ['picture'],
            $inputKind === AIImageCaption::INPUT_KIND_PREVIEW ? 'TOTAL 12,40' : null,
            $this->isTextVisibleOnTile
        );
    }
}
