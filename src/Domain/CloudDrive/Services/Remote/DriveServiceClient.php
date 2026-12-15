<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Remote\DrivePreparedRequest;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCall;
use DDD\Domain\CloudDrive\Entities\Remote\DriveServiceCalls;
use DDD\Domain\CloudDrive\Entities\Remote\DriveRouteCallCount;
use DDD\Domain\CloudDrive\Entities\Remote\DriveRouteCallCounts;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\ScopeBoundServiceStateInterface;
use DDD\Domain\CloudDrive\Exceptions\DriveLocationNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceForbiddenException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceProtocolException;
use DDD\Domain\CloudDrive\Exceptions\DriveServiceUnavailableException;
use DDD\Domain\CloudDrive\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem;
use DDD\Domain\CloudDrive\Services\DriveCallContextsService;
use DDD\Infrastructure\Exceptions\Exception;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use DDD\Symfony\Messenger\WorkerStateResetterInterface;
use Psr\Log\LogLevel;
use stdClass;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The host's HTTP client of the drive service (API: docs/api.md of mgamadeus/ddd-clouddrive-server): every call carries the service credential
 * (`Authorization: Bearer`) and a call context signed for exactly this call (`X-Drive-Context`, or `X-Drive-Context-Id`
 * after a registration when the header line reaches 6 KiB); mutating calls carry an operation key that stays the same
 * across the retries of one logical call. Errors come back as the client's exceptions of the same status
 * (`DriveService*Exception` with `reasonCode`; a 404 of a location walk as {@see DriveLocationNotFoundException}).
 *
 * Bytes: {@see self::requestBytes()} reads a bounded body (D4, K12), {@see self::openByteStream()} opens a streamed
 * answer for the host's download path, {@see self::sendBytes()} streams an upload to a byte route with the token of
 * the reservation (`X-Drive-Token`). These three are the only places the host moves bytes to or from the service.
 *
 * Configuration: the secrets and platform values (URL, API key, context key id and private key, the runner's URL, a
 * client certificate for a gateway in front of the service) come from the environment variables named in
 * {@see self::ENVIRONMENT_VARIABLES} only; the settings (host id, timeouts, retries, extra headers) from
 * `CloudDrive.settings` › `service` only. {@see self::setSettings()} replaces both (tests, a second service).
 *
 * Read memo: a read of the routes of {@see self::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE} (spaces, a space key, a node, a
 * path) is answered from the process for a few seconds when the same call was made under the same tenant (URL and
 * credential), database scope and call context (principal, audience, grants: the claims), so the repeated lookups of
 * one agent step cost one call. Working copies are never kept ({@see self::NEVER_MEMOIZED_ROUTE_PREFIXES}: the sandbox
 * runner changes them directly). Every call that may change something (any write, a POST that is no query) empties it,
 * and so do a new worker job, a new request of a long-running runtime (`kernel.reset`), a switch of the database scope
 * and ddd-agents' step start and fork join ({@see self::forgetReadMemo()}); `readMemoEnabled` false switches it
 * off, `readMemoSecondsByRoute` changes or removes (0) a route's seconds. {@see self::findCallCountsOfProcess()}
 * counts the calls sent and the reads it answered, by route.
 *
 * URLs: the service answers paths relative to itself; {@see self::buildRunnerUrl()} puts `runnerBaseUrl` (default: the
 * service URL) before the paths handed to the sandbox runner; a URL sent back (absolute of either base, or a path) is
 * resolved to the service path again ({@see self::resolveServicePath()}), so a base URL with a path is added once.
 * No exception, issue-log entry or outbox error carries a URL or a query ({@see self::removeUrlsFromMessage()}): token
 * URLs hold their token in the query.
 */
class DriveServiceClient extends Service implements ScopeBoundServiceStateInterface, WorkerStateResetterInterface, ResetInterface
{
    public const string HEADER_CONTEXT = 'X-Drive-Context';
    public const string HEADER_CONTEXT_ID = 'X-Drive-Context-Id';
    public const string HEADER_OPERATION_KEY = 'X-Drive-Operation-Key';
    public const string HEADER_REPLAYED = 'X-Drive-Operation-Replayed';
    public const string HEADER_TOKEN = 'X-Drive-Token';
    public const string HEADER_RELEASE = 'X-App-Release';
    /** @var string The refusal of the web gateway's admission (`429`, `503`) beside a 403; nginx maps it to that status */
    public const string HEADER_REFUSAL = 'X-Drive-Refusal';

    /**
     * @var string The class of a call for the service's web gateway (ddd-clouddrive-server 3.3.0+): `interactive` from a
     *     web request (a person waits), `background` from a worker or command; each class keeps a reserve of the
     *     service's slots the other class cannot take ({@see self::findCallClass()})
     */
    public const string HEADER_CALL_CLASS = 'X-Drive-Call-Class';

    public const string CALL_CLASS_INTERACTIVE = 'interactive';

    public const string CALL_CLASS_BACKGROUND = 'background';

    /**
     * @var string The class of a preview delivery (a THUMBNAIL, TILE or PREVIEW, a thumbnail read): sent by the host's
     *     content route for such a token ({@see \DDD\Domain\CloudDrive\Services\DriveContentStreamsService::findCallClassOfToken()});
     *     a drive server that knows the class keeps slots for it, an older one takes it as `interactive`
     */
    public const string CALL_CLASS_PREVIEW = 'preview';

    public const string API_PREFIX = '/api/drive';
    public const string CONTENT_PREFIX = '/drive-content';

    /** @var int A context whose header line reaches this many bytes is registered first (A1) */
    public const int CONTEXT_REGISTRATION_THRESHOLD_BYTES = 6144;

    /** @var string Pass as operation key: the client makes one, stable across the retries of this call */
    public const string OPERATION_KEY_AUTO = '*';

    /**
     * @var int[] Statuses a retryable call (GET, HEAD, a call with an operation key, a PUT of a body in memory) is sent
     *     again on: the web gateway refused it before reading the body (429 over a limit or no free slot, 408 a body
     *     too slow) or the service is unavailable (502, 503, 504). None of them changed anything on the service. A
     *     refusal of the gateway itself ({@see self::isGatewayRefusalAnswer()}) is sent again on every call whose body
     *     can be sent again, a POST without operation key included. A 503
     *     `TENANT_UNAVAILABLE` of a multi-tenant service is the exception: never sent again inside the call
     *     ({@see self::isRetriedWithinTheCall()}).
     */
    public const array RETRYABLE_STATUS_CODES = [408, 429, 502, 503, 504];

    /**
     * @var int The status of a first attempt of {@see requestJsonSideBySide()} after which the remaining calls go one at
     * a time: a drive server older than its folder lock answers a deadlock of writes into one folder with a 500
     */
    public const int SIDE_BY_SIDE_DEGRADE_STATUS_CODE = 500;

    /** @var int The longest wait before a retry, also for a longer `Retry-After` */
    public const int MAX_RETRY_DELAY_MILLISECONDS = 10000;

    /**
     * @var int[] Statuses of a refusal that is sent again past `maxAttempts`, while the wait budget lasts
     *     ({@see self::getTransientRefusalWaitBudgetMilliseconds()}): 429 (over a limit, no free slot), 502, 503 (not
     *     `TENANT_UNAVAILABLE`), 504 — the service is busy or restarting, the call itself is fine
     */
    public const array WAIT_BUDGET_STATUS_CODES = [429, 502, 503, 504];

    /** @var string The `reasonCode` of the web gateway's 429 (over a limit or no free slot) */
    public const string REASON_TOO_MANY_REQUESTS = 'TOO_MANY_REQUESTS';

    /** @var string `X-Drive-Refusal` of a 429 for a tenant whose requests of this minute are used up (server 3.4+) */
    public const string REFUSAL_REQUEST_RATE = 'rate';

    /** @var string `X-Drive-Refusal` of a 429 for no free slot (server 3.4+) */
    public const string REFUSAL_NO_SLOT = 'slots';

    /** @var int The drive calls one process may send per minute (`requestBudgetPerMinute`; 0 = no budget) */
    public const int DEFAULT_REQUEST_BUDGET_PER_MINUTE = 600;

    /** @var int The routes a refusal of the request budget names (the most frequent first) */
    public const int MAX_ROUTES_IN_BUDGET_MESSAGE = 4;

    /** @var string The `reasonCode` of the web gateway's 503 (its admission is not available) */
    public const string REASON_GATEWAY_UNAVAILABLE = 'GATEWAY_UNAVAILABLE';

    /** @var int The wait budget of a refusal in a worker or command (`transientRefusalWaitSeconds`) */
    public const int DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS = 20;

    /** @var int The wait budget of a refusal in a web request (`transientRefusalWaitSecondsInWebRequest`): a person waits */
    public const int DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST = 2;

    /** @var int The `Retry-After` a transient refusal carries when the service sent none (`transientRefusalRetryAfterSeconds`) */
    public const int DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS = 5;

    /**
     * @var string[] Value of {@see self::getSetting()} → the environment variable it is read from (a secret or a
     *     platform value: never read from the config file)
     */
    public const array ENVIRONMENT_VARIABLES = [
        'url' => 'CLOUDDRIVE_SERVER_URL',
        'credential' => 'CLOUDDRIVE_SERVER_API_KEY',
        'contextKeyId' => 'CLOUDDRIVE_CONTEXT_KEY_ID',
        'contextSigningKey' => 'CLOUDDRIVE_CONTEXT_PRIVATE_KEY',
        'runnerBaseUrl' => 'CLOUDDRIVE_RUNNER_URL',
        'clientCertificatePath' => 'CLOUDDRIVE_SERVER_CLIENT_CERT_FILE',
        'clientKeyPath' => 'CLOUDDRIVE_SERVER_CLIENT_KEY_FILE',
    ];

    /**
     * @var array<string, int> Seconds a read of the route is answered from the read memo (route template as
     *     {@see self::buildRouteTemplate()} builds it → seconds): what an agent step reads again and again and what does
     *     not change within a step. Spaces and a space key longer; a node and a path only a moment, so a change another
     *     party makes is seen at the next step. `readMemoSecondsByRoute` overrides a route.
     */
    public const array DEFAULT_READ_MEMO_SECONDS_BY_ROUTE = [
        'GET /spaces/{id}' => 10,
        'POST /spaces/query' => 10,
        'GET /system/spaces/keys/{key}' => 10,
        'GET /nodes/{id}' => 3,
        'GET /spaces/{id}/resolve' => 3,
    ];

    /**
     * @var string[] Paths (of the route template, after the method) the read memo never keeps, whatever
     *     `readMemoSecondsByRoute` says: working copies, which the sandbox runner changes directly against the service
     */
    public const array NEVER_MEMOIZED_ROUTE_PREFIXES = ['/spaces/{id}/workingCopies', '/spaces/{id}/newestWorkingCopy', '/workingCopies/'];

    /** @var string[] Routes whose not-found answer (404) the read memo keeps as well: a space key that has no space yet */
    public const array READ_MEMO_NOT_FOUND_ROUTES = ['GET /system/spaces/keys/{key}'];

    /** @var string[] POST routes that only read: they leave the read memo as it is */
    public const array READ_ONLY_POST_ROUTES = [
        'POST /spaces/query',
        'POST /versions/query',
        'POST /cards',
        'POST /system/spaces/query',
        'POST /system/nodes/query',
    ];

    /**
     * @var string The find-or-create of a working copy by key (I1): it empties the read memo only when it created a
     *     working copy, i.e. answered one this process has not seen ({@see self::forgetReadMemoAfterWorkingCopyCreation()})
     */
    public const string WORKING_COPY_ENSURE_ROUTE = 'PUT /spaces/{id}/workingCopies/{key}';

    /** @var int The most working copies the client remembers as seen; past it the oldest go */
    public const int MAX_SEEN_WORKING_COPIES = 500;

    /** @var int The most answers the read memo keeps; past it the oldest go */
    public const int MAX_READ_MEMO_ENTRIES = 500;

    /** @var string The service's own namespace of derived entities; its `objectType` values name the client's classes here */
    public const string SERVER_ENTITY_NAMESPACE = 'DDD\\Domain\\CloudDrive\\Entities\\Server\\';
    public const string CLIENT_ENTITY_NAMESPACE = 'DDD\\Domain\\CloudDrive\\Entities\\';

    /** @var int The fields of a 400's `validationErrors` named in the exception's message */
    public const int MAX_VALIDATION_ERRORS_IN_MESSAGE = 5;

    protected ?HttpClientInterface $httpClient = null;

    protected ?DriveCallContextSigner $driveCallContextSigner = null;

    /** @var array<string, mixed>|null */
    protected ?array $settings = null;

    /** @var bool True while {@see self::$settings} came from {@see self::setSettings()}: the environment is not read */
    protected bool $settingsAreReplaced = false;

    /** @var int The minute ({@see time()} / 60) {@see self::$requestCountsByRoute} counts */
    protected int $requestBudgetMinute = 0;

    /** @var array<string, int> The calls of this process in the current minute, by route template (`GET /nodes/{id}`) */
    protected array $requestCountsByRoute = [];

    /**
     * @var DriveRequestCeiling[] The open ceilings of {@see self::runWithRequestCeiling()}, innermost last (an
     *     implementation detail, never serialised)
     */
    protected array $requestCeilings = [];

    /**
     * @var DriveServiceReadMemoEntry[] The read memo: kept answers by key (tenant, database scope, call context claims,
     *     method, path, query, body; {@see self::buildReadMemoKey()}); an implementation detail, never serialised
     */
    protected array $readMemoEntriesByKey = [];

    /** @var array<string, int> The attempts this process sent, by route template (never reset: a caller takes differences) */
    protected array $sentRequestCountsByRoute = [];

    /**
     * @var array<string, true> The working copies the find-or-create answered in this process, by tenant, scope and id
     *     ({@see self::forgetReadMemoAfterWorkingCopyCreation()})
     */
    protected array $seenWorkingCopyKeys = [];

    /** @var array<string, int> The reads the read memo answered in this process, by route template (never reset) */
    protected array $readMemoHitCountsByRoute = [];

    /** @var array<string, bool> The not-configured messages already written to the issues log in this process (a handful of fixed sentences) */
    protected static array $loggedNotConfiguredMessages = [];

    /**
     * One JSON call. `$path` is below `/api/drive` (or a full `/api/drive/…`, `/drive-content/…` path); `$query`
     * values that are arrays go as repeated `name[]`; `$body` is JSON-encoded; `$operationKey` a key of the caller or
     * {@see self::OPERATION_KEY_AUTO}; `$driveCallContext` null = the current context
     * ({@see DriveCallContextsService::buildCurrentCallContext()}).
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @throws Exception the client's exception of the service's status
     */
    public function requestJson(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        ?string $operationKey = null,
        ?DriveCallContext $driveCallContext = null,
        array $headers = []
    ): DriveServiceResponse {
        $content = $body === null ? null : (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $readMemoSeconds = $headers === [] && $operationKey === null
            ? $this->findReadMemoSeconds($method, $path)
            : 0;
        if ($readMemoSeconds <= 0) {
            $response = $this->send($method, $path, $query, $content, ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $headers, $operationKey, $driveCallContext);
            $driveServiceResponse = $this->buildJsonResponse($response);
            $this->forgetReadMemoAfterWorkingCopyCreation($method, $path, $driveServiceResponse);
            return $driveServiceResponse;
        }
        // the context is part of the key: an answer is never reused for another principal, audience or grant
        $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
        $routeTemplate = static::buildRouteTemplate($method, $this->resolveServicePath($path));
        $readMemoKey = $this->buildReadMemoKey($method, $path, $query, $content, $driveCallContext);
        $memoizedResponse = $this->findMemoizedResponse($readMemoKey);
        if ($memoizedResponse !== null) {
            return $memoizedResponse;
        }
        try {
            $response = $this->send($method, $path, $query, $content, ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $operationKey, $driveCallContext);
        } catch (DriveServiceNotFoundException $notFoundException) {
            if (in_array($routeTemplate, static::READ_MEMO_NOT_FOUND_ROUTES, true) && $notFoundException::class === DriveServiceNotFoundException::class) {
                // the fact, not the object: every hit throws a fresh exception for its own caller
                $this->keepReadMemoEntry($readMemoKey, DriveServiceReadMemoEntry::forNotFoundAnswer($routeTemplate, microtime(true) + $readMemoSeconds, $notFoundException));
            }
            throw $notFoundException;
        }
        $rawBody = $response->getContent(false);
        $driveServiceResponse = $this->buildJsonResponseOfRawBody($response->getStatusCode(), $response->getHeaders(false), $rawBody);
        $this->keepReadMemoEntry($readMemoKey, new DriveServiceReadMemoEntry($routeTemplate, microtime(true) + $readMemoSeconds, $response->getStatusCode(), $response->getHeaders(false), $rawBody));
        return $driveServiceResponse;
    }

    /**
     * The seconds a read of this call is kept in the read memo; 0 = never (a write, a route not listed, the memo off).
     * The routes and seconds of {@see self::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE}, changed by `readMemoSecondsByRoute`
     * (route template → seconds, 0 removes a route); `readMemoEnabled` false: never.
     */
    public function findReadMemoSeconds(string $method, string $path): int
    {
        if (!(bool)$this->getSetting('readMemoEnabled', true)) {
            return 0;
        }
        $routeTemplate = static::buildRouteTemplate($method, $this->resolveServicePath($path));
        $routePath = (string)substr($routeTemplate, (int)strpos($routeTemplate, ' ') + 1);
        foreach (static::NEVER_MEMOIZED_ROUTE_PREFIXES as $neverMemoizedRoutePrefix) {
            if (str_starts_with($routePath, $neverMemoizedRoutePrefix)) {
                return 0;
            }
        }
        $configuredSecondsByRoute = $this->getSetting('readMemoSecondsByRoute', []);
        $readMemoSecondsByRoute = (is_array($configuredSecondsByRoute) ? $configuredSecondsByRoute : []) + static::DEFAULT_READ_MEMO_SECONDS_BY_ROUTE;
        return max(0, (int)($readMemoSecondsByRoute[$routeTemplate] ?? 0));
    }

    /**
     * The key of a read in the memo: the tenant (service URL and credential, hashed), the database scope of the process,
     * the call context's claims (principal, audience, on-behalf, grants), method, service path, query and body. Two
     * calls share an answer only when all of them are the same.
     *
     * @param array<string, mixed> $query
     */
    protected function buildReadMemoKey(string $method, string $path, array $query, ?string $content, DriveCallContext $driveCallContext): string
    {
        ksort($query);
        return hash('sha256', (string)json_encode([
            hash('sha256', (string)$this->getSetting('url', '') . "\n" . (string)$this->getSetting('credential', '')),
            EntityManagerFactory::getActiveScopeMemoIdentity() ?? EntityManagerFactory::getActiveScope() ?? '',
            $driveCallContext->toClaims(),
            strtoupper($method),
            $this->resolveServicePath($path),
            $query,
            $content,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The kept answer of a read, decoded fresh; null when none is kept or it expired. A kept not-found is thrown again.
     *
     * @throws DriveServiceNotFoundException
     */
    protected function findMemoizedResponse(string $readMemoKey): ?DriveServiceResponse
    {
        $readMemoEntry = $this->readMemoEntriesByKey[$readMemoKey] ?? null;
        if ($readMemoEntry === null) {
            return null;
        }
        if ($readMemoEntry->isExpired()) {
            unset($this->readMemoEntriesByKey[$readMemoKey]);
            return null;
        }
        $this->readMemoHitCountsByRoute[$readMemoEntry->routeTemplate] = ($this->readMemoHitCountsByRoute[$readMemoEntry->routeTemplate] ?? 0) + 1;
        if ($readMemoEntry->isNotFoundAnswer()) {
            $notFoundException = DriveServiceNotFoundException::fromServiceAnswer($readMemoEntry->statusCode, $readMemoEntry->notFoundMessage, $readMemoEntry->notFoundReasonCode);
            $notFoundException->serviceRelease = $readMemoEntry->notFoundServiceRelease;
            $notFoundException->epoch = $readMemoEntry->notFoundEpoch;
            static::applyAnswerAudience($notFoundException, $this->mayExposeServiceInternals());
            throw $notFoundException;
        }
        return $this->buildJsonResponseOfRawBody($readMemoEntry->statusCode, $readMemoEntry->headers, $readMemoEntry->rawBody);
    }

    protected function keepReadMemoEntry(string $readMemoKey, DriveServiceReadMemoEntry $driveServiceReadMemoEntry): void
    {
        unset($this->readMemoEntriesByKey[$readMemoKey]);
        $this->readMemoEntriesByKey[$readMemoKey] = $driveServiceReadMemoEntry;
        if (count($this->readMemoEntriesByKey) > static::MAX_READ_MEMO_ENTRIES) {
            array_shift($this->readMemoEntriesByKey);
        }
    }

    /**
     * Empties the read memo before a call that may change something on the service: every method but GET and HEAD,
     * except the POST routes that only read ({@see self::READ_ONLY_POST_ROUTES})
     */
    protected function forgetReadMemoBeforeWrite(string $method, string $servicePath): void
    {
        if ($this->readMemoEntriesByKey === [] || in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return;
        }
        $routeTemplate = static::buildRouteTemplate($method, $servicePath);
        // the find-or-create of a working copy decides after its answer whether it created one
        if (in_array($routeTemplate, static::READ_ONLY_POST_ROUTES, true) || $routeTemplate === static::WORKING_COPY_ENSURE_ROUTE) {
            return;
        }
        $this->forgetReadMemo();
    }

    /**
     * Empties the read memo: a write of another party the host knows of, ddd-agents' step start and the join of forked
     * tool calls ({@see \DDD\Domain\CloudDrive\Services\AI\ReadCaches\CloudDriveProcessReadCachesInvalidatorService}), a test
     */
    public function forgetReadMemo(): void
    {
        $this->readMemoEntriesByKey = [];
    }

    /**
     * After the find-or-create of a working copy by key ({@see self::WORKING_COPY_ENSURE_ROUTE}): a working copy this
     * process has not seen before was created (or the runner closed the old one and a new one took its place), so the
     * read memo is emptied; the one it found again changes nothing. A working copy without an id in the answer counts
     * as created.
     */
    protected function forgetReadMemoAfterWorkingCopyCreation(string $method, string $path, DriveServiceResponse $driveServiceResponse): void
    {
        if (static::buildRouteTemplate($method, $this->resolveServicePath($path)) !== static::WORKING_COPY_ENSURE_ROUTE) {
            return;
        }
        $driveWorkingCopy = $driveServiceResponse->data instanceof \stdClass ? ($driveServiceResponse->data->driveWorkingCopy ?? null) : null;
        $driveWorkingCopyId = is_object($driveWorkingCopy) && isset($driveWorkingCopy->id) ? (int)$driveWorkingCopy->id : 0;
        $seenWorkingCopyKey = hash('sha256', (string)$this->getSetting('url', '') . "\n" . (string)$this->getSetting('credential', '')) . '|' . (EntityManagerFactory::getActiveScopeMemoIdentity() ?? EntityManagerFactory::getActiveScope() ?? '') . '|' . $driveWorkingCopyId;
        if ($driveWorkingCopyId > 0 && isset($this->seenWorkingCopyKeys[$seenWorkingCopyKey])) {
            return;
        }
        $this->forgetReadMemo();
        if ($driveWorkingCopyId > 0) {
            $this->seenWorkingCopyKeys[$seenWorkingCopyKey] = true;
            if (count($this->seenWorkingCopyKeys) > static::MAX_SEEN_WORKING_COPIES) {
                array_shift($this->seenWorkingCopyKeys);
            }
        }
    }

    /** A switch of the database scope: no answer of the previous scope's tenant is kept */
    public function resetStateForScopeChange(): void
    {
        $this->forgetReadMemo();
        $this->seenWorkingCopyKeys = [];
    }

    /** A new worker job: it reads the drive afresh (the counts of the process stay) */
    public function resetWorkerStateForNewJob(): void
    {
        $this->forgetReadMemo();
    }

    /** A new request of a long-running runtime (`kernel.reset`, also after each consumed message): no kept answer carries over */
    public function reset(): void
    {
        $this->forgetReadMemo();
    }

    /**
     * The drive calls of this process by route since it started: the attempts sent (retries included, the budget's
     * count) and the reads the read memo answered. Never reset; the calls of a part (an agent's turn) are the
     * difference of two readings ({@see DriveRouteCallCounts}).
     */
    public function findCallCountsOfProcess(): DriveRouteCallCounts
    {
        $driveRouteCallCounts = new DriveRouteCallCounts();
        foreach (array_keys($this->sentRequestCountsByRoute + $this->readMemoHitCountsByRoute) as $routeTemplate) {
            $driveRouteCallCount = new DriveRouteCallCount();
            $driveRouteCallCount->routeTemplate = (string)$routeTemplate;
            $driveRouteCallCount->sentCount = $this->sentRequestCountsByRoute[$routeTemplate] ?? 0;
            $driveRouteCallCount->memoHitCount = $this->readMemoHitCountsByRoute[$routeTemplate] ?? 0;
            $driveRouteCallCounts->add($driveRouteCallCount);
        }
        return $driveRouteCallCounts;
    }

    /**
     * A byte route or a bounded read (D4 `…/bytes`, K12 `…/content`): the whole body in memory, at most
     * `$maxBytes` (null: the service's own cap)
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @throws Exception
     */
    public function requestBytes(string $method, string $path, array $query = [], ?DriveCallContext $driveCallContext = null, array $headers = [], ?int $maxBytes = null): DriveServiceResponse
    {
        $response = $this->send($method, $path, $query, null, ['Accept' => '*/*'] + $headers, null, $driveCallContext);
        $bytes = '';
        foreach ($this->getHttpClient()->stream($response) as $chunk) {
            $bytes .= $chunk->getContent();
            if ($maxBytes !== null && strlen($bytes) > $maxBytes) {
                $response->cancel();
                throw DriveServiceBadRequestException::fromServiceAnswer(400, sprintf('The content is larger than %d bytes.', $maxBytes), 'CONTENT_TOO_LARGE');
            }
        }
        return new DriveServiceResponse($response->getStatusCode(), $response->getHeaders(false), null, $bytes);
    }

    /**
     * Opens a streamed answer of a byte route (the host's download path: E4 with the delivery token, K12), passing
     * `Range`, `If-None-Match`, `If-Modified-Since` through. 200, 206, 304 and 416 come back as they are, every other
     * status as the client's exception. The caller iterates {@see HttpClientInterface::stream()} over the answer.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @throws Exception
     */
    public function openByteStream(string $method, string $path, array $query = [], array $headers = [], ?DriveCallContext $driveCallContext = null, bool $withContext = false): ResponseInterface
    {
        return $this->send($method, $path, $query, null, $headers, null, $withContext ? $driveCallContext : null, $withContext, [200, 206, 304, 416]);
    }

    /**
     * Streams an upload to a byte route of the service (F3/F4 with the upload token of the reservation, I16/I17 with
     * a working-copy token): the service credential plus `X-Drive-Token`, no call context. `$content` is a string, a
     * stream resource or an iterable of chunks; `$contentLength` is required for a resource or an iterable.
     *
     * @param string|resource|iterable<string> $content
     * @param array<string, string> $headers
     * @throws Exception
     */
    public function sendBytes(string $method, string $path, mixed $content, string $token, ?int $contentLength = null, array $headers = []): DriveServiceResponse
    {
        $headers[self::HEADER_TOKEN] = $token;
        $headers['Content-Type'] ??= 'application/octet-stream';
        if (is_string($content)) {
            $headers['Content-Length'] = (string)strlen($content);
        } elseif ($contentLength !== null) {
            $headers['Content-Length'] = (string)$contentLength;
        }
        $response = $this->send($method, $path, [], $content, ['Accept' => 'application/json'] + $headers, null, null, false);
        return $this->buildJsonResponse($response);
    }

    /** A fresh operation key, `<hostId>-<purpose>-<random>` (1–128 chars of `[A-Za-z0-9._:-]`) */
    public function newOperationKey(string $purpose = 'call'): string
    {
        $purpose = substr((string)preg_replace('/[^A-Za-z0-9._:-]+/', '-', $purpose), 0, 48);
        return $purpose . '-' . bin2hex(random_bytes(12));
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param int[]|null $passStatuses statuses returned to the caller instead of being raised (null: 2xx only)
     * @throws Exception
     */
    protected function send(
        string $method,
        string $path,
        array $query,
        mixed $content,
        array $headers,
        ?string $operationKey,
        ?DriveCallContext $driveCallContext,
        bool $withContext = true,
        ?array $passStatuses = null
    ): ResponseInterface {
        $method = strtoupper($method);
        $servicePath = $this->resolveServicePath($path);
        $this->forgetReadMemoBeforeWrite($method, $servicePath);
        if ($operationKey === self::OPERATION_KEY_AUTO) {
            $operationKey = $this->newOperationKey(strtolower($method) . ':' . trim(str_replace('/', '.', substr($servicePath, strlen(self::API_PREFIX))), '.'));
        }
        if ($withContext) {
            $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
        }
        // an iterable body is read once and never sent again; a seekable stream is sent again from where it started
        $contentStartPosition = static::findRewindPositionOfContent($content);
        $isBodyRepeatable = $content === null || is_string($content) || $contentStartPosition !== null;
        $isRetryable = $isBodyRepeatable && ($operationKey !== null || in_array($method, ['GET', 'HEAD'], true) || $method === 'PUT');
        // a refusal of the web gateway ({@see self::isGatewayRefusalAnswer()}: no free slot, the minute's requests used
        // up, its admission unavailable) came before the service read the call: every call whose body can be sent
        // again is sent again then, a POST without an operation key included (the delivery issue E3 of a grid tile)
        $maxAttempts = $isBodyRepeatable ? max(1, (int)$this->getSetting('maxAttempts', 3)) : 1;
        $waitBudgetMilliseconds = $isBodyRepeatable ? $this->getTransientRefusalWaitBudgetMilliseconds() : 0;
        $waitedMilliseconds = 0;
        for ($attempt = 1; ; $attempt++) {
            if ($attempt > 1 && $contentStartPosition !== null) {
                fseek($content, $contentStartPosition);
            }
            $this->countRequestAgainstBudget($method, $servicePath);
            $requestHeaders = $this->buildAttemptHeaders($headers, $method, $servicePath, $operationKey, $withContext ? $driveCallContext : null);
            try {
                $response = $this->getHttpClient()->request($method, $this->buildUrl($servicePath, $query), [
                    'headers' => $requestHeaders,
                    'body' => $content ?? '',
                    'timeout' => (float)$this->getSetting('timeoutSeconds', 30),
                    'max_duration' => (float)$this->getSetting('maxDurationSeconds', 0),
                    'max_redirects' => 0,
                ]);
                $statusCode = $response->getStatusCode();
            } catch (TransportExceptionInterface $transportException) {
                if ($isRetryable && $attempt < $maxAttempts) {
                    $this->waitBeforeRetry($attempt, null);
                    continue;
                }
                // the transport's message names the URL (a token in its query): only the cleaned text, nothing chained
                $unreachableException = DriveServiceUnavailableException::fromServiceAnswer(0, sprintf('The drive service is not reachable (%s %s): %s', $method, strtok($servicePath, '?'), static::removeUrlsFromMessage($transportException->getMessage())), DriveServiceUnavailableException::REASON_SERVICE_UNREACHABLE);
                // no answer: the caller may try again later
                $unreachableException->retryAfterSeconds = $this->getTransientRefusalRetryAfterSeconds();
                throw $unreachableException;
            }
            if ($statusCode < 300 || ($passStatuses !== null && in_array($statusCode, $passStatuses, true))) {
                return $response;
            }
            $errorBody = $this->decodeErrorBody($response);
            $reasonCode = isset($errorBody->reasonCode) && is_string($errorBody->reasonCode) ? $errorBody->reasonCode : null;
            $statusCode = static::findEffectiveStatusCode($statusCode, $response->getHeaders(false));
            $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
            // a call that is not retryable by itself is sent again only after a refusal of the web gateway
            $mayBeSentAgain = $isRetryable || ($isBodyRepeatable && static::isGatewayRefusalAnswer($statusCode, $reasonCode));
            if (static::isRequestRateAnswer($statusCode, $reasonCode, $response->getHeaders(false))) {
                // the tenant's requests of this minute are used up: a retry before the minute turns is refused again;
                // wait once for the next minute when it starts within the wait budget, else tell the caller when
                $reasonCode = DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED;
                $rateDelayMilliseconds = ((static::parseRetryAfterSeconds($retryAfter) ?? 60) * 1000) + mt_rand(0, 1000);
                if ($mayBeSentAgain && $attempt === 1 && $rateDelayMilliseconds <= $waitBudgetMilliseconds) {
                    $this->waitMillisecondsForTransientRefusal($rateDelayMilliseconds);
                    $waitedMilliseconds += $rateDelayMilliseconds;
                    continue;
                }
                $errorBody = $this->describeRequestRateRefusalForCaller($errorBody, $retryAfter, $waitedMilliseconds);
                $errorBody->reasonCode = $reasonCode;
                $exception = $this->buildExceptionOfAnswer($response, $statusCode, $errorBody, $reasonCode);
                if ($exception instanceof DriveServiceUnavailableException) {
                    $exception->retryAfterSeconds ??= 60;
                }
                throw $exception;
            }
            if ($mayBeSentAgain && $this->isRetriedWithinTheCall($statusCode, $reasonCode) && $attempt < $maxAttempts) {
                $this->waitBeforeRetry($attempt, $retryAfter);
                $waitedMilliseconds += $this->computeRetryDelayMilliseconds($attempt, $retryAfter);
                continue;
            }
            if ($mayBeSentAgain && $attempt >= $maxAttempts && $this->isWaitedForPastMaxAttempts($statusCode, $reasonCode)) {
                // the service is busy (no free slot) or restarting: wait with a growing pause while the budget lasts
                $delayMilliseconds = min(
                    $this->computeTransientRefusalDelayMilliseconds($attempt, $retryAfter),
                    $waitBudgetMilliseconds - $waitedMilliseconds
                );
                if ($delayMilliseconds > 0) {
                    $this->waitMillisecondsForTransientRefusal($delayMilliseconds);
                    $waitedMilliseconds += $delayMilliseconds;
                    continue;
                }
            }
            if ($this->isTransientRefusalAnswer($statusCode, $reasonCode)) {
                $errorBody = $this->describeTransientRefusalForCaller($errorBody, $statusCode, $reasonCode, $retryAfter, $waitedMilliseconds);
            }
            $exception = $this->buildExceptionOfAnswer($response, $statusCode, $errorBody, $reasonCode);
            if ($exception instanceof DriveServiceUnavailableException && $exception->retryAfterSeconds === null && $this->isTransientRefusalAnswer($statusCode, $reasonCode)) {
                $exception->retryAfterSeconds = $this->getTransientRefusalRetryAfterSeconds();
            }
            throw $exception;
        }
    }

    /**
     * The headers of one attempt: the call class, the credential, the operation key and, with a call context, a fresh
     * JWS of it (a retry after seconds must not send an expired context)
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     * @throws Exception
     */
    protected function buildAttemptHeaders(array $headers, string $method, string $servicePath, ?string $operationKey, ?DriveCallContext $driveCallContext): array
    {
        $requestHeaders = $headers;
        $requestHeaders[self::HEADER_CALL_CLASS] ??= $this->findCallClass();
        $requestHeaders['Authorization'] = 'Bearer ' . $this->getCredential();
        if ($operationKey !== null) {
            $requestHeaders[self::HEADER_OPERATION_KEY] = $operationKey;
        }
        if ($driveCallContext !== null) {
            $requestHeaders += $this->buildContextHeaders($driveCallContext, $method, $servicePath);
        }
        return $requestHeaders;
    }

    /**
     * Sends JSON calls side by side, at most `$maxConcurrentCalls` at once (a window waits for all its answers before
     * the next starts), under the call context of now. Each call's first attempt goes out with the others; a call whose
     * first attempt fails (no answer, any status of 300 and above) goes the way of {@see requestJson()} once more, with
     * its retries, its waits and its exception, under the same operation key, so a mutating call the service already
     * applied is replayed, never applied twice. Fills each call's `response` or `failure`; never throws for one call.
     * A call without an operation key that is no GET gets one. `$driveCallContext` null: the call context of now.
     *
     * A first attempt answered {@see self::SIDE_BY_SIDE_DEGRADE_STATUS_CODE} (a drive server older than its folder lock
     * answered a deadlock between writes into one folder so) sends the remaining calls one at a time.
     *
     * A GET of a route the read memo keeps ({@see findReadMemoSeconds()}) is answered from the memo when it holds the
     * read, and its answer is kept there like one of {@see requestJson()}: reads sent side by side serve the later
     * single reads of the same call (the paths of a search's hits, {@see DriveNodesService::prefetchNodeDetails()}).
     */
    public function requestJsonSideBySide(DriveServiceCalls $driveServiceCalls, int $maxConcurrentCalls, ?DriveCallContext $driveCallContext = null): void
    {
        $pendingCalls = array_values($driveServiceCalls->getElements());
        $windowSize = max(1, $maxConcurrentCalls);
        for ($windowStart = 0; $windowStart < count($pendingCalls); $windowStart += count($windowCalls)) {
            $windowCalls = array_slice($pendingCalls, $windowStart, $windowSize);
            $startedResponsesByCallIndex = [];
            $readMemoKeysByCallIndex = [];
            foreach ($windowCalls as $callIndex => $driveServiceCall) {
                try {
                    if ($driveServiceCall->operationKey === null && !in_array($driveServiceCall->method, ['GET', 'HEAD'], true)) {
                        $servicePathOfKey = $this->resolveServicePath($driveServiceCall->path);
                        $driveServiceCall->operationKey = $this->newOperationKey(strtolower($driveServiceCall->method) . ':' . trim(str_replace('/', '.', substr($servicePathOfKey, strlen(self::API_PREFIX))), '.'));
                    }
                    $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
                    if ($driveServiceCall->operationKey === null && $driveServiceCall->body === null && $this->findReadMemoSeconds($driveServiceCall->method, $driveServiceCall->path) > 0) {
                        $readMemoKey = $this->buildReadMemoKey($driveServiceCall->method, $driveServiceCall->path, $driveServiceCall->query, null, $driveCallContext);
                        $memoizedResponse = $this->findMemoizedResponse($readMemoKey);
                        if ($memoizedResponse !== null) {
                            $driveServiceCall->response = $memoizedResponse;
                            continue;
                        }
                        $readMemoKeysByCallIndex[$callIndex] = $readMemoKey;
                    }
                    $startedResponsesByCallIndex[$callIndex] = $this->startJsonAttempt($driveServiceCall, $driveCallContext);
                } catch (Throwable $startFailure) {
                    $driveServiceCall->failure = $startFailure;
                }
            }
            foreach ($startedResponsesByCallIndex as $callIndex => $startedResponse) {
                $driveServiceCall = $windowCalls[$callIndex];
                try {
                    $firstAttemptStatusCode = $startedResponse->getStatusCode();
                    if ($firstAttemptStatusCode < 300) {
                        $driveServiceCall->response = $this->buildJsonResponse($startedResponse);
                        if (isset($readMemoKeysByCallIndex[$callIndex])) {
                            $this->keepReadMemoEntry($readMemoKeysByCallIndex[$callIndex], new DriveServiceReadMemoEntry(
                                static::buildRouteTemplate($driveServiceCall->method, $this->resolveServicePath($driveServiceCall->path)),
                                microtime(true) + $this->findReadMemoSeconds($driveServiceCall->method, $driveServiceCall->path),
                                $firstAttemptStatusCode,
                                $startedResponse->getHeaders(false),
                                $startedResponse->getContent(false)
                            ));
                        }
                        continue;
                    }
                    if ($firstAttemptStatusCode === static::SIDE_BY_SIDE_DEGRADE_STATUS_CODE) {
                        $windowSize = 1;
                    }
                } catch (TransportExceptionInterface) {
                    // no answer: the full way below tries again
                }
                try {
                    $driveServiceCall->response = $this->requestJson($driveServiceCall->method, $driveServiceCall->path, $driveServiceCall->query, $driveServiceCall->body, $driveServiceCall->operationKey, $driveCallContext);
                } catch (Throwable $callFailure) {
                    $driveServiceCall->failure = $callFailure;
                }
            }
        }
    }

    /**
     * The first attempt of a JSON call as a complete request for another transport (ddd-agents sends the searches of a
     * `findFiles` call over several places through Argus): the URL, the headers of {@see requestJson()}'s first
     * attempt (the client's extra headers, the call class, the credential, a fresh call context), the body, the
     * timeout and a gateway's client certificate. Counted against the request budget like a sent call. An answer of
     * that transport is read with {@see buildJsonResponseOfAttemptAnswer()}; a failed attempt goes the way of
     * {@see requestJson()} (retries, exceptions), as in {@see requestJsonSideBySide()}.
     *
     * @throws Exception the client is not configured
     */
    public function prepareJsonRequest(DriveServiceCall $driveServiceCall, ?DriveCallContext $driveCallContext = null): DrivePreparedRequest
    {
        $servicePath = $this->resolveServicePath($driveServiceCall->path);
        $this->forgetReadMemoBeforeWrite($driveServiceCall->method, $servicePath);
        $this->countRequestAgainstBudget($driveServiceCall->method, $servicePath);
        $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
        $httpClientOptions = $this->buildHttpClientOptions();
        $configuredHeaders = is_array($httpClientOptions['headers'] ?? null) ? $httpClientOptions['headers'] : [];
        $drivePreparedRequest = new DrivePreparedRequest();
        $drivePreparedRequest->method = strtoupper($driveServiceCall->method);
        $drivePreparedRequest->url = $this->buildUrl($servicePath, $driveServiceCall->query);
        $drivePreparedRequest->headers = $this->buildAttemptHeaders($configuredHeaders + ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $drivePreparedRequest->method, $servicePath, $driveServiceCall->operationKey, $driveCallContext);
        $drivePreparedRequest->body = $driveServiceCall->body === null ? null : (string)json_encode($driveServiceCall->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $drivePreparedRequest->timeoutSeconds = (float)$this->getSetting('timeoutSeconds', 30);
        $clientCertificatePath = (string)$this->getSetting('clientCertificatePath', '');
        $drivePreparedRequest->clientCertificatePath = $clientCertificatePath !== '' ? $clientCertificatePath : null;
        $clientKeyPath = (string)$this->getSetting('clientKeyPath', '');
        $drivePreparedRequest->clientKeyPath = $clientKeyPath !== '' ? $clientKeyPath : null;
        return $drivePreparedRequest;
    }

    /**
     * The answer of a request of {@see prepareJsonRequest()} sent by another transport, read like {@see requestJson()}
     * reads its answer (the service's object types mapped)
     *
     * @param string[] $headers lower-case names, several values joined
     */
    public function buildJsonResponseOfAttemptAnswer(int $statusCode, array $headers, string $rawBody): DriveServiceResponse
    {
        $headerValuesByName = [];
        foreach ($headers as $headerName => $headerValue) {
            $headerValuesByName[strtolower((string)$headerName)] = [(string)$headerValue];
        }
        return $this->buildJsonResponseOfRawBody($statusCode, $headerValuesByName, $rawBody);
    }

    /**
     * ONE attempt of a JSON read within `$maxSeconds` (2.21.1): no retry, no wait budget; the answer whatever its status
     * (the caller reads the status), or a transport exception when none came in time. For a quick second answer after
     * a slower call passed its deadline (an agent's search by name only), where a retry would only add to the wait.
     *
     * @throws TransportExceptionInterface no answer within `$maxSeconds`
     * @throws Exception the client is not configured
     */
    public function requestJsonOnceWithin(DriveServiceCall $driveServiceCall, float $maxSeconds, ?DriveCallContext $driveCallContext = null): DriveServiceResponse
    {
        $driveCallContext ??= $this->getDriveCallContextsService()->buildCurrentCallContext();
        $servicePath = $this->resolveServicePath($driveServiceCall->path);
        $this->countRequestAgainstBudget($driveServiceCall->method, $servicePath);
        $requestHeaders = $this->buildAttemptHeaders(['Accept' => 'application/json'], $driveServiceCall->method, $servicePath, $driveServiceCall->operationKey, $driveCallContext);
        $response = $this->getHttpClient()->request($driveServiceCall->method, $this->buildUrl($servicePath, $driveServiceCall->query), [
            'headers' => $requestHeaders,
            'timeout' => max(0.1, $maxSeconds),
            'max_duration' => max(0.1, $maxSeconds),
            'max_redirects' => 0,
        ]);
        return $this->buildJsonResponse($response);
    }

    /**
     * The first attempt of a call of {@see requestJsonSideBySide()}: sent, not yet read (the HTTP client sends the
     * attempts of a window together and reads them as they come)
     *
     * @throws Exception
     */
    protected function startJsonAttempt(DriveServiceCall $driveServiceCall, ?DriveCallContext $driveCallContext): ResponseInterface
    {
        $servicePath = $this->resolveServicePath($driveServiceCall->path);
        $this->forgetReadMemoBeforeWrite($driveServiceCall->method, $servicePath);
        $this->countRequestAgainstBudget($driveServiceCall->method, $servicePath);
        $content = $driveServiceCall->body === null ? '' : (string)json_encode($driveServiceCall->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $requestHeaders = $this->buildAttemptHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json'], $driveServiceCall->method, $servicePath, $driveServiceCall->operationKey, $driveCallContext);
        return $this->getHttpClient()->request($driveServiceCall->method, $this->buildUrl($servicePath, $driveServiceCall->query), [
            'headers' => $requestHeaders,
            'body' => $content,
            'timeout' => (float)$this->getSetting('timeoutSeconds', 30),
            'max_duration' => (float)$this->getSetting('maxDurationSeconds', 0),
            'max_redirects' => 0,
        ]);
    }

    /**
     * Where a stream body starts, to send it again from there on a retry; null for every other body (a string, an
     * iterable, a stream that cannot seek)
     */
    public static function findRewindPositionOfContent(mixed $content): ?int
    {
        if (!is_resource($content) || get_resource_type($content) !== 'stream' || !(stream_get_meta_data($content)['seekable'] ?? false)) {
            return null;
        }
        $position = ftell($content);
        return $position === false ? null : $position;
    }

    /**
     * Whether a refusal is sent again after `maxAttempts`, while the wait budget lasts: a status of
     * {@see self::WAIT_BUDGET_STATUS_CODES}, never a 503 `TENANT_UNAVAILABLE` (the service probes the tenant itself)
     */
    public function isWaitedForPastMaxAttempts(int $statusCode, ?string $reasonCode): bool
    {
        return in_array($statusCode, static::WAIT_BUDGET_STATUS_CODES, true) && !static::isTenantUnavailableAnswer($statusCode, $reasonCode);
    }

    /**
     * Whether a refusal says "busy, try again soon" (the caller may repeat the same call later): the statuses of
     * {@see self::WAIT_BUDGET_STATUS_CODES} and a 408 of a body too slow; never a 503 `TENANT_UNAVAILABLE` (out for a
     * while, its own exception) and never a refusal that stays the same however often it is sent (401, 411, 415, a
     * transfer credential). Such a refusal carries a `Retry-After` ({@see DriveServiceUnavailableException::$retryAfterSeconds}).
     */
    public function isTransientRefusalAnswer(int $statusCode, ?string $reasonCode): bool
    {
        return $statusCode === 408 || $this->isWaitedForPastMaxAttempts($statusCode, $reasonCode);
    }

    /**
     * Whether the refusal came from the web gateway before the service read the call: 429 (over a limit, no free slot)
     * and 503 `GATEWAY_UNAVAILABLE`. Such a refusal changed nothing; a 502, 504 or another 503 may have come after the
     * service acted.
     */
    public static function isGatewayRefusalAnswer(int $statusCode, ?string $reasonCode): bool
    {
        return $statusCode === 429 || ($statusCode === 503 && $reasonCode === self::REASON_GATEWAY_UNAVAILABLE);
    }

    /**
     * The milliseconds a call may wait in all for a busy service past `maxAttempts`: `transientRefusalWaitSeconds`
     * (default {@see self::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS}) in a worker or command, the shorter
     * `transientRefusalWaitSecondsInWebRequest` (default {@see self::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST})
     * in a web request; 0 = never past `maxAttempts`
     */
    public function getTransientRefusalWaitBudgetMilliseconds(): int
    {
        $waitSeconds = $this->isWebRequest()
            ? $this->getSetting('transientRefusalWaitSecondsInWebRequest', static::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS_IN_WEB_REQUEST)
            : $this->getSetting('transientRefusalWaitSeconds', static::DEFAULT_TRANSIENT_REFUSAL_WAIT_SECONDS);
        return (int)max(0.0, min(300.0, (float)$waitSeconds) * 1000);
    }

    /**
     * The class of this process's calls ({@see self::HEADER_CALL_CLASS}): `interactive` in a web request, `background`
     * in a worker or command (an agent's tool run included); a caller's own header wins
     */
    public function findCallClass(): string
    {
        return $this->isWebRequest() ? self::CALL_CLASS_INTERACTIVE : self::CALL_CLASS_BACKGROUND;
    }

    /** Whether this process answers a web request (a person waits) rather than running a worker or a command */
    protected function isWebRequest(): bool
    {
        return PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg';
    }

    /**
     * The `Retry-After` in seconds a transient refusal carries when the service sent none:
     * `transientRefusalRetryAfterSeconds` (default {@see self::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS}), at least 1
     */
    public function getTransientRefusalRetryAfterSeconds(): int
    {
        return max(1, (int)$this->getSetting('transientRefusalRetryAfterSeconds', static::DEFAULT_TRANSIENT_REFUSAL_RETRY_AFTER_SECONDS));
    }

    /**
     * The pause before attempt `$attempt + 1` past `maxAttempts`: the doubled backoff
     * ({@see self::computeRetryDelayMilliseconds()} without `Retry-After`), at least the service's `Retry-After`, with
     * ±20 % jitter so that parallel callers do not come back at the same instant; at most
     * {@see self::MAX_RETRY_DELAY_MILLISECONDS}
     */
    public function computeTransientRefusalDelayMilliseconds(int $attempt, ?string $retryAfter): int
    {
        $delayMilliseconds = max($this->computeRetryDelayMilliseconds($attempt, null), $retryAfter !== null && is_numeric(trim($retryAfter)) ? $this->computeRetryDelayMilliseconds($attempt, $retryAfter) : 0);
        $jitteredDelayMilliseconds = (int)round($delayMilliseconds * (0.8 + mt_rand(0, 400) / 1000));
        return max(1, min(static::MAX_RETRY_DELAY_MILLISECONDS, $jitteredDelayMilliseconds));
    }

    /** The pause before a retry past `maxAttempts` (a test records it) */
    protected function waitMillisecondsForTransientRefusal(int $delayMilliseconds): void
    {
        usleep($delayMilliseconds * 1000);
    }

    /**
     * Whether a refusal says the tenant's requests of this minute are used up (ddd-clouddrive-server 3.4+): 429 with
     * `reasonCode` `REQUEST_RATE_EXCEEDED` or `X-Drive-Refusal: rate` (a 403 the gateway's admission answered
     * directly included). Not a short wait for a slot: a retry within the minute is refused again.
     *
     * @param array<string, string[]> $responseHeaders lower-case names
     */
    public static function isRequestRateAnswer(int $statusCode, ?string $reasonCode, array $responseHeaders): bool
    {
        if ($statusCode !== 429) {
            return false;
        }
        return $reasonCode === DriveServiceUnavailableException::REASON_REQUEST_RATE_EXCEEDED
            || trim((string)($responseHeaders[strtolower(self::HEADER_REFUSAL)][0] ?? '')) === self::REFUSAL_REQUEST_RATE;
    }

    /** The error body of a rate refusal as its caller reads it: the minute's budget is gone, when to try again */
    protected function describeRequestRateRefusalForCaller(stdClass $errorBody, ?string $retryAfter, int $waitedMilliseconds): stdClass
    {
        $retryAfterSeconds = static::parseRetryAfterSeconds($retryAfter) ?? 60;
        $describedErrorBody = clone $errorBody;
        $describedErrorBody->error = sprintf(
            'The drive\'s request budget for this minute is used up%s; nothing was changed. Retry in about %d s, when the next minute starts; repeating the call sooner is refused again.',
            $waitedMilliseconds >= 1000 ? sprintf(' (still after waiting %d s)', intdiv($waitedMilliseconds, 1000)) : '',
            max(1, $retryAfterSeconds)
        );
        return $describedErrorBody;
    }

    /**
     * The request budget of this process, counted before every attempt that goes out: at most `requestBudgetPerMinute`
     * (default {@see self::DEFAULT_REQUEST_BUDGET_PER_MINUTE}; 0 = none) calls per minute, and within
     * {@see self::runWithRequestCeiling()} at most its ceiling. Above it nothing is sent: a
     * {@see DriveServiceUnavailableException} `REQUEST_BUDGET_EXCEEDED` names the routes that used it, so a loop that
     * calls the drive per file shows itself instead of burning the tenant's requests of the minute for everyone.
     *
     * @throws DriveServiceUnavailableException
     */
    public function countRequestAgainstBudget(string $method, string $servicePath): void
    {
        $routeTemplate = static::buildRouteTemplate($method, $servicePath);
        $this->sentRequestCountsByRoute[$routeTemplate] = ($this->sentRequestCountsByRoute[$routeTemplate] ?? 0) + 1;
        $currentMinute = intdiv(time(), 60);
        if ($currentMinute !== $this->requestBudgetMinute) {
            $this->requestBudgetMinute = $currentMinute;
            $this->requestCountsByRoute = [];
        }
        $this->requestCountsByRoute[$routeTemplate] = ($this->requestCountsByRoute[$routeTemplate] ?? 0) + 1;
        foreach ($this->requestCeilings as $driveRequestCeiling) {
            $driveRequestCeiling->countRequest($routeTemplate);
            if ($driveRequestCeiling->isExceeded()) {
                throw $this->buildRequestBudgetException(
                    sprintf('%s needs more than %d drive calls', $driveRequestCeiling->label, $driveRequestCeiling->maxRequests),
                    $driveRequestCeiling->requestCountsByRoute,
                    $this->getTransientRefusalRetryAfterSeconds()
                );
            }
        }
        $budgetPerMinute = max(0, (int)$this->getSetting('requestBudgetPerMinute', static::DEFAULT_REQUEST_BUDGET_PER_MINUTE));
        if ($budgetPerMinute > 0 && array_sum($this->requestCountsByRoute) > $budgetPerMinute) {
            throw $this->buildRequestBudgetException(
                sprintf('This process sent more than %d drive calls in this minute (CloudDrive.settings.service.requestBudgetPerMinute)', $budgetPerMinute),
                $this->requestCountsByRoute,
                60 - (time() % 60)
            );
        }
    }

    /**
     * Runs an operation under a ceiling of drive calls (a sandbox call's preparation, a batch): past `$maxRequests`
     * calls inside it the next call throws {@see DriveServiceUnavailableException} `REQUEST_BUDGET_EXCEEDED` naming
     * `$label` and the routes. Ceilings nest; the per-minute budget applies as well.
     *
     * @template T
     * @param callable(mixed ...): T $operation
     * @return T
     */
    public function runWithRequestCeiling(int $maxRequests, string $label, callable $operation, mixed ...$arguments): mixed
    {
        $driveRequestCeiling = new DriveRequestCeiling($label, max(1, $maxRequests));
        $this->requestCeilings[] = $driveRequestCeiling;
        try {
            return $operation(...$arguments);
        } finally {
            array_pop($this->requestCeilings);
        }
    }

    /** The calls of this process in the current minute (a test, a diagnosis) */
    public function countRequestsOfCurrentMinute(): int
    {
        return $this->requestBudgetMinute === intdiv(time(), 60) ? array_sum($this->requestCountsByRoute) : 0;
    }

    /** A route as the budget counts it: the method and the path below the service, every number as `{id}`, no query */
    public static function buildRouteTemplate(string $method, string $servicePath): string
    {
        $path = (string)strtok($servicePath, '?');
        if (str_starts_with($path, self::API_PREFIX . '/')) {
            $path = substr($path, strlen(self::API_PREFIX));
        }
        $path = (string)preg_replace('#/[0-9]+(?=/|$)#', '/{id}', $path);
        $path = (string)preg_replace('#/(keys|releasedBlobs)/[^/]+#', '/$1/{key}', $path);
        // the working copy of a key (`/spaces/{id}/workingCopies/<key>`); `/workingCopies/{id}/…` keeps its id
        $path = (string)preg_replace('#^(/spaces/\{id\}/workingCopies)/[^/]+$#', '$1/{key}', $path);
        return strtoupper($method) . ' ' . $path;
    }

    /**
     * @param array<string, int> $requestCountsByRoute
     */
    protected function buildRequestBudgetException(string $reason, array $requestCountsByRoute, int $retryAfterSeconds): DriveServiceUnavailableException
    {
        arsort($requestCountsByRoute);
        $routeLines = [];
        foreach (array_slice($requestCountsByRoute, 0, static::MAX_ROUTES_IN_BUDGET_MESSAGE, true) as $routeTemplate => $requestCount) {
            $routeLines[] = sprintf('%s ×%d', $routeTemplate, $requestCount);
        }
        $driveServiceUnavailableException = DriveServiceUnavailableException::fromServiceAnswer(
            429,
            sprintf('%s; most of them: %s. A loop calls the drive once per item; nothing was sent. Retry in about %d s.', $reason, implode(', ', $routeLines), max(1, $retryAfterSeconds)),
            DriveServiceUnavailableException::REASON_REQUEST_BUDGET_EXCEEDED
        );
        $driveServiceUnavailableException->retryAfterSeconds = max(1, $retryAfterSeconds);
        return $driveServiceUnavailableException;
    }

    /**
     * The error body of a transient refusal as its caller (a person, an agent's tool) reads it: what refused the call,
     * that a refusal of the gateway (429, 503 `GATEWAY_UNAVAILABLE`, 408) changed nothing, and when to try again. A 502,
     * 504 or another 503 keeps the service's own text (it may come after the service acted) and gets the hint.
     */
    protected function describeTransientRefusalForCaller(stdClass $errorBody, int $statusCode, ?string $reasonCode, ?string $retryAfter, int $waitedMilliseconds): stdClass
    {
        $retryAfterSeconds = static::parseRetryAfterSeconds($retryAfter) ?? $this->getTransientRefusalRetryAfterSeconds();
        $waitedText = $waitedMilliseconds >= 1000 ? sprintf(', still after waiting %d s', intdiv($waitedMilliseconds, 1000)) : '';
        $describedErrorBody = clone $errorBody;
        if ($statusCode === 429) {
            $describedErrorBody->error = sprintf('The drive is busy right now (no free slot for this call%s); nothing was changed. Retry this call in about %d s.', $waitedText, max(1, $retryAfterSeconds));
        } elseif (static::isGatewayRefusalAnswer($statusCode, $reasonCode)) {
            $describedErrorBody->error = sprintf('The drive cannot take calls right now (its admission is unavailable%s); nothing was changed. Retry this call in about %d s.', $waitedText, max(1, $retryAfterSeconds));
        } elseif ($statusCode === 408) {
            $describedErrorBody->error = sprintf('The drive refused the call because its body arrived too slowly; nothing was changed. Retry this call in about %d s.', max(1, $retryAfterSeconds));
        } else {
            // a 502, 504 or another 503 may come after the service acted: its own text stays, the hint follows
            $serviceText = isset($errorBody->error) && is_string($errorBody->error) && trim($errorBody->error) !== '' ? rtrim(trim($errorBody->error), '.') . '.' : sprintf('The drive service is unavailable right now (it answered %d).', $statusCode);
            $describedErrorBody->error = sprintf('%s Retry this call in about %d s%s.', $serviceText, max(1, $retryAfterSeconds), $waitedText !== '' ? ' (refused' . $waitedText . ')' : '');
        }
        return $describedErrorBody;
    }

    /** @return array<string, string> `X-Drive-Context`, or `X-Drive-Context-Id` after registering a large context (A1) */
    protected function buildContextHeaders(DriveCallContext $driveCallContext, string $method, string $servicePath): array
    {
        $jws = $this->getDriveCallContextSigner()->sign($driveCallContext, $method, $servicePath);
        if (strlen(self::HEADER_CONTEXT . ': ' . $jws) < self::CONTEXT_REGISTRATION_THRESHOLD_BYTES) {
            return [self::HEADER_CONTEXT => $jws];
        }
        $response = $this->getHttpClient()->request('POST', $this->buildUrl(self::API_PREFIX . '/contexts', []), [
            'headers' => ['Authorization' => 'Bearer ' . $this->getCredential(), 'Content-Type' => 'application/json', 'Accept' => 'application/json', self::HEADER_CALL_CLASS => $this->findCallClass()],
            'body' => (string)json_encode(['context' => $jws]),
            'timeout' => (float)$this->getSetting('timeoutSeconds', 30),
        ]);
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 300) {
            // the registration is a call of its own: a 503 TENANT_UNAVAILABLE here keeps its Retry-After, a gateway
            // refusal behind a 403 is that refusal
            $errorBody = $this->decodeErrorBody($response);
            $reasonCode = isset($errorBody->reasonCode) && is_string($errorBody->reasonCode) ? $errorBody->reasonCode : null;
            throw $this->buildExceptionOfAnswer($response, static::findEffectiveStatusCode($statusCode, $response->getHeaders(false)), $errorBody, $reasonCode);
        }
        $data = json_decode($response->getContent(false));
        return [self::HEADER_CONTEXT_ID => (string)($data->contextId ?? '')];
    }

    protected function buildJsonResponse(ResponseInterface $response): DriveServiceResponse
    {
        return $this->buildJsonResponseOfRawBody($response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
    }

    /**
     * @param array<string, string[]> $headers lower-case names
     */
    protected function buildJsonResponseOfRawBody(int $statusCode, array $headers, string $rawBody): DriveServiceResponse
    {
        $data = $rawBody === '' ? null : json_decode(static::mapObjectTypes($rawBody));
        return new DriveServiceResponse($statusCode, $headers, $data instanceof stdClass ? $data : null);
    }

    /**
     * The service answers with its derived classes in `objectType` (`…\Entities\Server\Nodes\DriveNode`); the client
     * knows the class it derives from (`…\Entities\Nodes\DriveNode`)
     */
    public static function mapObjectTypes(string $rawJson): string
    {
        // the namespaces as they appear inside a JSON string (backslashes escaped)
        $serverNamespaceInJson = substr((string)json_encode(self::SERVER_ENTITY_NAMESPACE), 1, -1);
        $clientNamespaceInJson = substr((string)json_encode(self::CLIENT_ENTITY_NAMESPACE), 1, -1);
        return str_replace($serverNamespaceInJson, $clientNamespaceInJson, $rawJson);
    }

    protected function decodeErrorBody(ResponseInterface $response): stdClass
    {
        try {
            $data = json_decode(static::mapObjectTypes($response->getContent(false)));
        } catch (Throwable) {
            $data = null;
        }
        return $data instanceof stdClass ? $data : new stdClass();
    }

    /**
     * The client's exception of an error answer ({@see self::buildException()}); a 429 or 503 (the subclass for
     * `TENANT_UNAVAILABLE` included) carries the answer's `Retry-After` as
     * {@see DriveServiceUnavailableException::$retryAfterSeconds}, which the host's routes answer as their own.
     */
    protected function buildExceptionOfAnswer(ResponseInterface $response, int $effectiveStatusCode, stdClass $errorBody, ?string $reasonCode): Exception
    {
        $exception = $this->buildException($effectiveStatusCode, $errorBody, $reasonCode, static::findServiceRelease($response));
        if ($exception instanceof DriveServiceUnavailableException && in_array($effectiveStatusCode, [429, 503], true)) {
            $exception->retryAfterSeconds = static::parseRetryAfterSeconds($response->getHeaders(false)['retry-after'][0] ?? null);
        }
        return $exception;
    }

    /**
     * The client's exception of a refusal. A 404 is a node's "not found" only when the service answered it as a JSON
     * object other than its route sentence; an unknown route, a 404 without the service's JSON (a gateway) and
     * a 405 are {@see DriveServiceProtocolException}. The service's release (`X-App-Release`) goes into the exception
     * and its message.
     */
    protected function buildException(int $statusCode, stdClass $errorBody, ?string $reasonCode, ?string $serviceRelease = null): Exception
    {
        $hasServiceError = isset($errorBody->error) && is_string($errorBody->error) && $errorBody->error !== '';
        $message = $hasServiceError ? static::removeUrlsFromMessage($errorBody->error) : ('The drive service answered ' . $statusCode . '.');
        $validationSummary = static::summarizeValidationErrors($errorBody);
        if ($validationSummary !== null) {
            $message .= ': ' . $validationSummary;
        }
        if ($serviceRelease !== null) {
            $message .= ' [drive service release ' . $serviceRelease . ']';
        }
        if ($statusCode === 404 && isset($errorBody->missingSegment)) {
            $deepestFolder = $errorBody->deepestFolder ?? null;
            $exception = DriveLocationNotFoundException::forMissingSegment(
                isset($errorBody->driveSpaceId) ? (int)$errorBody->driveSpaceId : null,
                isset($errorBody->path) ? (string)$errorBody->path : null,
                (string)$errorBody->missingSegment,
                $deepestFolder instanceof stdClass ? DriveServiceResponse::hydrateObject($deepestFolder, DriveNodeListItem::class) : null
            );
            $exception->serviceRelease = $serviceRelease;
            static::applyAnswerAudience($exception, $this->mayExposeServiceInternals());
            return $exception;
        }
        // the service's own refusal is a JSON object; an empty or foreign body (a gateway's page) is no node's 404
        $isUnknownRoute = $statusCode === 404 && ($reasonCode === DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND || get_object_vars($errorBody) === []
            || ($reasonCode === null && $hasServiceError && $errorBody->error === DriveServiceProtocolException::ROUTE_NOT_FOUND_MESSAGE));
        $exception = match (true) {
            $isUnknownRoute => DriveServiceProtocolException::fromServiceAnswer($statusCode, $message, DriveServiceProtocolException::REASON_ROUTE_NOT_FOUND),
            $statusCode === 405 => DriveServiceProtocolException::fromServiceAnswer($statusCode, $message, DriveServiceProtocolException::REASON_METHOD_NOT_ALLOWED),
            $statusCode === 400 || $statusCode === 413 || $statusCode === 416 => DriveServiceBadRequestException::fromServiceAnswer($statusCode, $message, $reasonCode),
            // this host's credential is a transfer proxy's: a configuration error of the host, not a right the caller lacks
            static::isTransferCredentialAnswer($statusCode, $reasonCode) => DriveServiceUnavailableException::fromServiceAnswer(
                $statusCode,
                $message . ' The credential in ' . self::ENVIRONMENT_VARIABLES['credential'] . ' is of kind TRANSFER (made for the'
                    . ' sandbox broker\'s transfer role, it reaches only the working-copy byte routes); the host needs its own credential.',
                $reasonCode
            ),
            $statusCode === 403 => DriveServiceForbiddenException::fromServiceAnswer($statusCode, $message, $reasonCode),
            $statusCode === 404 => DriveServiceNotFoundException::fromServiceAnswer($statusCode, $message, $reasonCode),
            $statusCode === 409 => DriveServiceConflictException::fromServiceAnswer($statusCode, $message, $reasonCode),
            static::isTenantUnavailableAnswer($statusCode, $reasonCode) => DriveTenantUnavailableException::fromServiceAnswer(
                $statusCode,
                $hasServiceError ? $message : 'The drive service has the tenant of this host out of service for now (TENANT_UNAVAILABLE); try again later.'
                    . ($serviceRelease !== null ? ' [drive service release ' . $serviceRelease . ']' : ''),
                $reasonCode
            ),
            default => DriveServiceUnavailableException::fromServiceAnswer($statusCode, $message, $reasonCode),
        };
        $exception->serviceRelease = $serviceRelease;
        if (isset($errorBody->epoch) && is_string($errorBody->epoch) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $errorBody->epoch) === 1) {
            $exception->epoch = $errorBody->epoch;
        }
        static::applyAnswerAudience($exception, $this->mayExposeServiceInternals());
        return $exception;
    }

    /** Whether the error answer of this request may name the service's internals (an administrator; a command or worker) */
    protected function mayExposeServiceInternals(): bool
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService->mayExposeServiceInternals();
    }

    /**
     * What the error answer of a refusal shows: everything for an administrator; for anyone else (a partner, a person
     * of a client API) the sentence without the service's release and without ids (`node 123`, `#5`, `account:7`),
     * and neither `serviceRelease`, `serviceStatus` nor `epoch`. The exception's message keeps everything for the logs.
     */
    public static function applyAnswerAudience(Exception $exception, bool $mayExposeServiceInternals): void
    {
        if ($mayExposeServiceInternals) {
            return;
        }
        $exception->error = static::removeInternalsFromMessage((string)($exception->error ?? $exception->getMessage()));
        $exception->addPropertiesToHide('serviceRelease', 'serviceStatus', 'epoch');
    }

    /** A sentence without the service's release, principal keys and the ids of nodes, spaces, versions … */
    public static function removeInternalsFromMessage(string $message): string
    {
        $message = (string)preg_replace('/\s*\[drive service release [^\]]*\]/i', '', $message);
        $message = (string)preg_replace('/\b(?:account|host|system|agentSpace|world|apiKey):[A-Za-z0-9._:-]+/', '…', $message);
        $message = (string)preg_replace('/\s*\((?:id\s*)?\d+\)/i', '', $message);
        $message = (string)preg_replace(
            '/\b(node|nodes|item|items|space|spaces|folder|folders|file|files|version|versions|blob|blobs|archive|archives|operation|operations|transfer|transfers|upload|uploads|working copy|context|contexts|host|connection|account|id|ids)(\s+)(?:#|id\s+)?\d+(?:\s*,\s*\d+)*\b/i',
            '$1',
            $message
        );
        $message = (string)preg_replace('/\s*#\d+\b/', '', $message);
        $message = (string)preg_replace('/\s{2,}/', ' ', trim($message));
        return $message !== '' ? $message : 'The file service refused the request.';
    }

    /**
     * The fields a 400 "Request contains invalid data" names (`validationErrors` of the DDD body), as
     * `field: message; …` — property names and the validator's own sentences only, never the received values;
     * at most `MAX_VALIDATION_ERRORS_IN_MESSAGE`. Null when the body names none.
     */
    public static function summarizeValidationErrors(stdClass $errorBody): ?string
    {
        $validationErrors = $errorBody->validationErrors ?? null;
        $parts = [];
        foreach (static::listSerializedElements($validationErrors) as $validationError) {
            foreach (static::listSerializedElements($validationError) as $validationResult) {
                $propertyName = isset($validationResult->propertyName) && is_string($validationResult->propertyName) ? $validationResult->propertyName : '';
                $errorMessage = isset($validationResult->errorMessage) && is_string($validationResult->errorMessage) ? $validationResult->errorMessage : '';
                if ($propertyName === '' && $errorMessage === '') {
                    continue;
                }
                $parts[] = mb_substr(trim($propertyName . ': ' . $errorMessage, ': '), 0, 200);
                if (count($parts) >= self::MAX_VALIDATION_ERRORS_IN_MESSAGE) {
                    break 2;
                }
            }
        }
        return $parts === [] ? null : static::removeUrlsFromMessage(implode('; ', $parts));
    }

    /** @return stdClass[] the elements of a serialized set (`{"elements": [...]}`) or a plain list */
    protected static function listSerializedElements(mixed $set): array
    {
        $elements = $set instanceof stdClass ? ($set->elements ?? null) : $set;
        return is_array($elements) ? array_values(array_filter($elements, static fn(mixed $element): bool => $element instanceof stdClass)) : [];
    }

    /** The service's release a client exception carries (null for any other throwable) */
    public static function findServiceReleaseOfThrowable(Throwable $throwable): ?string
    {
        $serviceRelease = property_exists($throwable, 'serviceRelease') ? $throwable->serviceRelease : null;
        return is_string($serviceRelease) ? $serviceRelease : null;
    }

    /** The service's release of an answer (`X-App-Release`) when it is a plain version string (≤ 64 of `[A-Za-z0-9._+-]`), else null */
    public static function findServiceRelease(ResponseInterface $response): ?string
    {
        $serviceRelease = $response->getHeaders(false)[strtolower(self::HEADER_RELEASE)][0] ?? null;
        return is_string($serviceRelease) && preg_match('/^[A-Za-z0-9._+-]{1,64}$/', $serviceRelease) === 1 ? $serviceRelease : null;
    }

    /**
     * The status the client treats an answer as: a 403 carrying the gateway's refusal (`X-Drive-Refusal: 429` or
     * `503`) is that status. nginx maps the refusal before the answer leaves the service, so a caller sees it only
     * when it reaches the service past that nginx; every other status stays.
     *
     * @param array<string, string[]> $responseHeaders lower-case names
     */
    public static function findEffectiveStatusCode(int $statusCode, array $responseHeaders): int
    {
        if ($statusCode !== 403) {
            return $statusCode;
        }
        $refusal = trim((string)($responseHeaders[strtolower(self::HEADER_REFUSAL)][0] ?? ''));
        if ($refusal === self::REFUSAL_REQUEST_RATE) {
            return 429;
        }
        return in_array($refusal, ['429', '503'], true) ? (int)$refusal : $statusCode;
    }

    /**
     * Whether a refusal is sent again inside the same call (when the call may be sent again at all): a status of
     * {@see self::RETRYABLE_STATUS_CODES} or a 409 `OPERATION_IN_PROGRESS`, but never a 503 `TENANT_UNAVAILABLE` — a
     * multi-tenant service keeps the tenant out for at least half a minute and probes it itself, so repeating the call
     * within seconds only adds load ({@see DriveTenantUnavailableException})
     */
    public function isRetriedWithinTheCall(int $statusCode, ?string $reasonCode): bool
    {
        if (static::isTenantUnavailableAnswer($statusCode, $reasonCode)) {
            return false;
        }
        return in_array($statusCode, static::RETRYABLE_STATUS_CODES, true) || ($statusCode === 409 && $reasonCode === DriveServiceConflictException::REASON_OPERATION_IN_PROGRESS);
    }

    /**
     * The service refused this host's credential because it is of kind `TRANSFER` (a transfer proxy's): 403 with
     * `reasonCode` `TRANSFER_CREDENTIAL`; the same on every route, so never sent again
     */
    public static function isTransferCredentialAnswer(int $statusCode, ?string $reasonCode): bool
    {
        return $statusCode === 403 && $reasonCode === DriveServiceUnavailableException::REASON_TRANSFER_CREDENTIAL;
    }

    /** A multi-tenant service's refusal of this host's tenant for a while: 503 with `reasonCode` `TENANT_UNAVAILABLE` */
    public static function isTenantUnavailableAnswer(int $statusCode, ?string $reasonCode): bool
    {
        return $statusCode === 503 && $reasonCode === DriveTenantUnavailableException::REASON_TENANT_UNAVAILABLE;
    }

    /** A `Retry-After` in whole seconds (rounded up, at most a day); null for none, a date or anything that is no number */
    public static function parseRetryAfterSeconds(?string $retryAfter): ?int
    {
        $retryAfter = $retryAfter !== null ? trim($retryAfter) : '';
        if ($retryAfter === '' || !is_numeric($retryAfter)) {
            return null;
        }
        $seconds = (float)$retryAfter;
        if (is_nan($seconds)) {
            return null;
        }
        return (int)max(0.0, min(86400.0, ceil($seconds)));
    }

    protected function waitBeforeRetry(int $attempt, ?string $retryAfter): void
    {
        usleep($this->computeRetryDelayMilliseconds($attempt, $retryAfter) * 1000);
    }

    /**
     * The wait before attempt `$attempt + 1`: the answer's `Retry-After` in seconds (a fraction allowed), else
     * `retryBaseDelayMilliseconds` doubled per attempt; at most {@see self::MAX_RETRY_DELAY_MILLISECONDS}, also for a
     * huge or infinite `Retry-After`; a negative one waits 0
     */
    public function computeRetryDelayMilliseconds(int $attempt, ?string $retryAfter): int
    {
        $retryAfter = $retryAfter !== null ? trim($retryAfter) : null;
        $delayMilliseconds = $retryAfter !== null && is_numeric($retryAfter)
            ? (float)$retryAfter * 1000
            : (float)$this->getSetting('retryBaseDelayMilliseconds', 200) * (2 ** max(0, $attempt - 1));
        // capped as a float: a huge or infinite value (`1e400`) must not wrap around in the cast to int and retry at once
        if (is_nan($delayMilliseconds)) {
            return static::MAX_RETRY_DELAY_MILLISECONDS;
        }
        return (int)max(0.0, min((float)static::MAX_RETRY_DELAY_MILLISECONDS, $delayMilliseconds));
    }

    /**
     * `/api/drive/<path>` for a relative path; full service paths (`/api/drive/…`, `/drive-content/…`, `/healthz`,
     * `/readyz`) stay; an absolute URL gives its path and query
     */
    public static function buildServicePath(string $path): string
    {
        if (preg_match('#^https?://#i', $path) === 1) {
            $urlPath = (string)parse_url($path, PHP_URL_PATH);
            $urlQuery = parse_url($path, PHP_URL_QUERY);
            $path = $urlPath . (is_string($urlQuery) && $urlQuery !== '' ? '?' . $urlQuery : '');
        }
        if (str_starts_with($path, self::API_PREFIX . '/') || $path === self::API_PREFIX || str_starts_with($path, self::CONTENT_PREFIX . '/')
            || in_array($path, ['/healthz', '/readyz'], true)) {
            return $path;
        }
        return self::API_PREFIX . '/' . ltrim($path, '/');
    }

    /**
     * The service path of what a caller passes: a path relative to the service, or an absolute URL the client handed
     * out before (below the service URL or the runner's base URL; the base, its path included, is taken off). The base
     * path of the service URL is put before it again exactly once, in {@see self::buildUrl()}.
     */
    public function resolveServicePath(string $path): string
    {
        if (preg_match('#^https?://#i', $path) !== 1) {
            return static::buildServicePath($path);
        }
        foreach ([$this->getRunnerBaseUrl(), rtrim((string)$this->getSetting('url', ''), '/')] as $baseUrl) {
            if ($baseUrl !== '' && stripos($path, $baseUrl . '/') === 0) {
                return static::buildServicePath(substr($path, strlen($baseUrl)));
            }
        }
        // another origin: its path, without the base path of the service URL when it starts with it
        $urlPath = (string)parse_url($path, PHP_URL_PATH);
        $urlQuery = parse_url($path, PHP_URL_QUERY);
        $basePath = rtrim((string)parse_url((string)$this->getSetting('url', ''), PHP_URL_PATH), '/');
        if ($basePath !== '' && str_starts_with($urlPath, $basePath . '/')) {
            $urlPath = substr($urlPath, strlen($basePath));
        }
        return static::buildServicePath($urlPath . (is_string($urlQuery) && $urlQuery !== '' ? '?' . $urlQuery : ''));
    }

    /**
     * The absolute URL of a path the service answered, for the sandbox runner (staged uploads of I8/I14, a restore
     * grant): `runnerBaseUrl` (env `CLOUDDRIVE_RUNNER_URL`; default the service URL) before the path. The runner
     * calls it with the credential and the working-copy token; sent back through this client it resolves to the
     * service path again. An absolute URL or null stays as it is.
     */
    public function buildRunnerUrl(?string $path): ?string
    {
        if ($path === null || $path === '' || preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }
        return $this->getRunnerBaseUrl() . '/' . ltrim($path, '/');
    }

    /** The base URL the sandbox runner reaches the service at (`runnerBaseUrl`, default the service URL), no trailing slash */
    public function getRunnerBaseUrl(): string
    {
        $runnerBaseUrl = rtrim((string)$this->getSetting('runnerBaseUrl', ''), '/');
        return $runnerBaseUrl !== '' ? $runnerBaseUrl : rtrim((string)$this->getSetting('url', ''), '/');
    }

    /** The absolute URL of a service path at the service URL (the host's own view; for the runner see {@see self::buildRunnerUrl()}) */
    public function buildServiceUrl(?string $path): ?string
    {
        if ($path === null || $path === '' || preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }
        return rtrim((string)$this->getSetting('url', ''), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Distinct positive integer ids, in their first order (ids of nodes, versions, spaces given by a caller)
     *
     * @param array<int|string|null> $ids
     * @return int[]
     */
    public static function normalizePositiveIds(array $ids): array
    {
        $positiveIds = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $positiveIds[$id] = $id;
            }
        }
        return array_values($positiveIds);
    }

    /**
     * The fields of a request body without the null ones and without empty arrays
     *
     * @param array<string|int, mixed> $fields
     * @return array<string|int, mixed>
     */
    public static function removeNullAndEmptyValues(array $fields): array
    {
        $presentFields = [];
        foreach (static::removeNullValues($fields) as $fieldName => $fieldValue) {
            if ($fieldValue !== []) {
                $presentFields[$fieldName] = $fieldValue;
            }
        }
        return $presentFields;
    }

    /**
     * The objects of a serialized set (`{"elements": [...]}`, a JSON object or a list); other elements are left out
     *
     * @return stdClass[]
     */
    public static function findObjectElements(mixed $serializedSet): array
    {
        if ($serializedSet instanceof stdClass && isset($serializedSet->elements)) {
            $serializedSet = $serializedSet->elements;
        }
        if ($serializedSet instanceof stdClass) {
            $serializedSet = get_object_vars($serializedSet);
        }
        $objectElements = [];
        foreach (is_array($serializedSet) ? $serializedSet : [] as $element) {
            if ($element instanceof stdClass) {
                $objectElements[] = $element;
            }
        }
        return $objectElements;
    }

    /**
     * The fields of a request body or query without the null ones (the service takes an absent field as "not given")
     *
     * @param array<string|int, mixed> $fields
     * @return array<string|int, mixed>
     */
    public static function removeNullValues(array $fields): array
    {
        $presentFields = [];
        foreach ($fields as $fieldName => $fieldValue) {
            if ($fieldValue !== null) {
                $presentFields[$fieldName] = $fieldValue;
            }
        }
        return $presentFields;
    }

    /**
     * A message without URLs and without the query of a path: an absolute URL becomes `[url]`, `?…` after a path goes.
     * Transport errors name the URL they called, and token URLs carry the token in the query.
     */
    public static function removeUrlsFromMessage(string $message): string
    {
        $message = (string)preg_replace('#["\']?\b[a-z][a-z0-9+.\-]*://[^\s"\'<>]*["\']?#i', '[url]', $message);
        return (string)preg_replace('#(/[^\s"\'<>?]*)\?[^\s"\'<>]*#', '$1', $message);
    }

    /** @param array<string, mixed> $query */
    protected function buildUrl(string $servicePath, array $query): string
    {
        $baseUrl = rtrim((string)$this->getSetting('url', ''), '/');
        if ($baseUrl === '') {
            throw $this->buildServiceNotConfiguredException('The drive service URL is not configured (' . self::ENVIRONMENT_VARIABLES['url'] . ').');
        }
        foreach ($query as $name => $value) {
            if ($value === null) {
                unset($query[$name]);
            } elseif (is_bool($value)) {
                $query[$name] = $value ? 'true' : 'false';
            }
        }
        $queryString = $query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $baseUrl . $servicePath . $queryString;
    }

    /**
     * The exception of a missing configuration of this host ({@see DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED},
     * nothing was sent): a setup step, not a fault. Its first occurrence per process and message goes to the issues log
     * at WARNING; every occurrence is marked as logged ({@see IssuesLogService::markLogged()}), so the issues capture does
     * not log the uncaught 503 of a host route as CRITICAL on every request.
     */
    protected function buildServiceNotConfiguredException(string $message): DriveServiceUnavailableException
    {
        $exception = DriveServiceUnavailableException::fromServiceAnswer(0, $message, DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED);
        if (!isset(static::$loggedNotConfiguredMessages[$message])) {
            static::$loggedNotConfiguredMessages[$message] = true;
            try {
                /** @var IssuesLogService $issuesLogService */
                $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
                $issuesLogService->logThrowable(
                    $exception,
                    LogLevel::WARNING,
                    ['reasonCode' => DriveServiceUnavailableException::REASON_SERVICE_NOT_CONFIGURED],
                    section: PHP_SAPI === 'cli' ? IssuesLogService::LOG_MESSAGE_SECTION_CLI : IssuesLogService::LOG_MESSAGE_SECTION_HTTP
                );
            } catch (Throwable) {
                // a failing issues log never hides the refusal itself
            }
        }
        IssuesLogService::markLogged($exception);
        return $exception;
    }

    protected function getCredential(): string
    {
        $credential = (string)$this->getSetting('credential', '');
        if ($credential === '') {
            throw $this->buildServiceNotConfiguredException('The drive service API key is not configured (' . self::ENVIRONMENT_VARIABLES['credential'] . ').');
        }
        return $credential;
    }

    /**
     * A value of the drive service: a name of {@see self::ENVIRONMENT_VARIABLES} from its environment variable only
     * (an empty one counts as not set), every other name from `CloudDrive.settings.service`; after
     * {@see self::setSettings()} every name from the replaced settings.
     */
    public function getSetting(string $name, mixed $defaultValue = null): mixed
    {
        if ($this->settings === null) {
            $moduleSettings = Config::get('CloudDrive.settings');
            $this->settings = is_array($moduleSettings) && is_array($moduleSettings['service'] ?? null) ? $moduleSettings['service'] : [];
        }
        if (!$this->settingsAreReplaced && isset(self::ENVIRONMENT_VARIABLES[$name])) {
            $environmentValue = Config::getEnv(self::ENVIRONMENT_VARIABLES[$name]);
            return $environmentValue !== null && $environmentValue !== false && $environmentValue !== '' ? $environmentValue : $defaultValue;
        }
        return $this->settings[$name] ?? $defaultValue;
    }

    /**
     * Replaces `CloudDrive.settings.service` AND the environment variables (tests, a second service): every name, the
     * URL and the API key included, is read from `$settings`.
     *
     * @param array<string, mixed> $settings
     */
    public function setSettings(array $settings): void
    {
        $this->settings = $settings;
        $this->settingsAreReplaced = true;
        $this->driveCallContextSigner = null;
        $this->forgetReadMemo();
    }

    public function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient ??= HttpClient::create($this->buildHttpClientOptions());
    }

    /**
     * The default options of the HTTP client: `extraHeaders` (header name → value, or a JSON object of them) and
     * `extraHeaderEnvironmentVariables` (header name → the environment variable that holds its value, for a secret
     * such as a gateway token) on every call, a client certificate (`clientCertificatePath`/`clientKeyPath` →
     * `local_cert`/`local_pk`) for a gateway that asks for one. Header values are never logged or put in a message.
     *
     * @return array<string, mixed>
     * @throws DriveServiceUnavailableException `extraHeaders` that are no JSON object of strings
     */
    public function buildHttpClientOptions(): array
    {
        $httpClientOptions = [];
        $extraHeaders = $this->getSetting('extraHeaders');
        if (is_string($extraHeaders) && trim($extraHeaders) !== '') {
            $extraHeaders = json_decode($extraHeaders, true);
            if (!is_array($extraHeaders)) {
                throw $this->buildServiceNotConfiguredException('The extra headers of the drive service client (CloudDrive.settings.service.extraHeaders) are no JSON object.');
            }
        }
        if (is_array($extraHeaders) && $extraHeaders !== []) {
            foreach ($extraHeaders as $headerName => $headerValue) {
                if (!is_string($headerName) || !is_scalar($headerValue)) {
                    throw $this->buildServiceNotConfiguredException('The extra headers of the drive service client (CloudDrive.settings.service.extraHeaders) must map header names to strings.');
                }
                $httpClientOptions['headers'][$headerName] = (string)$headerValue;
            }
        }
        $extraHeaderEnvironmentVariables = $this->getSetting('extraHeaderEnvironmentVariables');
        if (is_array($extraHeaderEnvironmentVariables)) {
            foreach ($extraHeaderEnvironmentVariables as $headerName => $environmentVariableName) {
                if (!is_string($headerName) || !is_string($environmentVariableName) || $environmentVariableName === '') {
                    throw $this->buildServiceNotConfiguredException('The extra headers of the drive service client (CloudDrive.settings.service.extraHeaderEnvironmentVariables) must map header names to environment variable names.');
                }
                $headerValue = Config::getEnv($environmentVariableName);
                if ($headerValue === null || $headerValue === false || $headerValue === '') {
                    throw $this->buildServiceNotConfiguredException('The extra header ' . $headerName . ' of the drive service client has no value: set ' . $environmentVariableName . '.');
                }
                $httpClientOptions['headers'][$headerName] = (string)$headerValue;
            }
        }
        $clientCertificatePath = (string)$this->getSetting('clientCertificatePath', '');
        if ($clientCertificatePath !== '') {
            $httpClientOptions['local_cert'] = $clientCertificatePath;
        }
        $clientKeyPath = (string)$this->getSetting('clientKeyPath', '');
        if ($clientKeyPath !== '') {
            $httpClientOptions['local_pk'] = $clientKeyPath;
        }
        return $httpClientOptions;
    }

    public function setHttpClient(?HttpClientInterface $httpClient): void
    {
        $this->httpClient = $httpClient;
    }

    public function getDriveCallContextSigner(): DriveCallContextSigner
    {
        if ($this->driveCallContextSigner === null) {
            $signingKey = (string)$this->getSetting('contextSigningKey', '');
            if ($signingKey === '') {
                throw $this->buildServiceNotConfiguredException('The drive context private key is not configured (' . self::ENVIRONMENT_VARIABLES['contextSigningKey'] . ').');
            }
            $this->driveCallContextSigner = DriveCallContextSigner::fromEncodedKey(
                (string)$this->getSetting('hostId', ''),
                (string)$this->getSetting('contextKeyId', ''),
                $signingKey,
                (int)$this->getSetting('contextLifetimeSeconds', DriveCallContextSigner::DEFAULT_LIFETIME_SECONDS)
            );
        }
        return $this->driveCallContextSigner;
    }

    public function setDriveCallContextSigner(?DriveCallContextSigner $driveCallContextSigner): void
    {
        $this->driveCallContextSigner = $driveCallContextSigner;
    }

    public function getDriveCallContextsService(): DriveCallContextsService
    {
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        return $driveCallContextsService;
    }
}
