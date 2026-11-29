<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * Completes an upload into a file of an external drive: a new file, or new content of the file of that name when
 * `expectedRevision` or `replaceExisting` is sent.
 */
class DriveExternalUploadCompleteRequestDto extends RequestDto
{
    /** @var int The upload (blob) id */
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveBlobId;

    /** @var int|null The target folder (an item id of the upload's space); omitted = the root */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $parentItemId = null;

    /** @var string The file name */
    #[Parameter(in: Parameter::BODY, required: true)]
    public string $name = '';

    /** @var string|null The `revision` of the file this upload replaces; a file that changed since is a conflict */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $expectedRevision = null;

    /** @var bool|null Replace the file of that name whatever its revision */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?bool $replaceExisting = null;
}
