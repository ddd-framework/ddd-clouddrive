<?php

declare(strict_types=1);

/**
 * Client settings, read as `Config::get('CloudDrive.settings')`. The drive itself (store, scanner, ingest, renditions,
 * space kinds, type policies, system folders, working-copy exclusions, part sizes) is the drive service's configuration
 * (`mgamadeus/ddd-clouddrive-server`, `CloudDrive.Server.*`); the client reads what it needs from `GET /settings` (L2,
 * {@see \DDD\Domain\CloudDrive\Services\DriveServiceSettingsService}).
 */
return [
    // the drive service. Its secrets and platform values come from the environment only, never from this file
    // (DriveServiceClient::ENVIRONMENT_VARIABLES): CLOUDDRIVE_SERVER_URL (the service's internal address, e.g.
    // http://clouddrive-server.<namespace>.svc:8080), CLOUDDRIVE_SERVER_API_KEY (the host's service credential,
    // base64url, 43 characters, sent as `Authorization: Bearer`), CLOUDDRIVE_CONTEXT_KEY_ID (the `kid` of the context
    // key, `[A-Za-z0-9._-]{1,64}`, rotated with it), CLOUDDRIVE_CONTEXT_PRIVATE_KEY (the Ed25519 seed that signs call
    // contexts: 32 raw bytes in standard base64, 44 characters, no PEM; libsodium crypto_sign_seed_keypair; a 64-byte
    // secret key is accepted too), CLOUDDRIVE_RUNNER_URL (the URL the sandbox runner reaches the service at, put before
    // the paths of staged uploads and restore grants; unset = the service URL; URLs sent back are resolved to the
    // service again), CLOUDDRIVE_SERVER_CLIENT_CERT_FILE / CLOUDDRIVE_SERVER_CLIENT_KEY_FILE (PEM file paths of a client
    // certificate for a gateway that asks for one, handed to the HTTP client as local_cert / local_pk).
    'service' => [
        // the host deployment's id, the `iss` of every call context, e.g. `my-app`
        'hostId' => null,
        // one call's timeout; a call with an operation key, a GET and a PUT of bytes in memory are retried up to maxAttempts (never a streamed body)
        'timeoutSeconds' => 30,
        'maxAttempts' => 3,
        // the first retry waits this long, every further one twice as long (a `Retry-After` of the service wins)
        'retryBaseDelayMilliseconds' => 200,
        // a busy or restarting service (429 no free slot, 502, 503 but TENANT_UNAVAILABLE, 504) is waited for past
        // maxAttempts, with the doubled pause (±20 % jitter), this many seconds in all: in a worker or command …
        'transientRefusalWaitSeconds' => 20,
        // … and in a web request (a person waits; a tile or preview shows its placeholder and the screen tries again)
        'transientRefusalWaitSecondsInWebRequest' => 2,
        // the Retry-After a transient refusal carries when the service sent none (the host's 503 and an agent's tool
        // result name it)
        'transientRefusalRetryAfterSeconds' => 5,
        // the drive calls one process may send per minute (0 = none): above it a call is refused before it is sent,
        // naming the routes that used the budget (a loop per file), instead of using up the tenant's requests of the
        // minute for every process of the host (the service's requestsPerMinute counts per pod)
        'requestBudgetPerMinute' => 600,
        // lifetime of a call context (at most 60 s, a limit of the service)
        'contextLifetimeSeconds' => 30,
        // headers on every call to the service, for a gateway in front of it: name → value (never a secret here).
        // Values are never logged.
        'extraHeaders' => null,
        // headers whose value is a secret: name → the environment variable that holds it, e.g.
        // ['X-Gateway-Token' => 'PLATFORM_GATEWAY_TOKEN']; a named variable that is unset or empty fails the call
        'extraHeaderEnvironmentVariables' => null,
    ],
    // how a download reaches the browser (the service API names the key `CloudDrive.content`): `stream` =
    // the host's PHP streams the service's bytes (the default), `x-accel` = the host answers `X-Accel-Redirect` to
    // `accelInternalPrefix`, an internal nginx location that proxies to the service's `/drive-content/` with the credential
    'content' => [
        'deliveryMode' => 'stream',
        'accelInternalPrefix' => '/internal/drive',
        // the window of a preview URL (thumbnail, tile, preview of a picture): the URL stays the same for half the
        // window, so a browser that saw it keeps the picture in its cache; at most the service's
        // `derivatives.urlWindowSeconds` (3600) is cached
        'previewUrlWindowSeconds' => 3600,
    ],
    // the host's content URL (its own token, checked on every fetch) and the download stream
    'transfer' => [
        // lifetime of a content URL (download, preview, thumbnail); rights and scan state are checked on every fetch
        'tokenLifetimeSeconds' => 600,
        // a download is streamed in chunks of this size, each flushed
        'streamChunkBytes' => 1024 * 1024,
        // where the host mounted CloudDriveContentControllerTrait (public: the URL carries a signed token)
        'contentUrlPrefix' => '/api/public/drive/content',
    ],
    // the host's deep link into its drive screen, on file cards, the drive location widget and resolved locations;
    // placeholders {spaceId}, {nodeId}, {folderNodeId} (a file's folder), {path} (with a leading slash, URL-encoded),
    // e.g. '/admin/drive?space={spaceId}&path={path}&file={nodeId}'; null = no links
    'adminLinkTemplate' => null,
    // root folders whose files are a person's own data (audience PERSONAL of the file source `drive`: never copied into
    // another store, never kept for a model); none by default, a host names its own (e.g. ['customer-files'])
    'personalFolders' => [],
    // the drive's sink of files the agent's tools make (generated pictures): the stores of the host that write at once
    // (cache locks across its processes; 0 = no limit) and how long a store waits for a slot before it writes without
    // one. A slot covers the write's few calls only (the scan is waited for outside it), so 4 slots carry about two
    // stores a second: a wave of dozens of tool runs waits seconds. Keep maxConcurrentWrites well below the service's
    // background slots (14 per pod − 3 kept for interactive reads): the agent's shell needs slots too
    'agentFileSink' => [
        'maxConcurrentWrites' => 4,
        'writeSlotWaitSeconds' => 60,
    ],
    // copyFiles: the most Drive→Drive copies of one call sent side by side (each holds a write slot of agentFileSink
    // while it runs); 1 = one after the other. 4 needs a drive service with the folder lock (ddd-clouddrive-server
    // after 3.4.0): an older one deadlocks on parallel writes into one folder and answers 500, after which the client
    // sends the rest of the call one at a time (DriveServiceClient::SIDE_BY_SIDE_DEGRADE_STATUS_CODE)
    // commitDriveChanges: holdMineUntilConfirmed = true holds a `mine` resolution back (nothing saved for that path)
    // until the call names the path in confirmMine, which the held-back answer asks for after `drive diff`; false (the
    // default): mine is saved at once, the conflict answer only tells the model to look at the drive's version first
    'agentCommits' => [
        'holdMineUntilConfirmed' => false,
    ],
    'agentCopies' => [
        'maxSideBySideCopies' => 4,
    ],
    // the largest file DriveImportsService copies in from another file source; null = the default of 50 MB
    'maxImportBytes' => null,
    // the most pixels of a picture an import decodes (to remove its metadata), refused before the read from the source's
    // facts; null = Core's FileSourcesService::PREVIEW_SOURCE_MAX_PIXELS (50 megapixels). A plain byte copy is not capped
    'maxImportSourcePixels' => null,
    // searches of the drive's own spaces (C3, C4)
    'search' => [
        // a content search (`inContent=true` on a service with the content index) answers its page in fused order;
        // the client reranks the whole page with ddd-ai's passage rerank (AIPassageRerankService, mgamadeus/ddd-ai
        // from 4.4, when installed). false = keep the service's order
        'rerankContentHits' => true,
        // the file manager's searches (per space and across spaces) keep the service's order: its rank classes and
        // quality cut, no model call on the screen; true = rerank the screen's page like the agent's
        'rerankScreenContentHits' => false,
        // the rerank answers within this many milliseconds or the fused order stays (the model call gets it as its
        // timeout beside ddd-ai); 0 = no deadline
        'rerankDeadlineMilliseconds' => 3000,
        // the agent's findFiles leaves out content hits the rerank judged below this score (kept 1.0, left out 0.0)
        // and names how many; 0 keeps every hit
        'agentMinRerankScore' => 0.5,
        // translations of short content queries (at most maxQueryWords words) into the index languages by a cheap text
        // model of ddd-ai, sent to the drive service as translatedTerms (rank class TRANSLATED_WORDS: "auge" finds
        // "body-eye.png"). model null = off (no call). A search never waits for the model (0.5 to 1.7 s for a new
        // word): a new query is answered without translations (queryTranslationPending) and translated after the
        // response with modelTimeoutMilliseconds; the screen searches once more. deadlineMilliseconds: how long a
        // search waits for a call another request started. Answers cached per query for cacheTtlSeconds, a failed or
        // empty answer for failureCacheTtlSeconds. File-name-like queries are not translated.
        // The screen's searches ask the model only for a query the typing rested on: the first request of a new query
        // starts no call (pending); the screen asks again restMilliseconds later with translateQuery=true when the
        // query is still the same, and only that request starts the call. A known translation applies at once. The
        // agent's search and commands translate at once. minQueryLetters: a query with fewer letters (digits and signs
        // not counted) is never translated. reasoningEffort: the model's reasoning effort (none, minimal, low, medium,
        // high, xhigh; null = the model's default; an unknown value is logged once and ignored; needs ddd-ai 4.6)
        'queryTranslation' => [
            'model' => null,
            'reasoningEffort' => null,
            'languages' => ['de', 'en'],
            'maxQueryWords' => 3,
            'minQueryLetters' => 3,
            'restMilliseconds' => 1200,
            'deadlineMilliseconds' => 300,
            'modelTimeoutMilliseconds' => 8000,
            'cacheTtlSeconds' => 2592000,
            'failureCacheTtlSeconds' => 300,
        ],
    ],
    // machine captions of pictures without description (DriveCaptionsService, app:clouddrive:captions:generate; needs
    // mgamadeus/ddd-ai with a vision model: AI.vision.defaultModel or AI.imageCaption.model). ON by default wherever a
    // vision model resolves: the pictures' TILE goes to that model's provider. false = no picture is sent; a tenant is
    // switched off at the drive service (`contentIndex.captions.enabled` false in its tenant file)
    'captions' => [
        'enabled' => true,
        // TILE (about 960 px) or PREVIEW (about 2048 px): the picture the model reads
        'inputKind' => 'TILE',
        // a picture whose TILE showed text is read once more from its PREVIEW (a second model call), that caption kept
        'secondPassWithPreviewWhenTextVisible' => false,
        // the language of the captions (keywords are English); null = the host's (DriveCaptionsService::findCaptionLanguageCode())
        'languageCode' => null,
        // pictures of one run of app:clouddrive:captions:generate without --limit
        'limit' => 100,
    ],
    // viewing a connected drive's file (its preview, its PDF rendition, the content route's inline and download):
    // ExternalDriveContentService::findOrStartViewMaterialization(). With skipMalwareScan true a file of at most
    // skipMalwareScanUpToBytes is shown after the type policy WITHOUT our malware scan, because the provider scans it
    // (Google Drive scans files up to 100 MB); larger files, copies into our drive, the agent's reads, the sandbox and
    // ZIP downloads are always scanned. false = every view waits for our scan
    'connectedDriveViewing' => [
        'skipMalwareScan' => true,
        'skipMalwareScanUpToBytes' => 104857600,
        // the first view of a larger file fetches its bytes after the response: the rendition route answers PENDING
        // (reasonCode FETCH_PENDING) at once instead of after the whole download and intake. 0 = always in the request
        'deferFetchAboveBytes' => 8388608,
    ],
    // ZIP downloads of a connected drive (ExternalDriveAdminService::prepareArchive(): every file is fetched from the
    // provider first); the drive's own spaces use the service's limits (`archives` of its settings), which apply on top
    'archives' => [
        'externalMaxFiles' => 500,
        'externalMaxBytes' => 2 * 1024 * 1024 * 1024,
    ],
];
