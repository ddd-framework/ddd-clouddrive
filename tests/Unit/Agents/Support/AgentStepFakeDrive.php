<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Agents\Support;

use DDD\Domain\CloudDrive\Services\Remote\DriveServiceClient;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A small drive answered in memory for the call count of an agent step: the agent space's own drive (space 70, key
 * `agentSpace:7`) with `reports/plan.md` and `notes.txt`, one library space (80) with `guide.md`. Answers the routes
 * the agent's drive tools use (K1/K2, B2, B4, C1 with a folder or with node ids, C6, C7, C16, D4, D5, F7, the working
 * copy by key and its entries) and records every request as `<METHOD> <route template>`. Install it in setUp,
 * {@see uninstall()} it in tearDown.
 */
class AgentStepFakeDrive
{
    public const int OWN_SPACE_ID = 70;
    public const int LIBRARY_SPACE_ID = 80;
    public const int AGENT_SPACE_ID = 7;

    /** @var string[] `<METHOD> <route template>` of every request, in order */
    public array $routes = [];

    /** @var array<int, array<string, mixed>> The nodes by id */
    public array $nodesById = [];

    public function __construct()
    {
        $this->nodesById = [
            700 => ['id' => 700, 'driveSpaceId' => 70, 'parentNodeId' => null, 'nodeType' => 'FOLDER', 'name' => '', 'childCount' => 2, 'path' => ''],
            701 => ['id' => 701, 'driveSpaceId' => 70, 'parentNodeId' => 700, 'nodeType' => 'FOLDER', 'name' => 'reports', 'childCount' => 1, 'path' => 'reports'],
            702 => ['id' => 702, 'driveSpaceId' => 70, 'parentNodeId' => 701, 'nodeType' => 'FILE', 'name' => 'plan.md', 'contentType' => 'text/markdown', 'sizeBytes' => 12, 'currentVersionId' => 9002, 'latestVersionId' => 9002, 'versionNumber' => 1, 'path' => 'reports/plan.md'],
            703 => ['id' => 703, 'driveSpaceId' => 70, 'parentNodeId' => 700, 'nodeType' => 'FILE', 'name' => 'notes.txt', 'contentType' => 'text/plain', 'sizeBytes' => 10, 'currentVersionId' => 9003, 'latestVersionId' => 9003, 'versionNumber' => 1, 'path' => 'notes.txt'],
            800 => ['id' => 800, 'driveSpaceId' => 80, 'parentNodeId' => null, 'nodeType' => 'FOLDER', 'name' => '', 'childCount' => 1, 'path' => ''],
            801 => ['id' => 801, 'driveSpaceId' => 80, 'parentNodeId' => 800, 'nodeType' => 'FILE', 'name' => 'guide.md', 'contentType' => 'text/markdown', 'sizeBytes' => 20, 'currentVersionId' => 9801, 'latestVersionId' => 9801, 'versionNumber' => 1, 'path' => 'guide.md'],
        ];
    }

    public function install(): void
    {
        $signingKeyPair = sodium_crypto_sign_keypair();
        $driveServiceClient = static::getDriveServiceClient();
        $driveServiceClient->setSettings([
            'url' => 'http://drive.test',
            'credential' => 'test-credential',
            'hostId' => 'unit-test',
            'contextKeyId' => 'unit-key',
            'contextSigningKey' => base64_encode(sodium_crypto_sign_secretkey($signingKeyPair)),
            'maxAttempts' => 1, 'transientRefusalWaitSeconds' => 0,
            'timeoutSeconds' => 5,
        ]);
        $driveServiceClient->setHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $urlParts = parse_url($url);
            $path = (string)($urlParts['path'] ?? '');
            parse_str((string)($urlParts['query'] ?? ''), $query);
            $body = json_decode(RecordingDriveService::readBody($options['body'] ?? ''), true);
            $this->routes[] = DriveServiceClient::buildRouteTemplate($method, $path);
            [$status, $answer] = $this->answer($method, $path, $query, is_array($body) ? $body : []);
            if (is_string($answer)) {
                return new MockResponse($answer, ['http_code' => $status, 'response_headers' => ['content-type' => 'application/octet-stream']]);
            }
            return new MockResponse((string)json_encode($answer), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        }));
    }

    public function uninstall(): void
    {
        static::getDriveServiceClient()->setHttpClient(null);
        static::getDriveServiceClient()->setSettings([]);
    }

    /** Forgets the recorded routes (the next step counts from zero) */
    public function resetRoutes(): void
    {
        $this->routes = [];
    }

    /** @return array<string, int> the recorded routes with their counts, the most frequent first */
    public function countRoutes(): array
    {
        $countsByRoute = array_count_values($this->routes);
        arsort($countsByRoute);
        return $countsByRoute;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array{0: int, 1: mixed}
     */
    protected function answer(string $method, string $path, array $query, array $body): array
    {
        $apiPath = str_starts_with($path, DriveServiceClient::API_PREFIX) ? substr($path, strlen(DriveServiceClient::API_PREFIX)) : $path;
        if (preg_match('#^/system/spaces/keys/(.+)$#', $apiPath, $matches) === 1) {
            return rawurldecode($matches[1]) === 'agentSpace:' . self::AGENT_SPACE_ID ? [200, ['driveSpace' => $this->buildSpace(self::OWN_SPACE_ID)]] : [404, ['error' => 'no space', 'reasonCode' => 'NOT_FOUND']];
        }
        if ($apiPath === '/spaces/query') {
            $driveSpaceIds = array_map('intval', (array)($body['driveSpaceIds'] ?? [self::LIBRARY_SPACE_ID]));
            return [200, [
                'driveSpaces' => ['elements' => array_map($this->buildSpace(...), $driveSpaceIds)],
                'items' => ['elements' => array_map(static fn(int $driveSpaceId): array => ['id' => $driveSpaceId, 'canWrite' => $driveSpaceId === self::OWN_SPACE_ID], $driveSpaceIds)],
            ]];
        }
        if (preg_match('#^/spaces/(\d+)$#', $apiPath, $matches) === 1) {
            return [200, ['driveSpace' => $this->buildSpace((int)$matches[1]), 'item' => ['id' => (int)$matches[1], 'canWrite' => (int)$matches[1] === self::OWN_SPACE_ID, 'canManage' => false]]];
        }
        if (preg_match('#^/spaces/(\d+)/resolve$#', $apiPath, $matches) === 1) {
            $node = $this->findNodeByPath((int)$matches[1], trim((string)($query['path'] ?? ''), '/'));
            return $node === null
                ? [404, ['error' => 'not found', 'reasonCode' => 'LOCATION_NOT_FOUND']]
                : [200, ['driveSpaceId' => (int)$matches[1], 'item' => $this->buildItem($node), 'path' => $node['path']]];
        }
        if (preg_match('#^/nodes/(\d+)$#', $apiPath, $matches) === 1 && $method === 'GET') {
            $node = $this->nodesById[(int)$matches[1]] ?? null;
            return $node === null ? [404, ['error' => 'not found']] : [200, ['driveNode' => $this->buildNode($node), 'item' => $this->buildItem($node), 'path' => $node['path'], 'ancestors' => ['elements' => []], 'driveFileVersions' => ['elements' => []]]];
        }
        if (preg_match('#^/nodes/(\d+)/bytes$#', $apiPath, $matches) === 1) {
            return [200, 'content of ' . $matches[1]];
        }
        if (preg_match('#^/spaces/(\d+)/children$#', $apiPath, $matches) === 1) {
            $nodeIds = array_map('intval', (array)($query['driveNodeIds'] ?? []));
            $folderNodeId = (int)($query['folderNodeId'] ?? 0);
            $nodes = array_values(array_filter($this->nodesById, static fn(array $node): bool => (int)$node['driveSpaceId'] === (int)$matches[1]
                && ($nodeIds !== [] ? in_array((int)$node['id'], $nodeIds, true) : (int)($node['parentNodeId'] ?? 0) === $folderNodeId)));
            return [200, ['driveNodes' => ['elements' => array_map($this->buildNode(...), $nodes)], 'items' => ['elements' => array_map($this->buildItem(...), $nodes)]]];
        }
        if ($apiPath === '/cards') {
            $cards = [];
            foreach ((array)($body['references'] ?? []) as $reference) {
                $node = $this->nodesById[(int)substr((string)$reference, strlen('drive/'))] ?? null;
                if ($node !== null) {
                    $cards[] = ['reference' => $reference, 'driveNodeId' => $node['id'], 'driveSpaceId' => $node['driveSpaceId'], 'path' => $node['path'], 'name' => $node['name'], 'isFolder' => $node['nodeType'] === 'FOLDER'];
                }
            }
            return [200, ['cards' => ['elements' => $cards]]];
        }
        if ($apiPath === '/versions/query') {
            return [200, ['items' => []]];
        }
        if (preg_match('#^/spaces/(\d+)/(workingCopies/.+|newestWorkingCopy)$#', $apiPath, $matches) === 1) {
            return [200, ['driveWorkingCopy' => ['id' => 55, 'driveSpaceId' => (int)$matches[1], 'workingCopyKey' => 'conversation-1']]];
        }
        if (preg_match('#^/workingCopies/(\d+)/entries$#', $apiPath) === 1) {
            return [200, ['entries' => ['elements' => []]]];
        }
        if (preg_match('#^/spaces/(\d+)/copies$#', $apiPath, $matches) === 1) {
            $copiedNode = ['id' => 704, 'driveSpaceId' => (int)$matches[1], 'parentNodeId' => 701, 'nodeType' => 'FILE', 'name' => 'guide.md', 'contentType' => 'text/markdown', 'sizeBytes' => 20, 'currentVersionId' => 9004, 'latestVersionId' => 9004, 'versionNumber' => 1, 'path' => 'reports/guide.md'];
            $this->nodesById[704] = $copiedNode;
            return [200, ['driveNode' => $this->buildNode($copiedNode), 'isConflict' => false]];
        }
        if (preg_match('#^/spaces/(\d+)/folderPaths$#', $apiPath) === 1) {
            return [200, ['driveNode' => $this->buildNode($this->nodesById[701])]];
        }
        return [404, ['error' => 'unexpected ' . $method . ' ' . $apiPath, 'reasonCode' => 'UNEXPECTED']];
    }

    /** @return array<string, mixed> */
    protected function buildSpace(int $driveSpaceId): array
    {
        return [
            'id' => $driveSpaceId,
            'spaceKey' => $driveSpaceId === self::OWN_SPACE_ID ? 'agentSpace:' . self::AGENT_SPACE_ID : null,
            'spaceKind' => $driveSpaceId === self::OWN_SPACE_ID ? 'agentSpace' : 'library',
            'audience' => 'INTERNAL',
            'title' => $driveSpaceId === self::OWN_SPACE_ID ? 'Own drive' : 'Library',
            'rootNodeId' => $driveSpaceId === self::OWN_SPACE_ID ? 700 : 800,
            'fileCount' => 2,
        ];
    }

    /** @return array<string, mixed>|null */
    protected function findNodeByPath(int $driveSpaceId, string $path): ?array
    {
        foreach ($this->nodesById as $node) {
            if ((int)$node['driveSpaceId'] === $driveSpaceId && $node['path'] === $path) {
                return $node;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function buildNode(array $node): array
    {
        $serializedNode = $node;
        unset($serializedNode['path']);
        return $serializedNode;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    protected function buildItem(array $node): array
    {
        return ['id' => $node['id'], 'driveSpaceId' => $node['driveSpaceId'], 'parentNodeId' => $node['parentNodeId'], 'name' => $node['name'], 'nodeType' => $node['nodeType']];
    }

    public static function getDriveServiceClient(): DriveServiceClient
    {
        /** @var DriveServiceClient $driveServiceClient */
        $driveServiceClient = DDDService::instance()->getService(DriveServiceClient::class);
        return $driveServiceClient;
    }
}
