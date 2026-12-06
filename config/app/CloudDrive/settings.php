<?php

declare(strict_types=1);

/**
 * Client settings, read as `Config::get('CloudDrive.settings')`. The drive itself (store, scanner, ingest, renditions,
 * space kinds, type policies, system folders, working-copy exclusions, part sizes) is the drive service's configuration
 * (`mgamadeus/ddd-clouddrive-server`, `CloudDrive.Server.*`); the client reads what it needs from `GET /settings` (L2,
 * {@see \DDD\Domain\CloudDrive\Services\DriveServiceSettingsService}).
 */
return [
    // the drive service: every value is overridden by its environment variable
    // (DriveServiceClient::ENVIRONMENT_VARIABLES); the credential and the signing key belong in the environment only
    'service' => [
        // the service's internal address, e.g. http://clouddrive-server.<namespace>.svc:8080 (CLOUDDRIVE_SERVER_BASE_URL)
        'url' => null,
        // the host's service credential (base64url, 43 characters), sent as `Authorization: Bearer` (CLOUDDRIVE_SERVER_CREDENTIAL)
        'credential' => null,
        // the host deployment's id, the `iss` of every call context, e.g. `my-app` (CLOUDDRIVE_HOST_ID)
        'hostId' => null,
        // the `kid` of the context signing key, `[A-Za-z0-9._-]{1,64}` (CLOUDDRIVE_CONTEXT_KEY_ID)
        'contextKeyId' => null,
        // the Ed25519 seed that signs call contexts: 32 raw bytes in standard base64 (44 characters), no PEM;
        // libsodium crypto_sign_seed_keypair (CLOUDDRIVE_CONTEXT_SIGNING_KEY; a 64-byte secret key is accepted too)
        'contextSigningKey' => null,
        // one call's timeout; a call with an operation key, a GET and a PUT of bytes are retried up to maxAttempts
        'timeoutSeconds' => 30,
        'maxAttempts' => 3,
        // the first retry waits this long, every further one twice as long (a `Retry-After` of the service wins)
        'retryBaseDelayMilliseconds' => 200,
        // lifetime of a call context (at most 60 s, a limit of the service)
        'contextLifetimeSeconds' => 30,
        // the base URL the sandbox runner reaches the service at, put before the paths of staged uploads and restore
        // grants (CLOUDDRIVE_RUNNER_BASE_URL); null = `url`. URLs sent back are resolved to the service again.
        'runnerBaseUrl' => null,
        // headers on every call to the service, for a gateway in front of it: a JSON object of name → value in
        // CLOUDDRIVE_SERVER_EXTRA_HEADERS, or an array here. Values are never logged.
        'extraHeaders' => null,
        // a client certificate for a gateway that asks for one: PEM file paths (CLOUDDRIVE_SERVER_CLIENT_CERT,
        // CLOUDDRIVE_SERVER_CLIENT_KEY), handed to the HTTP client as local_cert / local_pk
        'clientCertificatePath' => null,
        'clientKeyPath' => null,
    ],
    // how a download reaches the browser (the service API names the key `CloudDrive.content`): `stream` =
    // the host's PHP streams the service's bytes (the default), `x-accel` = the host answers `X-Accel-Redirect` to
    // `accelInternalPrefix`, an internal nginx location that proxies to the service's `/drive-content/` with the credential
    // each value overridden by CLOUDDRIVE_DELIVERY_MODE / CLOUDDRIVE_ACCEL_INTERNAL_PREFIX
    'content' => [
        'deliveryMode' => 'stream',
        'accelInternalPrefix' => '/internal/drive',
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
    // the largest file DriveImportsService copies in from another file source; null = the default of 50 MB
    'maxImportBytes' => null,
    // the most pixels of a picture an import decodes (to remove its metadata), refused before the read from the source's
    // facts; null = Core's FileSourcesService::PREVIEW_SOURCE_MAX_PIXELS (50 megapixels). A plain byte copy is not capped
    'maxImportSourcePixels' => null,
    // ZIP downloads of a connected drive (ExternalDriveAdminService::prepareArchive(): every file is fetched from the
    // provider first); the drive's own spaces use the service's limits (`archives` of its settings,
    // CLOUDDRIVE_ARCHIVE_MAX_FILES / CLOUDDRIVE_ARCHIVE_MAX_BYTES), which apply on top
    'archives' => [
        'externalMaxFiles' => 500,
        'externalMaxBytes' => 2 * 1024 * 1024 * 1024,
    ],
];
