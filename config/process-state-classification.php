<?php

declare(strict_types=1);

/**
 * Process state of the drive client, classified for processes that switch the active database scope (multi-tenant
 * workers). Read by DDD\Testing\Isolation\ProcessStateInventoryTestCase; categories and identifiers:
 * DDD\Testing\Isolation\ProcessStateClassification. Lists the read memo of the client and its counters; the rest of the
 * package's state is not yet inventoried.
 */
return [
    'resetOnScopeChange' => [
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$readMemoEntriesByKey' => 'answers of drive reads, keyed by the tenant (service URL and credential), the scope memo identity and the call context claims: emptied by DriveServiceClient::resetStateForScopeChange() on a scope switch, by resetWorkerStateForNewJob() per job and by every write of the client',
    ],
    'keyedByScope' => [],
    'tenantNeutral' => [
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$sentRequestCountsByRoute' => 'counts of calls per route template (no ids, no data) since the process started; read by the turn telemetry as differences',
        'DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient->$readMemoHitCountsByRoute' => 'counts of memo hits per route template (no ids, no data) since the process started',
    ],
];
