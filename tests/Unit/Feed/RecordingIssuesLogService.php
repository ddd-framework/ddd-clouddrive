<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Feed;

use DDD\Infrastructure\Services\IssuesLogService;
use Psr\Log\LogLevel;
use Throwable;

/** The issue log of a test: records what was reported, writes nothing */
class RecordingIssuesLogService extends IssuesLogService
{
    /** @var array<int, array{throwable: Throwable, level: string, context: array<string, mixed>, section: string}> */
    public array $recordedThrowables = [];

    public function __construct()
    {
    }

    public function logThrowable(
        Throwable $throwable,
        string $level = LogLevel::ERROR,
        array $additionalContext = [],
        bool $includeFullStackTrace = false,
        string $section = self::LOG_MESSAGE_SECTION_HTTP,
    ): void {
        $this->recordedThrowables[] = ['throwable' => $throwable, 'level' => $level, 'context' => $additionalContext, 'section' => $section];
    }
}
