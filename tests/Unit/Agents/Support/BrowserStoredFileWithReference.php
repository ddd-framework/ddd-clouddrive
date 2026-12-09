<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\AI\Entities\Browser\Files\BrowserStoredFile;

/** The stored file of ddd-agent-browser 0.10.0 and later (with `reference`), over the 0.9.x stand-in of the suite */
class BrowserStoredFileWithReference extends BrowserStoredFile
{
    public ?string $reference = null;
}
