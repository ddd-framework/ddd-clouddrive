<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Domain\CloudDrive\AI\Support;

use DDD\Infrastructure\Libs\Config;
use ReflectionProperty;

/**
 * An application config directory of the tests, as an application ships one (`config/app/<Area>/<file>.php`): written
 * to a temporary folder, registered as an application root (`Config::addConfigDirectory()`), so `Config::getSetting()`
 * (Core 3.60+, the application tier) and `Config::get()` (before) both read it; what the config read before is
 * forgotten meanwhile. {@see remove()} puts the config's state back as it was and deletes the folder.
 */
class TemporaryApplicationConfigDirectory
{
    /** @var string[] The static properties of Config that hold roots and what was read from them */
    public const array CONFIG_STATE_PROPERTIES = [
        'appRootDirectories',
        'configTree',
        'configNodeRootRanksByPath',
        'configNodePathsWithoutOwnFile',
        'settingValuesByTierKey',
        'configTreesByTierKey',
        'configNodeRootRanksByTierKey',
        'configNodePathsWithoutOwnFileByTierKey',
    ];

    public string $directory;

    /** @var array<string, mixed> The config's state before the directory was added, by property name */
    protected array $configStateBefore = [];

    /**
     * @param array<string, array<string, mixed>> $valuesByFile the files below the directory (`AI/drives` => values)
     */
    public static function create(array $valuesByFile): static
    {
        $temporaryApplicationConfigDirectory = new static();
        $temporaryApplicationConfigDirectory->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ddd-clouddrive-app-config-' . bin2hex(random_bytes(6));
        foreach ($valuesByFile as $relativeFilePath => $values) {
            $filePath = $temporaryApplicationConfigDirectory->directory . DIRECTORY_SEPARATOR . $relativeFilePath . '.php';
            if (!is_dir(dirname($filePath))) {
                mkdir(dirname($filePath), 0700, true);
            }
            file_put_contents($filePath, "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($values, true) . ";\n");
        }
        foreach (self::CONFIG_STATE_PROPERTIES as $propertyName) {
            if (!property_exists(Config::class, $propertyName)) {
                continue;
            }
            $configProperty = new ReflectionProperty(Config::class, $propertyName);
            $temporaryApplicationConfigDirectory->configStateBefore[$propertyName] = $configProperty->isInitialized() ? $configProperty->getValue() : [];
            // forget what was read so far (Config::get() before Core 3.60 keeps a value it read once): the next read
            // goes through the roots, the new one first
            if ($propertyName !== 'appRootDirectories') {
                $configProperty->setValue(null, []);
            }
        }
        Config::addConfigDirectory($temporaryApplicationConfigDirectory->directory);
        return $temporaryApplicationConfigDirectory;
    }

    public function remove(): void
    {
        foreach ($this->configStateBefore as $propertyName => $valueBefore) {
            (new ReflectionProperty(Config::class, $propertyName))->setValue(null, $valueBefore);
        }
        $this->configStateBefore = [];
        $this->deleteDirectory($this->directory);
    }

    protected function deleteDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entryName) {
            if ($entryName === '.' || $entryName === '..') {
                continue;
            }
            $entryPath = $directory . DIRECTORY_SEPARATOR . $entryName;
            is_dir($entryPath) ? $this->deleteDirectory($entryPath) : unlink($entryPath);
        }
        rmdir($directory);
    }
}
