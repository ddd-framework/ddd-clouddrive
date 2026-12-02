<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Core;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * The typed import origin is checked by its form: the drive service validates the entity and knows neither the host's
 * file sources (`media`, `chat`, …) nor the providers of ddd-agents, so a check against a registry refused every import.
 */
class DriveFileVersionImportOriginTest extends TestCase
{
    public function testAnyWellFormedSourceNameAndProviderIsTaken(): void
    {
        $this->assertSame([], $this->findViolatedProperties('media', null));
        $this->assertSame([], $this->findViolatedProperties('chat', null));
        $this->assertSame([], $this->findViolatedProperties(DriveFileVersion::IMPORT_SOURCE_NAME_EXTERNAL, 'GOOGLE'));
        $this->assertSame([], $this->findViolatedProperties(null, null));
    }

    public function testAMalformedSourceNameOrProviderIsRefused(): void
    {
        $this->assertSame(['importSourceName'], $this->findViolatedProperties('media library', null));
        $this->assertSame(['importSourceName'], $this->findViolatedProperties(str_repeat('a', 33), null));
        $this->assertSame(['importProvider'], $this->findViolatedProperties('external', '<script>'));
    }

    /** @return string[] the properties with a violation */
    protected function findViolatedProperties(?string $importSourceName, ?string $importProvider): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $violatedProperties = [];
        foreach (['importSourceName' => $importSourceName, 'importProvider' => $importProvider] as $propertyName => $value) {
            foreach ($validator->validatePropertyValue(DriveFileVersion::class, $propertyName, $value) as $violation) {
                $violatedProperties[] = $propertyName;
            }
        }
        return array_values(array_unique($violatedProperties));
    }
}
