<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The body of a drive service answer passed on to the reader chunk by chunk (the callback of the host's
 * `StreamedResponse`, E4 streamed delivery); without a body (HEAD, 304) the service answer is cancelled
 */
#[Exclude]
class DriveServiceBodyStream
{
    public function __construct(
        protected ResponseInterface $serviceResponse,
        protected HttpClientInterface $httpClient,
        protected bool $hasBody
    ) {
    }

    public function __invoke(): void
    {
        if (!$this->hasBody) {
            $this->serviceResponse->cancel();
            return;
        }
        foreach ($this->httpClient->stream($this->serviceResponse) as $chunk) {
            $chunkContent = $chunk->getContent();
            if ($chunkContent !== '') {
                echo $chunkContent;
                flush();
            }
        }
    }
}
