<?php

declare(strict_types=1);

/**
 * Copies the process environment into $_ENV and $_SERVER before the drive server's front controller or console runs:
 * the server reads its settings from there, and PHP's built-in server and CLI fill them only per `variables_order`.
 */
foreach (getenv() as $variableName => $value) {
    $_ENV[$variableName] ??= $value;
    $_SERVER[$variableName] ??= $value;
}
