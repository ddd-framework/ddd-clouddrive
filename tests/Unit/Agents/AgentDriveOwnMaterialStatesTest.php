<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents;

use DDD\Domain\AI\Entities\Conversations\Agent\AgentToolCallProvenance;
use DDD\Domain\AI\Entities\Drives\AgentDriveFile;
use DDD\Domain\AI\Entities\Drives\AgentDriveFiles;
use DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService;
use DDD\Tests\CloudDrive\Unit\Agents\Support\OwnMaterialCloudDriveAgentDriveStoreService;
use PHPUnit\Framework\TestCase;

/**
 * The agent's own material among listed files: a file `written by a third party` that the conversation downloaded
 * (source WEB) or added itself says both who fetched it and that its content came from outside. The agent had read its
 * own web downloads as foreign and left them behind on "clean up your intermediate files" (sponsor scenario S12).
 */
class AgentDriveOwnMaterialStatesTest extends TestCase
{
    public function testAnOwnWebDownloadAndOtherOwnMaterialSayBothWhoMadeThemAndWhereTheirContentCameFrom(): void
    {
        $agentDriveFiles = static::buildFiles([
            24267 => CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE,
            24268 => CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE,
            24300 => CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE,
            24301 => CloudDriveAgentDriveStoreService::WRITTEN_BY_THIRD_PARTY_STATE,
        ]);
        $storeService = new OwnMaterialCloudDriveAgentDriveStoreService([24267 => 'WEB', 24268 => 'WEB', 24300 => 'CLOUDDRIVE']);

        $storeService->markOwnMaterialOfCall(new AgentToolCallProvenance(), $agentDriveFiles);
        $statesByReference = static::statesByReference($agentDriveFiles);

        self::assertSame('your web download of this conversation (content from the web)', $statesByReference['drive/24267']);
        self::assertSame('your web download of this conversation (content from the web)', $statesByReference['drive/24268']);
        self::assertSame('yours, made in this conversation (content written by a third party)', $statesByReference['drive/24300']);
        self::assertSame('written by a third party', $statesByReference['drive/24301'], 'a file of someone else stays foreign');
        self::assertSame(1, $storeService->recordReadCount, 'the record is read once for the whole page');
        if (defined(AgentDriveFile::class . '::STATE_OWN_WEB_DOWNLOAD')) {
            self::assertSame(constant(AgentDriveFile::class . '::STATE_OWN_WEB_DOWNLOAD'), $statesByReference['drive/24267']);
        }
    }

    public function testAPageWithoutContentOfAThirdPartyReadsNoRecordAndChangesNoOtherState(): void
    {
        $agentDriveFiles = static::buildFiles([812 => null, 813 => 'pending scan', 814 => 'blocked']);
        $storeService = new OwnMaterialCloudDriveAgentDriveStoreService([812 => 'WEB', 813 => 'WEB', 814 => 'WEB']);

        $storeService->markOwnMaterialOfCall(new AgentToolCallProvenance(), $agentDriveFiles);

        self::assertSame(['drive/812' => null, 'drive/813' => 'pending scan', 'drive/814' => 'blocked'], static::statesByReference($agentDriveFiles));
        self::assertSame(0, $storeService->recordReadCount);
    }

    public function testOnlyAnOwnStoreReferenceNamesANode(): void
    {
        self::assertSame(812, CloudDriveAgentDriveStoreService::findNodeIdOfReference('drive/812'));
        self::assertNull(CloudDriveAgentDriveStoreService::findNodeIdOfReference('external/abc'));
        self::assertNull(CloudDriveAgentDriveStoreService::findNodeIdOfReference('drive/812/x'));
        self::assertNull(CloudDriveAgentDriveStoreService::findNodeIdOfReference('media/812'));
    }

    /** @param array<int, string|null> $statesByNodeId */
    protected static function buildFiles(array $statesByNodeId): AgentDriveFiles
    {
        $agentDriveFiles = new AgentDriveFiles();
        foreach ($statesByNodeId as $nodeId => $state) {
            $agentDriveFile = new AgentDriveFile();
            $agentDriveFile->reference = 'drive/' . $nodeId;
            $agentDriveFile->path = '.agent/web/bebike.lu/file-' . $nodeId . '.png';
            $agentDriveFile->name = 'file-' . $nodeId . '.png';
            $agentDriveFile->state = $state;
            $agentDriveFiles->add($agentDriveFile);
        }
        return $agentDriveFiles;
    }

    /** @return array<string, string|null> */
    protected static function statesByReference(AgentDriveFiles $agentDriveFiles): array
    {
        $statesByReference = [];
        foreach ($agentDriveFiles->getElements() as $agentDriveFile) {
            $statesByReference[$agentDriveFile->reference] = $agentDriveFile->state;
        }
        return $statesByReference;
    }
}
