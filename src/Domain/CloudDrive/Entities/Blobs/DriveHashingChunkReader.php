<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Blobs;

use HashContext;

/**
 * One pass over a stored object's chunks that hashes them (SHA-256), counts their bytes and keeps the first bytes for
 * the type rules, while the chunks go on to a consumer (a streaming scanner). A working object of one ingest: never
 * serialised or returned.
 */
class DriveHashingChunkReader
{
    /** @var string The first bytes of the object (at most {@see $headByteLimit}) */
    public string $headBytes = '';

    /** @var int The bytes read so far */
    public int $readBytes = 0;

    protected HashContext $hashContext;

    /**
     * @param iterable<string> $storedChunks
     */
    public function __construct(protected iterable $storedChunks, protected int $headByteLimit)
    {
        $this->hashContext = hash_init('sha256');
    }

    /**
     * The chunks as they are read, each hashed, counted and the head kept.
     *
     * @return \Generator<string>
     */
    public function readChunks(): \Generator
    {
        foreach ($this->storedChunks as $storedChunk) {
            hash_update($this->hashContext, $storedChunk);
            $this->readBytes += strlen($storedChunk);
            if (strlen($this->headBytes) < $this->headByteLimit) {
                $this->headBytes .= substr($storedChunk, 0, $this->headByteLimit - strlen($this->headBytes));
            }
            yield $storedChunk;
        }
    }

    /** Reads what the consumer left unread, so the hash covers the whole object */
    public function readToEnd(\Generator $chunks): void
    {
        while ($chunks->valid()) {
            $chunks->next();
        }
    }

    /** The SHA-256 of everything read (call once, after the last chunk) */
    public function findSha256(): string
    {
        return hash_final($this->hashContext);
    }
}
