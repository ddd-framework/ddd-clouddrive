<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Presentation;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadContentPutRequestDto;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadPartPutRequestDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The upload byte routes of the host (own drives and connected drives): the body is the content of a file and never
 * sets a parameter of the request, whatever it holds and whatever Content-Type arrives. Before, a file holding only a
 * JSON number (`12345`) sent without `application/octet-stream` ended in a TypeError (500), and a JSON object naming
 * `driveBlobId` / `partNumber` overrode the path.
 */
class DriveUploadBytesRequestDtosUnitTest extends TestCase
{
    /** null: no Content-Type header */
    public const array CONTENT_TYPES = ['application/octet-stream', 'application/json', 'text/plain', null];

    public const array FILE_BODIES = [
        'number' => '12345',
        'true' => 'true',
        'string' => '"text"',
        'list' => '[1,2]',
        'object naming the parameters' => '{"driveBlobId": 999, "partNumber": 9, "noCache": true}',
        'empty' => '',
        'binary' => "\x00\x01\xff\xfe{\"driveBlobId\":1}\x89",
    ];

    protected function buildRequest(string $body, ?string $contentType, int $driveBlobId, ?int $partNumber): Request
    {
        $request = Request::create('/uploads/' . $driveBlobId . '/content', 'PUT', [], [], [], $contentType !== null ? ['CONTENT_TYPE' => $contentType] : [], $body);
        if ($contentType === null) {
            $request->headers->remove('Content-Type');
        }
        $request->attributes->set('driveBlobId', $driveBlobId);
        if ($partNumber !== null) {
            $request->attributes->set('partNumber', $partNumber);
        }
        return $request;
    }

    public function testTheContentOfAWholeUploadNeverSetsAParameter(): void
    {
        foreach (static::FILE_BODIES as $bodyName => $body) {
            foreach (static::CONTENT_TYPES as $contentType) {
                $request = $this->buildRequest($body, $contentType, 5, null);
                $requestDto = new DriveUploadContentPutRequestDto();
                $requestDto->setPropertiesFromRequest($request);
                $caseName = $bodyName . ' as ' . ($contentType ?? 'no Content-Type');
                self::assertSame(5, $requestDto->driveBlobId, $caseName);
                self::assertFalse($requestDto->noCache, $caseName);
                self::assertSame($body, stream_get_contents($request->getContent(true)), $caseName . ': the body stays for the stream');
            }
        }
    }

    public function testThePartOfAnUploadNeverSetsAParameter(): void
    {
        foreach (static::FILE_BODIES as $bodyName => $body) {
            foreach (static::CONTENT_TYPES as $contentType) {
                $requestDto = new DriveUploadPartPutRequestDto();
                $requestDto->setPropertiesFromRequest($this->buildRequest($body, $contentType, 5, 2));
                $caseName = $bodyName . ' as ' . ($contentType ?? 'no Content-Type');
                self::assertSame(5, $requestDto->driveBlobId, $caseName);
                self::assertSame(2, $requestDto->partNumber, $caseName . ': the part is the path\'s, not the content\'s');
            }
        }
    }

    public function testBothDtosDeclareARawBody(): void
    {
        self::assertTrue(DriveUploadContentPutRequestDto::hasRawRequestBody());
        self::assertTrue(DriveUploadPartPutRequestDto::hasRawRequestBody());
    }
}
