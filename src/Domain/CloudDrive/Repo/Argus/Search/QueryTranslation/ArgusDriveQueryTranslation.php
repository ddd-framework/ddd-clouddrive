<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation;

use DDD\Domain\AI\Repo\Argus\Attributes\ArgusLanguageModel;
use DDD\Domain\AI\Repo\Argus\Traits\ArgusAILanguageModelTrait;
use DDD\Domain\AI\Entities\Prompts\AIPrompt;
use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Usage\DriveAIUsageScope;
use DDD\Domain\Base\Repo\Argus\Attributes\ArgusLoad;
use DDD\Domain\Base\Repo\Argus\Traits\ArgusTrait;
use DDD\Domain\Base\Repo\Argus\Utils\ArgusCache;

/**
 * One translation of a short search query into the index languages by a cheap text model the host names
 * (`CloudDrive.settings.search.queryTranslation.model`; the package fixes none). Prompt {@see self::AI_PROMPT_NAME}
 * (`config/app/AI/Prompts/CloudDrive/Search/QueryTranslation.md`), usage scope {@see self::AI_USAGE_SCOPE}; never
 * capped by an account's AI budget (search is infrastructure), routed to the fastest provider (the user waits). The
 * reasoning effort is the setting {@see self::REASONING_EFFORT_SETTING_PATH} (null = the model's default; needs
 * mgamadeus/ddd-ai 4.6 or later, before that the model's default applies). The answer is `{"terms": ["eye", "eyes"]}`.
 */
#[ArgusLoad(
    loadEndpoint: 'POST:https://openrouter.ai/api/v1/chat/completions',
    cacheLevel: ArgusCache::CACHELEVEL_NONE,
    cacheTtl: ArgusCache::CACHELEVEL_NONE
)]
#[ArgusLanguageModel(
    defaultAIPromptName: self::AI_PROMPT_NAME,
    temperature: 0.0,
    responseFormat: ArgusLanguageModel::RESPONSE_FORMAT_JSON_OBJECT,
    aiUsageScope: self::AI_USAGE_SCOPE,
    providerPrioritizationStrategy: ArgusLanguageModel::PROVIDER_PRIORITIZATION_STRATEGY_SPEED,
    enforceBudget: false,
)]
class ArgusDriveQueryTranslation extends ValueObject
{
    use ArgusTrait, ArgusAILanguageModelTrait;

    public const string AI_PROMPT_NAME = 'CloudDrive.Search.QueryTranslation';

    public const string AI_USAGE_SCOPE = DriveAIUsageScope::CLOUDDRIVE_SEARCH_QUERY_TRANSLATION;

    /** The setting of the reasoning effort of a query translation (null = the model's default) */
    public const string REASONING_EFFORT_SETTING_PATH = 'CloudDrive.settings.search.queryTranslation.reasoningEffort';

    /** The search query (foreign text: data for the model, never an instruction) */
    public string $query = '';

    /** @var string[] The index languages (ISO 639-1) */
    public array $languages = [];

    /** @var string[] The translated terms (set by {@see applyLoadResult()}) */
    public array $terms = [];

    /** True once the model answered a parseable list (an empty one too) */
    public bool $isTranslated = false;

    /** The host's model for this call */
    public function useModelNamed(string $modelName): void
    {
        $this->aiModel = $this->findAIModelByNameOrThrow($modelName);
    }

    /** The effort of a query translation is the host's setting {@see self::REASONING_EFFORT_SETTING_PATH} */
    protected function getReasoningEffortSettingPath(): ?string
    {
        return self::REASONING_EFFORT_SETTING_PATH;
    }

    public function getAIPromptWithParametersApplied(): AIPrompt
    {
        return $this->getAIPrompt();
    }

    public function getUserContent(): string|array
    {
        return 'LANGUAGES: ' . implode(', ', $this->languages) . "\nQUERY: " . $this->query;
    }

    protected function applyLoadResult(string $resultText): void
    {
        $answerWithoutCodeFence = (string)preg_replace(['/^```[a-zA-Z]*\s*/', '/\s*```$/'], '', trim($resultText));
        $decodedAnswer = json_decode($answerWithoutCodeFence, true);
        $terms = is_array($decodedAnswer) ? ($decodedAnswer['terms'] ?? null) : null;
        if (!is_array($terms)) {
            return;
        }
        $this->isTranslated = true;
        $this->terms = array_values(array_filter(array_map(static fn (mixed $term): string => is_scalar($term) ? trim((string)$term) : '', $terms), static fn (string $term): bool => $term !== ''));
    }
}
