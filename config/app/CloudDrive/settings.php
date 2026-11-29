<?php

declare(strict_types=1);

/**
 * Module settings, read as `Config::get('CloudDrive.settings')`.
 */
return [
    // the object store of the file bytes (Common.ObjectStorage stores, OBJECT_STORAGE_CLOUDDRIVE_*)
    'objectStorageName' => 'clouddrive',
    // every byte between a client and the store goes through the backend (no presigned URL reaches a client, the
    // bucket needs no CORS rule and no lifecycle rule); host limits: README › "Host requirements"
    'transfer' => [
        // one request carries one part: keep it below post_max_size, client_max_body_size and memory_limit
        'partBytes' => 16 * 1024 * 1024,
        // an upload up to this size goes in one request (PUT …/uploads/{id}/content), a larger one in parts
        'singlePartMaxBytes' => 16 * 1024 * 1024,
        // lifetime of a content URL (download, preview, thumbnail); rights and scan state are checked on every fetch
        'tokenLifetimeSeconds' => 600,
        // a download is streamed in chunks of this size, each flushed
        'streamChunkBytes' => 1024 * 1024,
        // where the host mounted CloudDriveContentControllerTrait (public: the URL carries a signed token)
        'contentUrlPrefix' => '/api/public/drive/content',
    ],
    // the presigned requests of a working copy's runner (server side, never a client): their lifetime and the size from
    // which the runner sends an upload in parts
    'uploadUrlLifetimeSeconds' => 3600,
    'multipartThresholdBytes' => 64 * 1024 * 1024,
    // an unfinished upload or an unreferenced staged blob is swept after this many hours
    'unfinishedUploadExpiryHours' => 24,
    // the ingest of a new version (hash, scan, release) in a worker: DriveIngestVersionMessage on the transport
    // `drive_ingest` (route it and give it a consumer); false = inside the request or commit (a scan of seconds each)
    'asyncIngest' => false,
    // a move of files to another space (POST …/nodes/transfer) as a job: DriveSpaceTransferMessage on the transport
    // `drive_ingest` (like the ingest); false = inside the request (at most 200 nodes, 2000 files)
    'asyncTransfer' => false,
    // an access (a preview opened: VIEWED, an original downloaded: DOWNLOADED) by the same person of the same file and
    // version within this many seconds is recorded once; 0 = every grant
    'accessEventDedupSeconds' => 600,
    // accesses (VIEWED, DOWNLOADED, READ_BY_AGENT) older than this many days are deleted by app:drive:maintain;
    // 0 or null = kept as long as the space (the default; a host sets e.g. 365). Changes (created, moved, trashed …)
    // are never deleted by age.
    'accessEventRetentionDays' => 0,
    // the host's deep link into its drive screen, on file cards, the drive location widget and resolved locations;
    // placeholders {spaceId}, {nodeId}, {folderNodeId} (a file's folder), {path} (with a leading slash, URL-encoded),
    // e.g. '/admin/drive?space={spaceId}&path={path}&file={nodeId}'; null = no links
    'adminLinkTemplate' => null,
    // the maintenance redoes the ingest of a version whose blob waits longer than this (a lost worker run)
    'staleIngestMinutes' => 15,
    // app:drive:maintain dispatches rescans and lost ingests to the `drive_ingest` worker, one message per version; a
    // version it dispatched is not dispatched again for this long (a lost message is sent again after it)
    'ingestDispatchLockMinutes' => 60,
    // the maintenance sends a waiting blob again only when its last ingest message was handled, or after this many
    // hours (a lost message): a backlog never grows by repeated messages for the same blob (DriveBlob::$ingestDispatchedAt)
    'ingestLostMessageHours' => 6,
    // bulk ingests (DriveIngestVersionMessage::$isBulk: the maintenance's rescans and lost ingests, many files of a
    // download job) on their own transport `drive_ingest_bulk` with its own consumer, so a person's upload never waits
    // behind them. Switch on only together with that transport and its consumer (a stamp for a transport that does
    // not exist fails the dispatch); off, every ingest takes the message's routing.
    'bulkIngestTransport' => false,
    // the malware scanner of the ingest, by name (DriveMalwareScanner::getScannerName(), or its class): 'clamscan'
    // (the module's, a process per file, settings below), 'clamd' (the module's, a running clamd, streamed; block
    // `clamd`) or a host's own scanner. Fails closed: an unknown or empty name, a scanner that
    // cannot run or times out leaves the blob SCAN_FAILED (never released; app:drive:maintain scans it again).
    // 'none' releases unscanned: development only.
    // (deprecated: `malwareScannerCommand`, a command string, is still split into words and run by the clamscan scanner)
    'malwareScanner' => 'clamscan',
    'clamscan' => [
        'binary' => 'clamscan',
        // the signature directory when it is not clamscan's default (e.g. the one freshclam keeps current)
        'databaseDirectory' => null,
        // limits; with alertExceedsMax / alertEncrypted a file above them or an encrypted archive is reported (BLOCKED)
        // instead of passing unscanned
        'maxFileSize' => '2000M',
        'maxScanSize' => '4000M',
        'maxRecursion' => 16,
        'maxFiles' => 10000,
        'alertExceedsMax' => true,
        'alertEncrypted' => true,
        'timeoutSeconds' => 600,
    ],
    // `malwareScanner: clamd`: a running clamd over its socket (INSTREAM), streamed from the store: no local copy, no
    // signature load per file. The limits mirror clamd.conf (MaxFileSize, MaxScanSize, StreamMaxLength; clamd's own
    // defaults when unset): a file above the smallest is not sent (BLOCKED with the scan-limit reason). clamd.conf
    // needs AlertExceedsMax / AlertEncrypted yes (otherwise a file beyond the limits passes as scanned).
    'clamd' => [
        // tcp://host:port or unix:///path/to/clamd.sock; null = no clamd (every scan FAILED)
        'address' => null,
        'connectTimeoutSeconds' => 5,
        // a refused connection is tried again every 2 s for this long (clamd restarting loads its signatures for
        // ~40 s); after it the scan is FAILED and the maintenance scans the blob again. 0 = no waiting
        'unreachableRetrySeconds' => 0,
        // the longest wait for clamd on one read or write (its answer comes after the whole stream is scanned): keep it
        // above clamd.conf MaxScanTime (clamd's default 120 s)
        'timeoutSeconds' => 300,
        'chunkBytes' => '1M',
        'maxFileSize' => '100M',
        'maxScanSize' => '400M',
        'streamMaxLength' => '25M',
        // signatures older than this (clamd's VERSION date) fail the scan; null = not checked
        'maxSignatureAgeHours' => null,
    ],
    // PDF renditions of Office files (docx, xlsx, pptx, odt, ods, odp), so a reader sees them in the PDF viewer:
    // GET …/nodes/{id}/rendition answers READY, PENDING or FAILED; the PDF is stored next to the blob, once per
    // content. The conversion is a DriveOfficeRenditionMessage on the transport `drive_render`: route it and give it a
    // consumer whose image holds LibreOffice and fonts (README › "Office renditions"). A message routed nowhere runs
    // INSIDE THE REQUEST that asked (LibreOffice in a web process, for up to timeoutSeconds): switch this on only
    // together with the routing and the consumer.
    'officeRenditions' => [
        'enabled' => false,
        // a larger file gets no rendition (and its list item no hasPdfRendition)
        'maxSourceBytes' => 50 * 1024 * 1024,
        // one conversion is killed after this many seconds; a conversion nobody answered for twice as long is
        // dispatched again by the next request
        'timeoutSeconds' => 120,
        // only the first pages (slides, sheet pages) are converted
        'maxPages' => 300,
        // the LibreOffice binary: a plain name on /usr/local/bin:/usr/bin:/bin or an absolute path
        'binary' => 'soffice',
        // words put before the binary, each a separate word (never a shell string), for an image that can switch the
        // uid or wrap the process, e.g. ['setpriv', '--reuid=65534', '--regid=65534', '--clear-groups', '--'];
        // empty = the converter runs with the worker's uid (it can then read /proc/<worker pid>/environ)
        'commandPrefix' => [],
        // the converter's address space cap in bytes (prlimit --as, when installed); LibreOffice reserves far more
        // than it uses, so not below 4 GiB; null = no cap
        'addressSpaceBytes' => 4 * 1024 * 1024 * 1024,
    ],
    // system folders of an agent workspace: hidden, not scanned; their files expire after this many days
    'systemFolders' => [
        'work' => ['expiryDays' => 7],
    ],
    // root folders whose files are a person's own data (audience PERSONAL of the file source `drive`: never copied into
    // another store, never kept for a model); none by default, a host names its own (e.g. ['customer-files'])
    'personalFolders' => [],
    // the largest file DriveImportsService copies in from another file source; null = the default of 50 MB
    'maxImportBytes' => null,
    // paths never taken into a working copy commit (gitignore-like prefixes and names)
    'workingCopyExcludedNames' => ['.venv', 'node_modules', '__pycache__', '.git', '.runner', '.cache', 'mounts', 'drivespaces'],
];
