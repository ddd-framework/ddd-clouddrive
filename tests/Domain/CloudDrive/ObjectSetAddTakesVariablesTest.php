<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * `ObjectSet::add()` takes its elements by reference: an argument that is a call result or a `new` expression raises
 * "Only variables should be passed by reference", which a debug kernel turns into an exception (a store that throws
 * while building its mounts mounts nothing). Every `->add(` in the package's sources passes variables.
 */
class ObjectSetAddTakesVariablesTest extends TestCase
{
    public function testEveryAddPassesVariables(): void
    {
        $sourceDirectory = dirname(__DIR__, 3) . '/src';
        $violations = [];
        $fileIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($fileIterator as $sourceFile) {
            if ($sourceFile->getExtension() !== 'php') {
                continue;
            }
            foreach (file($sourceFile->getPathname()) ?: [] as $lineIndex => $sourceLine) {
                if (preg_match('/->add\(\s*(\$this->\w+\(|\$\w+->\w+\(|static::|self::|parent::|new\s|[A-Za-z_\\\\]+\()/', $sourceLine) === 1) {
                    $violations[] = substr($sourceFile->getPathname(), strlen($sourceDirectory) + 1) . ':' . ($lineIndex + 1) . ': ' . trim($sourceLine);
                }
            }
        }
        self::assertSame([], $violations, 'pass a variable to ObjectSet::add(), never a call result or a new expression');
    }
}
