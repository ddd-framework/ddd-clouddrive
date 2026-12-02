<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Exceptions;

use DDD\Infrastructure\Exceptions\ConflictException;

/**
 * The drive service answered: 409 an operation key in use or bound to another request, a node or folder held by a
 * prepared transfer, a folder in the trash, a purged blob, a blob in use, a feed cursor of another epoch. Match
 * {@see self::$reasonCode} against the `REASON_*` constants (the sandbox does too).
 *
 * @phpstan-consistent-constructor
 */
class DriveServiceConflictException extends ConflictException
{
    use DriveServiceErrorTrait;

    /** @var string C8, C10 (target), F5, F7: the folder written into is in the trash */
    public const string REASON_FOLDER_TRASHED = 'FOLDER_TRASHED';

    /** @var string F5, F7: the content-known blob was purged meanwhile; reserve again */
    public const string REASON_BLOB_PURGED = 'BLOB_PURGED';

    /** @var string The node, or the folder written into (C8, C9, C10, F5, F7), is held by a prepared transfer */
    public const string REASON_NODE_LOCKED_BY_TRANSFER = 'NODE_LOCKED_BY_TRANSFER';

    /** @var string J1: the cursor is from another feed epoch (restore); the body carries the current `epoch` */
    public const string REASON_CURSOR_FROM_OTHER_EPOCH = 'CURSOR_FROM_OTHER_EPOCH';

    /** @var string Another attempt of the same operation key still runs (retried by the client) */
    public const string REASON_OPERATION_IN_PROGRESS = 'OPERATION_IN_PROGRESS';

    /** @var string F3, I16: a single PUT on a blob that is no longer UPLOADING; read the blob, do not send again */
    public const string REASON_UPLOAD_COMPLETED = 'UPLOAD_COMPLETED';
}
