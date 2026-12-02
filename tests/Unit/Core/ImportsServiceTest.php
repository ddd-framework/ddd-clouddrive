<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\DriveImportsService;
use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\Files\Sources\FileReference;
use DDD\Infrastructure\Services\DDDService;
use PHPUnit\Framework\TestCase;

/**
 * What stays on the host side of an import: the file name, the source label, the scan wait per write.
 */
class ImportsServiceTest extends TestCase
{
    public function testScanWaitSecondsAreCappedAndNeverNegative(): void
    {
        $this->assertSame(0, DriveImportsService::findScanWaitSeconds(microtime(true) - 5));
        $this->assertSame(60, DriveImportsService::findScanWaitSeconds(microtime(true) + 600));
        $this->assertContains(DriveImportsService::findScanWaitSeconds(microtime(true) + 10), [10, 11]);
    }

    public function testFileNameDropsWhatANodeNameCannotHold(): void
    {
        $fileFacts = static::buildFileFacts("../re\x01port/2026.pdf");
        $this->assertSame('-re-port-2026.pdf', static::getDriveImportsService()->buildFileName($fileFacts));
        $longName = str_repeat('x', DriveNode::MAX_NAME_LENGTH + 20) . '.pdf';
        $shortened = static::getDriveImportsService()->buildFileName(static::buildFileFacts($longName));
        $this->assertSame(DriveNode::MAX_NAME_LENGTH, mb_strlen($shortened));
        $this->assertStringEndsWith('.pdf', $shortened);
        $this->assertSame('media-901', static::getDriveImportsService()->buildFileName(static::buildFileFacts('...')));
    }

    public function testSourceLabelNamesContainerAndReference(): void
    {
        $fileFacts = static::buildFileFacts('a.png');
        $fileFacts->containerLabel = 'Media library';
        $this->assertSame('Media library (media/901)', static::getDriveImportsService()->buildSourceLabel($fileFacts));
    }

    public static function buildFileFacts(string $name): FileFacts
    {
        $fileReference = new FileReference();
        $fileReference->sourceName = 'media';
        $fileReference->id = '901';
        $fileFacts = new FileFacts();
        $fileFacts->fileReference = $fileReference;
        $fileFacts->name = $name;
        return $fileFacts;
    }

    public static function getDriveImportsService(): DriveImportsService
    {
        /** @var DriveImportsService $driveImportsService */
        $driveImportsService = DDDService::instance()->getService(DriveImportsService::class);
        return $driveImportsService;
    }
}
