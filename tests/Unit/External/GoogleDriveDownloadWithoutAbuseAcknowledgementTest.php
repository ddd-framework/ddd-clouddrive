<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\External;

use DDD\Domain\AI\Libs\Connections\Google\GoogleDriveWorkspaceClient;
use DDD\Domain\AI\Services\Connections\Adapters\Google\GoogleAgentConnectionAdapter;
use DDD\Domain\CloudDrive\Services\AI\External\ExternalDriveProviderMalwareScansService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * The declaration of the Google Drive adapter ({@see ExternalDriveProviderMalwareScansService::DECLARATIONS_BY_ADAPTER_CLASS})
 * holds only while its downloads never send `acknowledgeAbuse=true`: Google refuses a file it flagged as malware unless
 * that flag is sent, so a copy released on Google's verdict is one Google did not flag. Asserted here on the requests
 * the adapter's Drive client makes, for a binary file and for the export of a native document.
 */
class GoogleDriveDownloadWithoutAbuseAcknowledgementTest extends TestCase
{
    /** @var array<int, array{request: RequestInterface}> */
    protected array $sentRequests = [];

    public function testABinaryDownloadNeverSendsAcknowledgeAbuse(): void
    {
        $driveWorkspaceClient = $this->buildClient([
            new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['id' => 'file-1', 'name' => 'minutes.pdf', 'mimeType' => 'application/pdf', 'size' => '15', 'headRevisionId' => 'r1'])),
            new Response(200, ['Content-Type' => 'application/pdf'], "%PDF-1.4\nminutes"),
        ]);

        $driveDownload = $driveWorkspaceClient->downloadDriveItem('file-1', null, 1048576);

        self::assertSame("%PDF-1.4\nminutes", $driveDownload->content);
        $mediaRequest = $this->sentRequests[1]['request'];
        parse_str($mediaRequest->getUri()->getQuery(), $mediaQuery);
        self::assertSame('media', $mediaQuery['alt'] ?? null, 'the download of the bytes');
        $this->assertNoRequestAcknowledgesAbuse();
    }

    public function testTheExportOfANativeDocumentNeverSendsAcknowledgeAbuse(): void
    {
        $driveWorkspaceClient = $this->buildClient([
            new Response(200, ['Content-Type' => 'application/json'], (string)json_encode(['id' => 'sheet-1', 'name' => 'Budget', 'mimeType' => 'application/vnd.google-apps.spreadsheet', 'version' => '4'])),
            new Response(200, ['Content-Type' => 'text/csv'], "a,b\n1,2\n"),
        ]);

        $driveWorkspaceClient->downloadDriveItem('sheet-1', 'text/csv', 1048576);

        self::assertStringEndsWith('/files/sheet-1/export', $this->sentRequests[1]['request']->getUri()->getPath());
        $this->assertNoRequestAcknowledgesAbuse();
    }

    public function testTheDeclarationNamesTheAdapterWhoseRequestsAreCheckedHere(): void
    {
        self::assertArrayHasKey(GoogleAgentConnectionAdapter::class, ExternalDriveProviderMalwareScansService::DECLARATIONS_BY_ADAPTER_CLASS);
        self::assertSame(104857600, ExternalDriveProviderMalwareScansService::DECLARATIONS_BY_ADAPTER_CLASS[GoogleAgentConnectionAdapter::class], 'Google Drive checks files up to 100 MB');
    }

    protected function assertNoRequestAcknowledgesAbuse(): void
    {
        self::assertNotEmpty($this->sentRequests);
        foreach ($this->sentRequests as $sentRequest) {
            $uri = (string)$sentRequest['request']->getUri();
            self::assertStringNotContainsStringIgnoringCase('acknowledgeAbuse', $uri, 'a download overriding Google\'s malware refusal: ' . $uri);
            self::assertStringNotContainsStringIgnoringCase('acknowledgeAbuse', (string)$sentRequest['request']->getBody());
        }
    }

    /** @param Response[] $responses */
    protected function buildClient(array $responses): GoogleDriveWorkspaceClient
    {
        $this->sentRequests = [];
        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::history($this->sentRequests));
        return new GoogleDriveWorkspaceClient(new Client(['handler' => $handlerStack]));
    }
}
