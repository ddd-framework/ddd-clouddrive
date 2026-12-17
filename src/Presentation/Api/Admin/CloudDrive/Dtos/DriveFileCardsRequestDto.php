<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Admin\CloudDrive\Dtos;

use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** File cards for references (`drive/<id>`, `external/<id>` of a connected drive), e.g. of a `DriveFiles` widget. */
class DriveFileCardsRequestDto extends RequestDto
{
    /** @var string[] The references, at most 100 */
    #[Parameter(in: Parameter::BODY, required: true)]
    public array $references = [];

    /**
     * @var int|null The agent space of the conversation the card was written in (the widget's `agentSpaceId`): a file
     *     of a connected drive is then read under the release to that space (a folder restricted to agent spaces
     *     counts there only); null = every space the viewer is a member of. Our drive's files ignore it.
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $agentSpaceId = null;
}
