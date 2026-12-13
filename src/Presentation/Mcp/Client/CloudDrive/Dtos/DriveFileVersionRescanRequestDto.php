<?php

declare(strict_types=1);

namespace DDD\Presentation\Mcp\Client\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** Input of `rescanDriveFileVersion`: the malware scan of one version of one file whose scan failed, again. */
class DriveFileVersionRescanRequestDto extends RequestDto
{
    /** @var string The file: a workspace path (`drivespaces/team/Reports/plan.pdf`) or a reference `drive/<id>` */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $path = '';

    /** @var int|null The version NUMBER as getDriveFile lists it (`v3` → 3); empty: the file's newest version */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $versionNumber = null;

    /**
     * @var int|null Earlier form: a version id. Taken only when it is a version of the file in `path`; any other id is
     *     refused. Give `versionNumber` instead.
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $versionId = null;
}
