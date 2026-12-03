<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\External;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyPart;
use DDD\Domain\CloudDrive\Entities\AI\Transfers\DriveExternalCopyParts;

/**
 * What one item of a copy inside a connected drive copies: its parts in the order walked (files, empty folders below a
 * copied folder) and a line per file or folder it leaves out ("path: reason")
 * ({@see \DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveAdminService::buildCopyPlan()}).
 */
class DriveExternalCopyPlan extends ValueObject
{
    public DriveExternalCopyParts $copyParts;

    /** @var string[] Each file or folder not copied, "path: reason" */
    public array $refusedLines = [];

    public function __construct()
    {
        $this->copyParts = new DriveExternalCopyParts();
        parent::__construct();
    }

    public function addCopyPart(DriveExternalCopyPart $driveExternalCopyPart): void
    {
        $this->copyParts->add($driveExternalCopyPart);
    }

    public function addRefusedLine(string $refusedLine): void
    {
        $this->refusedLines[] = $refusedLine;
    }

    public function countCopyParts(): int
    {
        return $this->copyParts->count();
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)spl_object_id($this));
    }
}
