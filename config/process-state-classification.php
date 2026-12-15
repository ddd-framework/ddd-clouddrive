<?php

declare(strict_types=1);

/**
 * Process state of the drive client, classified for processes that switch the active database scope (multi-tenant
 * workers). Read by DDD\Testing\Isolation\ProcessStateInventoryTestCase (tests/ProcessStateInventoryTest.php);
 * categories and identifiers: DDD\Testing\Isolation\ProcessStateClassification.
 */
return [
    'resetOnScopeChange' => [
        // the read memo and the client's state
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$readMemoEntriesByKey' => 'answers of drive reads, keyed by the tenant (service URL and credential), the scope memo identity and the call context claims: emptied by DriveServiceClient::resetStateForScopeChange() on a scope switch, by resetWorkerStateForNewJob() per job and by every write of the client',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$seenWorkingCopyKeys' => 'working copy ids the find-or-create answered, keyed by tenant (URL and credential hash) and scope memo identity: emptied by DriveServiceClient::resetStateForScopeChange()',
        // caches keyed by ids of the scope database or of the tenant's drive
        'DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService->$ownDriveSpacesByAgentSpaceId' => 'own drives by agent space id (a row id of the scope database): resetStateForScopeChange() and resetWorkerStateForNewJob()',
        'DDD\Domain\CloudDrive\Services\AI\DriveSpaceMountResolverService->$ownDriveFoundAtByAgentSpaceId' => 'emptied with the own drives',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$prefetchCallProvenance' => 'the call whose pages are prefetched, compared by identity: resetPrefetch() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$prefetchKey' => 'emptied with the prefetch',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$prefetchedPagesBySpaceId' => 'pages of one call: emptied with the prefetch',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$prefetchRerankPositionByItemObjectId' => 'emptied with the prefetch',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$receivedCallProvenance' => 'the call whose side-by-side pages were received, compared by identity: emptied with the prefetch on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveFileFinderService->$receivedPagesBySpaceId' => 'pages of one call: emptied with the prefetch',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService->$planCallProvenance' => 'the call of the remembered plans, compared by identity: forgotten on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\CloudDriveAgentDriveMountSearchLoaderService->$plansByMountKey' => 'plans of one call: forgotten with the call',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService->$groupedPlansByMountKey' => 'plans of the grouped search of one call: taken by its answer, forgotten on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService->$unansweredGroupCallProvenance' => 'the call of the unanswered groups, compared by identity: forgotten on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService->$unansweredGroupPlansByGroupKey' => 'plans of the unanswered grouped searches of one call: forgotten with the call, on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\MountSearches\Grouped\CloudDriveAgentDriveGroupedMountSearchLoaderService->$quickPagesBySpaceIdByGroupKey' => 'the quick name pages of one call\'s unanswered groups: forgotten with the call, on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService->$prefetchedScanStatusesByVersionId' => 'scan states of one listed page: forgetStateOfCalls() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService->$lastMountsCallProvenance' => 'the call of the remembered mounts, compared by identity: forgotten on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\CloudDriveAgentDriveStoreService->$mountsOfLastCall' => 'the mounts of the last call: forgotten on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\ConversationFiles\CloudDriveAgentConversationFilesRecorderService->$operatorContextsByAccountId' => 'operator contexts by account id (a row id of the scope database): emptied on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService->$agentMountNamesByAccountId' => 'mount names by account id (a row id of the scope database): emptied on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService->$folderNodeIdsByFolderKey' => 'folder node ids of the tenant\'s drive by space id and path (FOLDER_MEMO_SECONDS): forgetProcessMemos() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService->$folderNodeFoundAtByFolderKey' => 'emptied with the folder node ids',
        'DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService->$scratchDriveSpacesByWorkspaceKey' => 'eval scratch drives of the tenant\'s drive by workspace key (SCRATCH_SPACE_MEMO_SECONDS): forgetProcessMemos() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\AI\FileSink\CloudDriveAgentFileSinkService->$scratchDriveSpaceFoundAtByWorkspaceKey' => 'emptied with the scratch drives',
        'DDD\Domain\CloudDrive\Services\AI\Browser\CloudDriveBrowserFileSinkService->$scanWaitEndsAtByCallKey' => 'scan wait budgets by conversation id (a row id of the scope database): emptied on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\DriveBlobsService->$reservationsByBlobId' => 'upload reservations of the tenant\'s drive: reset() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\DriveCallContextsService->$audienceStack' => 'the caller\'s audience: reset() on a scope switch and per job (DriveSpacesService sets the staff audience again)',
        'DDD\Domain\CloudDrive\Services\DriveCallContextsService->$contextStack' => 'contexts of nested runWithContext() calls, popped by their finally: reset() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\DriveCallContextsService->$onBehalfOfPrincipalKey' => 'the operator behind an agent, set by the host for the current call: reset() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\DriveServiceSettingsService->$driveServiceSettings' => 'the settings the tenant\'s drive service answered (GET /settings): reset() on a scope switch, read again on use',
        'DDD\Domain\CloudDrive\Services\DriveServiceSettingsService->$loadedAt' => 'reset with the settings',
        'DDD\Domain\CloudDrive\Services\DriveServiceSettingsService->$unavailableUntil' => 'reset with the settings',
        'DDD\Domain\CloudDrive\Services\DriveServiceSettingsService->$lastKnownUnscannedSystemFolderNames' => 'reset with the settings',
        'DDD\Domain\CloudDrive\Services\DriveSpacesService->$spaceLabelsBySpaceId' => 'labels of the tenant\'s spaces: reset() on a scope switch and per job',
        'DDD\Domain\CloudDrive\Services\DriveSpacesService->$spaceOffersByAudience' => 'spaces offered to the caller: reset() on a scope switch and per job',
    ],
    'keyedByScope' => [],
    'tenantNeutral' => [
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$sentRequestCountsByRoute' => 'counts of calls per route template (no ids, no data) since the process started; read by the turn telemetry as differences',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$readMemoHitCountsByRoute' => 'counts of memo hits per route template (no ids, no data) since the process started',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$requestBudgetMinute' => 'the minute of the process-wide request budget',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$requestCountsByRoute' => 'calls of the current minute per route template (no ids, no data): the process-wide request budget',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$requestCeilings' => 'open ceilings of runWithRequestCeiling(), removed by its finally',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$httpClient' => 'the HTTP client; the tenant is chosen by the URL and credential of each call',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$driveCallContextSigner' => 'the host\'s context signing key: one per host deployment',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$settings' => 'configuration of the process (a host serving tenants through other credentials replaces it with setSettings() after the switch, which empties the read memo)',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$settingsAreReplaced' => 'set with the settings',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient::$loggedNotConfiguredMessages' => 'log-once switches for configuration messages, no data',
        'DDD\Domain\CloudDrive\Services\DriveSpacesService->$labelLanguageCode' => 'set and put back around one title build',
        'DDD\Domain\CloudDrive\Services\DriveContentGrantsService->$isRestoreGrantsBatchMissing' => 'a capability of the service release (I14B unknown): at worst one I14 per blob, no data',
        'DDD\Domain\CloudDrive\Services\DriveContentStreamsService->$contentSettings' => 'content settings a test sets; null = the configuration',
        'DDD\Domain\CloudDrive\Services\DriveContentTokensService->$isSecretSet' => 'the base key of the process set by setSecret() (tests, one host deployment)',
        'DDD\Domain\CloudDrive\Services\DriveContentTokensService->$hashKeyBeforeSetSecret' => 'the environment key before setSecret(), put back by it',
        'DDD\Domain\CloudDrive\Services\Outbox\DriveHostTransactionsService->$savepointSequence' => 'a counter naming savepoints apart, no data',
        'DDD\Domain\CloudDrive\Services\Search\Rerank\DriveSearchPassageRerankService->$callTimeoutSeconds' => 'set and cleared around one rerank call',
        'DDD\Domain\CloudDrive\Services\Search\Rerank\DriveSearchPassageRerankService->$lastPassageRerank' => 'set to null before and after one rerank call',
        'DDD\Domain\CloudDrive\Services\DriveNodeLifecycleListenersService->$listeners' => 'the tagged listener services the container injects, no data',
        'DDD\Domain\CloudDrive\Services\DriveSpaceTransfersService->$listeners' => 'the tagged listener services the container injects, no data',
        'DDD\Domain\CloudDrive\Services\DriveWorkingCopyListenersService->$listeners' => 'the tagged listener services the container injects, no data',
        'DDD\Domain\CloudDrive\Services\Feed\DriveFeedConsumerService->$transferListeners' => 'the tagged listener services the container injects, no data',
        'DDD\Domain\CloudDrive\MessageHandlers\Anchors\RefreshDriveSpaceTitlesMessage::$messageHandler' => 'the handler class of the message, constant',
        'DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage::$name' => 'the package name, constant',
        'DDD\Presentation\Mcp\Client\CloudDrive\CloudDriveManagementMCPPackage::$description' => 'the package description, constant',
    ],
];
