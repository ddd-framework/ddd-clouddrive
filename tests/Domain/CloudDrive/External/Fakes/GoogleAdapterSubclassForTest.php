<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\External\Fakes;

use DDD\Domain\AI\Services\Connections\Adapters\Google\GoogleAgentConnectionAdapter;

/** A host's own adapter derived from the Google adapter: it inherits no malware-check declaration (it declares its own) */
class GoogleAdapterSubclassForTest extends GoogleAgentConnectionAdapter
{
}
