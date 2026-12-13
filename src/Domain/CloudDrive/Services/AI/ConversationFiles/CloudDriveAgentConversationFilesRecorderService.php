<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\AI\ConversationFiles;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFile;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationDownloadedFiles;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AgentConversationFileOrigin;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChange;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDraft;
use DDD\Domain\AI\Entities\Conversations\FileChanges\AIConversationFileChangeDrafts;
use DDD\Domain\AI\Services\AgentSpaces\AgentSpacesService;
use DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorder;
use DDD\Domain\AI\Services\Conversations\FileChanges\AIConversationFileChangesService;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\DriveNodesService;
use DDD\Domain\CloudDrive\Services\DriveSpacesService;
use DDD\Domain\Common\Entities\Accounts\Account;
use DDD\Domain\Common\Services\AccountsService;
use DDD\Infrastructure\Services\AuthService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The drive's side of the conversation's file list for downloads: the
 * files a download stored in a drive become `DOWNLOADED` changes of source `WEB`, with the mount kind, the space and
 * the node of each stored path, written in ONE call per slice
 * ({@see AIConversationFileChangesService::recordFileChangesOfOrigin()}).
 *
 * A file without a mount name lies in the own drive of the origin's agent space; a file with one in the shared space
 * the operator reads under that mount name. Space and node are read as the operator of the download (the account of
 * the origin), never as nobody: without an operator the row keeps its path and leaves the ids out.
 *
 * Fail-open: a space or node that cannot be read is logged and the file is recorded without its ids; a file is never
 * dropped for that. The ports' service ({@see \DDD\Domain\AI\Services\Conversations\FileChanges\AgentConversationFilesRecorderService})
 * catches what the write itself throws.
 */
class CloudDriveAgentConversationFilesRecorderService extends Service implements AgentConversationFilesRecorder, ScopeBoundServiceStateInterface, ResetInterface
{
    /** @var int The most paths of one slice whose node is looked up by path (the rest keeps its path only) */
    public const int MAX_PATH_LOOKUPS_PER_SLICE = 200;

    /** @var array<int, DriveCallContext|null> The operator contexts of this request by account id */
    protected array $operatorContextsByAccountId = [];

    public function recordDownloadedFiles(AgentConversationFileOrigin $agentConversationFileOrigin, AgentConversationDownloadedFiles $agentConversationDownloadedFiles): int
    {
        if ($agentConversationFileOrigin->aiConversationId === null || $agentConversationDownloadedFiles->count() === 0) {
            return 0;
        }
        $fileChangeDrafts = $this->buildDrafts($agentConversationFileOrigin, $agentConversationDownloadedFiles);
        if ($fileChangeDrafts->count() === 0) {
            return 0;
        }
        return $this->getAIConversationFileChangesService()->recordFileChangesOfOrigin($agentConversationFileOrigin, $fileChangeDrafts)->count();
    }

    /**
     * The drafts of a slice: one per stored path (a path named twice once), mount and node resolved per mount name
     * once and per path once
     */
    public function buildDrafts(AgentConversationFileOrigin $agentConversationFileOrigin, AgentConversationDownloadedFiles $agentConversationDownloadedFiles): AIConversationFileChangeDrafts
    {
        $fileChangeDrafts = new AIConversationFileChangeDrafts();
        /** @var array<string, DriveSpace|null> $driveSpacesByMountKey */
        $driveSpacesByMountKey = [];
        $seenFileKeys = [];
        $pathLookups = 0;
        foreach ($agentConversationDownloadedFiles->getElements() as $agentConversationDownloadedFile) {
            $path = static::normalizePath($agentConversationDownloadedFile->path);
            if ($path === '') {
                continue;
            }
            $mountName = static::normalizeMountName($agentConversationDownloadedFile->mountName);
            $mountKey = $mountName ?? '';
            if (isset($seenFileKeys[$mountKey . '|' . $path])) {
                continue;
            }
            $seenFileKeys[$mountKey . '|' . $path] = true;
            if (!array_key_exists($mountKey, $driveSpacesByMountKey)) {
                $driveSpacesByMountKey[$mountKey] = $this->findDriveSpaceOfMount($agentConversationFileOrigin, $mountName);
            }
            $driveSpace = $driveSpacesByMountKey[$mountKey];
            $driveNode = null;
            if ($agentConversationDownloadedFile->driveNodeId === null && $driveSpace !== null && $pathLookups < static::MAX_PATH_LOOKUPS_PER_SLICE) {
                $pathLookups++;
                $driveNode = $this->findNodeOfPath($agentConversationFileOrigin, $driveSpace, $path);
            }
            $fileChangeDraft = static::buildDraftOfFile(
                $agentConversationFileOrigin,
                $agentConversationDownloadedFile,
                $path,
                static::findMountKindOfMountName($mountName),
                $mountName,
                $driveSpace !== null && isset($driveSpace->id) ? (int)$driveSpace->id : null,
                $driveNode
            );
            $fileChangeDrafts->add($fileChangeDraft);
        }
        return $fileChangeDrafts;
    }

    /**
     * The row of one stored file: `DOWNLOADED` of source `WEB`, no diff; size, hash and type from the download, else
     * from the node; the file's own address, else the slice's.
     */
    public static function buildDraftOfFile(
        AgentConversationFileOrigin $agentConversationFileOrigin,
        AgentConversationDownloadedFile $agentConversationDownloadedFile,
        string $path,
        string $mountKind,
        ?string $mountName,
        ?int $driveSpaceId,
        ?DriveNode $driveNode
    ): AIConversationFileChangeDraft {
        $fileChangeDraft = AIConversationFileChangeDraft::forChange(
            AIConversationFileChange::SOURCE_WEB,
            AIConversationFileChange::CHANGE_DOWNLOADED,
            $path,
            $mountKind
        );
        $fileChangeDraft->mountName = $mountName;
        $fileChangeDraft->driveSpaceId = $driveSpaceId ?? ($driveNode !== null && $driveNode->driveSpaceId !== null ? (int)$driveNode->driveSpaceId : null);
        $fileChangeDraft->driveNodeId = $agentConversationDownloadedFile->driveNodeId ?? ($driveNode !== null && $driveNode->id !== null ? (int)$driveNode->id : null);
        if ($driveNode !== null && $driveNode->latestVersionId !== null) {
            $fileChangeDraft->driveFileVersionId = (int)$driveNode->latestVersionId;
        }
        $fileChangeDraft->sourceUrl = $agentConversationDownloadedFile->sourceUrl ?? $agentConversationFileOrigin->sourceUrl;
        $fileChangeDraft->agentBackgroundJobId = $agentConversationFileOrigin->agentBackgroundJobId;
        $fileChangeDraft->fileRole = $agentConversationDownloadedFile->fileRole;
        $fileChangeDraft->sizeAfter = $agentConversationDownloadedFile->sizeBytes ?? ($driveNode !== null && $driveNode->sizeBytes !== null ? (int)$driveNode->sizeBytes : null);
        $sha256 = $agentConversationDownloadedFile->sha256 ?? ($driveNode?->sha256 ?? null);
        $fileChangeDraft->sha256After = $sha256 !== null && $sha256 !== '' ? strtolower($sha256) : null;
        $fileChangeDraft->contentType = $agentConversationDownloadedFile->contentType ?? ($driveNode?->contentType ?? null);
        $fileChangeDraft->diffState = AIConversationFileChange::DIFF_STATE_NONE;
        return $fileChangeDraft;
    }

    /** The own drive without a mount name, a shared drive with one */
    public static function findMountKindOfMountName(?string $mountName): string
    {
        return $mountName === null ? AIConversationFileChange::MOUNT_KIND_OWN_DRIVE : AIConversationFileChange::MOUNT_KIND_SHARED_DRIVE;
    }

    /** The path in its space without leading or trailing slashes */
    public static function normalizePath(string $path): string
    {
        return trim(trim($path), '/');
    }

    /** null for the own drive (no name, an empty one or `own`) */
    public static function normalizeMountName(?string $mountName): ?string
    {
        $mountName = $mountName !== null ? trim($mountName) : null;
        return $mountName === null || $mountName === '' || $mountName === 'own' ? null : $mountName;
    }

    /**
     * The space a mount name stands for: the own drive of the origin's agent space (never created here: the download
     * that stored the file found it), else the space the operator reads under the name; null when it cannot be read
     */
    protected function findDriveSpaceOfMount(AgentConversationFileOrigin $agentConversationFileOrigin, ?string $mountName): ?DriveSpace
    {
        try {
            if ($mountName === null) {
                $agentSpace = $this->findAgentSpaceOfOrigin($agentConversationFileOrigin);
                return $agentSpace !== null ? $this->getDriveSpaceMountResolverService()->findOwnDriveSpace($agentSpace) : null;
            }
            $operatorContext = $this->buildOperatorContext($agentConversationFileOrigin);
            if ($operatorContext === null) {
                return null;
            }
            return $this->getDriveCallContextsService()->runWithContext(
                $operatorContext,
                fn(): ?DriveSpace => $this->getDriveSpacesService()->findReadableSpaceByMountName($mountName)
            );
        } catch (Throwable $spaceFailure) {
            $this->logUnresolved($agentConversationFileOrigin, 'space', $mountName ?? 'own', $spaceFailure);
            return null;
        }
    }

    /** The node at the path of the space, read as the operator; null when it is not there or cannot be read */
    protected function findNodeOfPath(AgentConversationFileOrigin $agentConversationFileOrigin, DriveSpace $driveSpace, string $path): ?DriveNode
    {
        try {
            $operatorContext = $this->buildOperatorContext($agentConversationFileOrigin);
            if ($operatorContext === null) {
                return null;
            }
            return $this->getDriveCallContextsService()->runWithContext(
                $operatorContext,
                fn(): ?DriveNode => $this->getDriveNodesService()->findNodeByPath($driveSpace, $path)
            );
        } catch (Throwable $nodeFailure) {
            $this->logUnresolved($agentConversationFileOrigin, 'node', $path, $nodeFailure);
            return null;
        }
    }

    /**
     * The USER context of the origin's operator as the host's provider builds it; null without an operator (the row
     * then keeps its path only)
     */
    protected function buildOperatorContext(AgentConversationFileOrigin $agentConversationFileOrigin): ?DriveCallContext
    {
        $accountId = (int)($agentConversationFileOrigin->accountId ?? 0);
        if ($accountId <= 0) {
            return null;
        }
        if (array_key_exists($accountId, $this->operatorContextsByAccountId)) {
            return $this->operatorContextsByAccountId[$accountId] !== null ? clone $this->operatorContextsByAccountId[$accountId] : null;
        }
        $operatorAccount = $this->findOperatorAccount($accountId);
        $operatorContext = null;
        if ($operatorAccount instanceof Account) {
            $operatorContext = $this->getDriveCallContextsService()->getDriveCallContextProvider()->buildCallContext($operatorAccount);
            $operatorContext->mode = DriveCallContext::MODE_USER;
        }
        $this->operatorContextsByAccountId[$accountId] = $operatorContext;
        return $operatorContext !== null ? clone $operatorContext : null;
    }

    /** The operator's account: the signed-in one when it is the operator, else read as the job's record */
    protected function findOperatorAccount(int $accountId): ?Account
    {
        $authAccount = AuthService::instance()->getAccount();
        if ($authAccount !== null && isset($authAccount->id) && (int)$authAccount->id === $accountId) {
            return $authAccount;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var AccountsService $accountsService */
            $accountsService = DDDService::instance()->getService(AccountsService::class);
            $operatorAccount = $accountsService->find($accountId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $operatorAccount instanceof Account ? $operatorAccount : null;
    }

    /** The origin's agent space, read as the job's record (the download worker runs without row rights) */
    protected function findAgentSpaceOfOrigin(AgentConversationFileOrigin $agentConversationFileOrigin): ?AgentSpace
    {
        $agentSpaceId = (int)($agentConversationFileOrigin->agentSpaceId ?? 0);
        if ($agentSpaceId <= 0) {
            return null;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            /** @var AgentSpacesService $agentSpacesService */
            $agentSpacesService = DDDService::instance()->getService(AgentSpacesService::class);
            $agentSpace = $agentSpacesService->find($agentSpaceId, false);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $agentSpace instanceof AgentSpace ? $agentSpace : null;
    }

    protected function logUnresolved(AgentConversationFileOrigin $agentConversationFileOrigin, string $what, string $subject, Throwable $failure): void
    {
        DDDService::instance()->getLogger()->warning('[CloudDrive] downloaded file recorded without its drive ' . $what, [
            'aiConversationId' => $agentConversationFileOrigin->aiConversationId,
            'agentBackgroundJobId' => $agentConversationFileOrigin->agentBackgroundJobId,
            'subject' => mb_substr($subject, 0, 300),
            'exception' => $failure::class,
            'message' => mb_substr($failure->getMessage(), 0, 500),
        ]);
    }

    protected function getAIConversationFileChangesService(): AIConversationFileChangesService
    {
        /** @var AIConversationFileChangesService $aiConversationFileChangesService */
        $aiConversationFileChangesService = DDDService::instance()->getService(AIConversationFileChangesService::class);
        return $aiConversationFileChangesService;
    }

    protected function getDriveSpaceMountResolverService(): DriveSpaceMountResolverService
    {
        /** @var DriveSpaceMountResolverService $driveSpaceMountResolverService */
        $driveSpaceMountResolverService = DDDService::instance()->getService(DriveSpaceMountResolverService::class);
        return $driveSpaceMountResolverService;
    }

    protected function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    /** The operator contexts are keyed by account ids of the scope database: forgotten on a scope switch */
    public function resetStateForScopeChange(): void
    {
        $this->operatorContextsByAccountId = [];
    }

    /** The operator contexts of the previous job: forgotten before a new worker job (the messenger resets services after each message) and a new request of a long-running runtime */
    public function reset(): void
    {
        $this->operatorContextsByAccountId = [];
    }
}
