<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core\QueryTranslation;

use DDD\Domain\AI\Entities\Models\AIModel;
use DDD\Domain\AI\Entities\Prompts\AIPrompt;
use DDD\Domain\CloudDrive\Repo\Argus\Search\QueryTranslation\ArgusDriveQueryTranslation;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The reasoning effort of a query translation is the setting
 * `CloudDrive.settings.search.queryTranslation.reasoningEffort`: null = the model's default, `none` reaches the
 * request, an unknown value is ignored (needs the effort hook of mgamadeus/ddd-ai 4.6).
 */
class ArgusDriveQueryTranslationReasoningEffortTest extends TestCase
{
    /** @var string The env name of the OpenRouter key the op's endpoint needs (a dummy value here, no call is made) */
    protected const string OPENROUTER_API_KEY_ENV_NAME = 'AI_MODEL_CALLS_OPENROUTER_API_KEY';

    protected mixed $openRouterApiKeyBeforeTest = null;

    protected function setUp(): void
    {
        if (!method_exists(ArgusDriveQueryTranslation::class, 'resolveReasoningEffort')) {
            self::markTestSkipped('mgamadeus/ddd-ai before 4.6 has no reasoning-effort setting hook');
        }
        $this->openRouterApiKeyBeforeTest = $_ENV[self::OPENROUTER_API_KEY_ENV_NAME] ?? null;
        $_ENV[self::OPENROUTER_API_KEY_ENV_NAME] = 'test-openrouter-key';
    }

    protected function tearDown(): void
    {
        if ($this->openRouterApiKeyBeforeTest === null) {
            unset($_ENV[self::OPENROUTER_API_KEY_ENV_NAME]);
        } else {
            $_ENV[self::OPENROUTER_API_KEY_ENV_NAME] = $this->openRouterApiKeyBeforeTest;
        }
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testThePackageDefaultSendsNoEffort(): void
    {
        $packageSettings = require dirname(__DIR__, 4) . '/config/app/CloudDrive/settings.php';
        self::assertArrayHasKey('reasoningEffort', $packageSettings['search']['queryTranslation']);
        self::assertNull($packageSettings['search']['queryTranslation']['reasoningEffort']);
        self::assertArrayNotHasKey('reasoning', $this->buildQueryTranslationBody());
    }

    public function testNoneReachesTheRequest(): void
    {
        Config::overrideSettingForTest(ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH, 'none');

        self::assertSame(['effort' => 'none'], $this->buildQueryTranslationBody()['reasoning']);
    }

    public function testAnUnknownValueIsIgnored(): void
    {
        Config::overrideSettingForTest(ArgusDriveQueryTranslation::REASONING_EFFORT_SETTING_PATH, 'fastest');

        self::assertArrayNotHasKey('reasoning', $this->buildQueryTranslationBody());
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildQueryTranslationBody(): array
    {
        // the suite has no config roots: the model's catalog entry comes from ddd-ai's catalog, the prompt is set
        $aiModelsCatalog = require dirname((new ReflectionClass(AIModel::class))->getFileName(), 6) . '/config/app/AI/models.php';
        Config::overrideSettingForTest('AI.models', [AIModel::MODEL_OPENAI_GPT6_LUNA => $aiModelsCatalog[AIModel::MODEL_OPENAI_GPT6_LUNA]]);
        $queryTranslationPrompt = new AIPrompt();
        $queryTranslationPrompt->name = ArgusDriveQueryTranslation::AI_PROMPT_NAME;
        $queryTranslationPrompt->promptText = 'Translate the query.';
        $argusDriveQueryTranslation = new ArgusDriveQueryTranslation();
        $argusDriveQueryTranslation->setAIPrompt($queryTranslationPrompt);
        $argusDriveQueryTranslation->query = 'auge';
        $argusDriveQueryTranslation->languages = ['de', 'en'];
        $argusDriveQueryTranslation->useModelNamed(AIModel::MODEL_OPENAI_GPT6_LUNA);
        return (new ReflectionMethod($argusDriveQueryTranslation, 'getLoadPayload'))->invoke($argusDriveQueryTranslation)['body'];
    }
}
