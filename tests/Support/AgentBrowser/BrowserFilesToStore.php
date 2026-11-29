<?php

declare(strict_types=1);

// Test stand-in: a copy of the class of ddd-agent-browser, loaded only when the package is not installed

namespace DDD\Domain\AI\Entities\Browser\Files;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Files handed to the sink together (a dedupe lookup asks for all files of a page at once)
 *
 * @property BrowserFileToStore[] $elements
 * @method BrowserFileToStore[] getElements()
 * @method BrowserFileToStore|null first()
 */
class BrowserFilesToStore extends ObjectSet
{
}
