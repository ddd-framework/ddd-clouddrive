<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Integration\Support;

use RuntimeException;

/**
 * The drive server (`mgamadeus/ddd-clouddrive-server`) for the client's integration suite: started once per process
 * with `php -S` on its reference kernel, against the throwaway PostgreSQL of the server
 * (`packages/ddd-clouddrive-server/tests/Integration/docker-compose.yml`, port 5436) in an own database
 * `ddd_clouddrive_client_test`, with a credential and an Ed25519 context key generated for this process. Ingest runs
 * in the request, no malware scanner (`none`), bytes on the local filesystem.
 *
 * Environment: `DDD_CLOUDDRIVE_SERVER_TEST_DB=1` turns the suite on; `DDD_CLOUDDRIVE_SERVER_PATH` (default: the
 * monorepo layout `vendor/mgamadeus/ddd-clouddrive/../../../packages/ddd-clouddrive-server`),
 * `DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT` (5436), `DDD_CLOUDDRIVE_CLIENT_TEST_PORT` (18089).
 */
class DriveTestServer
{
    public const string DATABASE_VARIABLE = 'DDD_CLOUDDRIVE_SERVER_TEST_DB';
    public const string HOST_ID = 'client-test-host';
    public const string KEY_ID = 'client-test-key';
    /** @var string The database of a run is this name plus `_<port>`: parallel runs on other ports never share data */
    public const string DATABASE_NAME = 'ddd_clouddrive_client_test';
    public const string DATABASE_PASSWORD = 'ddd-clouddrive-server-test';

    protected static ?self $instance = null;

    /** @var resource|null */
    protected $process = null;

    public readonly string $baseUrl;
    public readonly string $credential;
    public readonly string $readOnlyCredential;
    public readonly string $signingSecretKey;
    public readonly string $serverPath;
    public readonly string $storePath;
    public readonly string $logPath;

    protected function __construct()
    {
        $this->serverPath = (string)(getenv('DDD_CLOUDDRIVE_SERVER_PATH') ?: realpath(__DIR__ . '/../../../../../../packages/ddd-clouddrive-server'));
        if (!is_file($this->serverPath . '/app/public/index.php')) {
            throw new RuntimeException('The drive server is not at ' . $this->serverPath . ' (set DDD_CLOUDDRIVE_SERVER_PATH).');
        }
        $port = (int)(getenv('DDD_CLOUDDRIVE_CLIENT_TEST_PORT') ?: 18089);
        $this->baseUrl = 'http://127.0.0.1:' . $port;
        $this->credential = 'client-test-credential-' . bin2hex(random_bytes(8));
        $this->readOnlyCredential = 'client-test-read-only-' . bin2hex(random_bytes(8));
        $keyPair = sodium_crypto_sign_keypair();
        $this->signingSecretKey = sodium_crypto_sign_secretkey($keyPair);
        $runDirectory = sys_get_temp_dir() . '/ddd-clouddrive-client-test-' . getmypid();
        @mkdir($runDirectory, 0777, true);
        $this->storePath = $runDirectory . '/store';
        $this->logPath = $runDirectory . '/server.log';
        $environment = $this->buildEnvironment(base64_encode(sodium_crypto_sign_publickey($keyPair)));
        // the reference kernel's compiled container of APP_ENV=test (generated, git-ignored): rebuilt only when the
        // server's code is newer than it, so a parallel run on another port keeps its container
        $cacheDirectory = $this->serverPath . '/app/var/cache/test';
        if (is_dir($cacheDirectory) && filemtime($cacheDirectory) < $this->findNewestServerSourceTime()) {
            $this->removeDirectory($cacheDirectory);
        }
        $this->ensureDatabase();
        $this->runConsole(['app:drive:schema:apply'], $environment);
        $this->truncateTables();
        $this->startProcess($port, $environment);
    }

    public static function isEnabled(): bool
    {
        return getenv(self::DATABASE_VARIABLE) === '1';
    }

    public static function get(): self
    {
        return static::$instance ??= new static();
    }

    /** @return array<string, string> */
    protected function buildEnvironment(string $publicKeyBase64): array
    {
        $postgresPort = (string)(getenv('DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT') ?: '5436');
        return [
            'PATH' => (string)getenv('PATH'),
            'DDD_CLOUDDRIVE_SERVER_PATH' => $this->serverPath,
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            // the server's stage files of the suites (its app/config/app/@stages/test): ingest and transfers in the
            // request, no malware scanner, a filesystem store, Doctrine proxies in memory
            'APP_STAGE' => 'test',
            'APP_SECRET' => 'client-test-app-secret-not-a-secret',
            'PLATFORM_DB_DEFAULT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_PORT' => $postgresPort,
            'PLATFORM_DB_DEFAULT_DATABASE' => $this->getDatabaseName(),
            'PLATFORM_DB_DEFAULT_USER' => 'postgres',
            'PLATFORM_DB_DEFAULT_PASSWORD' => self::DATABASE_PASSWORD,
            'PLATFORM_DB_DEFAULT_SERVER_VERSION' => '18.0',
            'PLATFORM_DB_DEFAULT_DIRECT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_DIRECT_PORT' => $postgresPort,
            'CLOUDDRIVE_SERVER_API_KEYS' => self::HOST_ID . ':NORMAL:' . hash('sha256', $this->credential)
                . ',' . self::HOST_ID . ':READ_ONLY:' . hash('sha256', $this->readOnlyCredential),
            'CLOUDDRIVE_CONTEXT_PUBLIC_KEYS' => self::HOST_ID . ':' . self::KEY_ID . ':' . $publicKeyBase64,
            'CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS' => base64_encode(random_bytes(32)),
            'PLATFORM_STORAGE_CLOUDDRIVE_DIR' => $this->storePath,
        ];
    }

    /** @param string[] $arguments @param array<string, string> $environment */
    protected function runConsole(array $arguments, array $environment): void
    {
        $command = array_merge([PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/server-console.php'], $arguments, ['--no-interaction']);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->serverPath . '/app', $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not run the drive server console.');
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('The drive server console failed: ' . substr($output, -2000));
        }
    }

    /**
     * A connection to the server's test database, for a state no route of the suite's server reaches (its ingest runs
     * in the request without a scanner: a version waiting for its scan exists only when a test puts it back)
     */
    public function openDatabaseConnection(): \PDO
    {
        $postgresPort = (string)(getenv('DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT') ?: '5436');
        return new \PDO('pgsql:host=127.0.0.1;port=' . $postgresPort . ';dbname=' . $this->getDatabaseName(), 'postgres', self::DATABASE_PASSWORD, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Puts the newest version of a file back into the wait for its scan, as an asynchronous ingest leaves it: its blob
     * PENDING, the file without a released version
     */
    public function putNewestVersionBackIntoScan(int $driveNodeId): void
    {
        $pdo = $this->openDatabaseConnection();
        $pdo->prepare('UPDATE "DriveBlobs" SET "state" = \'PENDING\' WHERE "id" = (SELECT "version"."driveBlobId" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?)')
            ->execute([$driveNodeId]);
        $pdo->prepare('UPDATE "DriveNodes" SET "currentVersionId" = NULL WHERE "id" = ?')->execute([$driveNodeId]);
    }

    /** Leaves the newest version of a file with a failed scan, the version before it current (the scanner was down) */
    public function failScanOfNewestVersion(int $driveNodeId): void
    {
        $pdo = $this->openDatabaseConnection();
        $pdo->prepare('UPDATE "DriveBlobs" SET "state" = \'SCAN_FAILED\' WHERE "id" = (SELECT "version"."driveBlobId" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?)')
            ->execute([$driveNodeId]);
        $pdo->prepare('UPDATE "DriveNodes" "node" SET "currentVersionId" = (SELECT "previous"."id" FROM "DriveFileVersions" "previous" JOIN "DriveFileVersions" "newest" ON "newest"."id" = "node"."latestVersionId" WHERE "previous"."driveNodeId" = "node"."id" AND "previous"."versionNumber" = "newest"."versionNumber" - 1) WHERE "node"."id" = ?')
            ->execute([$driveNodeId]);
    }

    /** Releases the newest version of a file as a clean scan does: its blob RELEASED, the version current */
    public function releaseNewestVersion(int $driveNodeId): void
    {
        $pdo = $this->openDatabaseConnection();
        $pdo->prepare('UPDATE "DriveBlobs" SET "state" = \'RELEASED\' WHERE "id" = (SELECT "version"."driveBlobId" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?)')
            ->execute([$driveNodeId]);
        $pdo->prepare('UPDATE "DriveNodes" SET "currentVersionId" = "latestVersionId" WHERE "id" = ?')->execute([$driveNodeId]);
    }

    /** The state of the blob of a file's newest version and the version's id (`<state>@<version id>`) */
    public function findNewestVersionState(int $driveNodeId): string
    {
        $statement = $this->openDatabaseConnection()->prepare('SELECT "blob"."state", "version"."id" FROM "DriveNodes" "node" JOIN "DriveFileVersions" "version" ON "version"."id" = "node"."latestVersionId" JOIN "DriveBlobs" "blob" ON "blob"."id" = "version"."driveBlobId" WHERE "node"."id" = ?');
        $statement->execute([$driveNodeId]);
        $row = $statement->fetch(\PDO::FETCH_NUM);
        return $row !== false ? $row[0] . '@' . $row[1] : '';
    }

    /** Empties every table of the client test database once per process (the schema stays) */
    protected function truncateTables(): void
    {
        $pdo = $this->openDatabaseConnection();
        $tableNames = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(\PDO::FETCH_COLUMN);
        if ($tableNames !== []) {
            $pdo->exec('TRUNCATE TABLE ' . implode(', ', array_map(static fn(string $tableName): string => '"' . $tableName . '"', $tableNames)) . ' RESTART IDENTITY CASCADE');
        }
    }

    /** @param array<string, string> $environment */
    protected function startProcess(int $port, array $environment): void
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' . $port, __DIR__ . '/server-router.php'];
        $probe = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.5);
        if (is_resource($probe)) {
            fclose($probe);
            throw new RuntimeException('Port ' . $port . ' is in use (a drive test server left running?); set DDD_CLOUDDRIVE_CLIENT_TEST_PORT.');
        }
        $this->process = proc_open($command, [1 => ['file', $this->logPath, 'a'], 2 => ['file', $this->logPath, 'a']], $pipes, $this->serverPath . '/app/public', $environment);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Could not start the drive server.');
        }
        register_shutdown_function(fn() => $this->stop());
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
            $answer = @file_get_contents($this->baseUrl . '/healthz', false, $context);
            if ($answer !== false && str_contains((string)($http_response_header[0] ?? ''), '200')) {
                return;
            }
            usleep(200_000);
        }
        throw new RuntimeException('The drive server did not come up; log: ' . $this->logPath);
    }

    public function getDatabaseName(): string
    {
        return self::DATABASE_NAME . '_' . parse_url($this->baseUrl, PHP_URL_PORT);
    }

    /** Creates the run's database when it does not exist yet */
    protected function ensureDatabase(): void
    {
        $postgresPort = (string)(getenv('DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT') ?: '5436');
        $pdo = new \PDO('pgsql:host=127.0.0.1;port=' . $postgresPort . ';dbname=postgres', 'postgres', self::DATABASE_PASSWORD);
        $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $statement->execute([$this->getDatabaseName()]);
        if ($statement->fetchColumn() === false) {
            $pdo->exec('CREATE DATABASE "' . $this->getDatabaseName() . '"');
        }
    }

    protected function findNewestServerSourceTime(): int
    {
        $newestTime = 0;
        foreach (['src', 'config', 'app/config', 'vendor/composer'] as $directory) {
            if (!is_dir($this->serverPath . '/' . $directory)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->serverPath . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $fileInfo) {
                $newestTime = max($newestTime, (int)$fileInfo->getMTime());
            }
        }
        return $newestTime;
    }

    protected function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $fileInfo) {
            $fileInfo->isDir() ? @rmdir($fileInfo->getPathname()) : @unlink($fileInfo->getPathname());
        }
        @rmdir($directory);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            $processId = (int)(proc_get_status($this->process)['pid'] ?? 0);
            if ($processId > 0 && function_exists('posix_kill')) {
                posix_kill($processId, SIGTERM);
            }
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    /** @return array<string, mixed> the client's `CloudDrive.settings.service` for this server */
    public function buildClientSettings(bool $isReadOnly = false): array
    {
        return [
            'url' => $this->baseUrl,
            'credential' => $isReadOnly ? $this->readOnlyCredential : $this->credential,
            'hostId' => self::HOST_ID,
            'contextKeyId' => self::KEY_ID,
            'contextSigningKey' => base64_encode($this->signingSecretKey),
            'timeoutSeconds' => 30,
            'maxAttempts' => 3, 'transientRefusalWaitSeconds' => 0,
            'retryBaseDelayMilliseconds' => 50,
            // the whole suite is one process and sends far more than a production minute's budget (600) of calls
            'requestBudgetPerMinute' => 0,
        ];
    }
}
