<?php

declare(strict_types=1);

/*
 * A stand-in for clamd in the tests (php fake-clamd.php <mode> <recordFile> [versionReply] [port]): listens on
 * 127.0.0.1 on the given or a free port, prints the port, and answers PING, VERSION and INSTREAM the way clamd does. Each INSTREAM run appends a
 * JSON line to <recordFile> (bytes, chunk count, largest chunk, SHA-256 of what arrived).
 *
 * Modes: ok, found, limits, scantime (MaxScanTime finding), error, by-content (FOUND for bytes holding EICAR), stream-limit (answers "INSTREAM size
 * limit exceeded" after 16 bytes and closes), silent (never answers).
 */

[$scriptName, $mode, $recordFile] = $argv + [null, 'ok', '/dev/null'];
$versionReply = ($argv[3] ?? '') !== '' ? $argv[3] : 'ClamAV 1.4.1/27470/' . gmdate('D M j H:i:s Y');
$port = (int)($argv[4] ?? 0);

$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errorNumber, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "no socket: {$errorMessage}\n");
    exit(1);
}
$serverName = stream_socket_get_name($server, false);
echo substr((string)$serverName, strrpos((string)$serverName, ':') + 1) . "\n";
flush();

$readExactly = static function ($connection, int $length): ?string {
    $bytes = '';
    while (strlen($bytes) < $length) {
        $piece = fread($connection, $length - strlen($bytes));
        if ($piece === false || $piece === '') {
            return null;
        }
        $bytes .= $piece;
    }
    return $bytes;
};

while (true) {
    $connection = @stream_socket_accept($server, 60);
    if ($connection === false) {
        continue;
    }
    $command = '';
    while (!str_ends_with($command, "\0")) {
        $byte = fread($connection, 1);
        if ($byte === false || $byte === '') {
            break;
        }
        $command .= $byte;
    }
    if ($command === "zPING\0") {
        fwrite($connection, "PONG\0");
    } elseif ($command === "zVERSION\0") {
        fwrite($connection, $versionReply . "\0");
    } elseif ($command === "zINSTREAM\0") {
        $hashContext = hash_init('sha256');
        $receivedBytes = 0;
        $chunkCount = 0;
        $largestChunk = 0;
        $content = '';
        $isCut = false;
        while (true) {
            $lengthBytes = $readExactly($connection, 4);
            if ($lengthBytes === null) {
                break;
            }
            $length = unpack('N', $lengthBytes)[1];
            if ($length === 0) {
                break;
            }
            $chunk = $readExactly($connection, $length);
            if ($chunk === null) {
                break;
            }
            hash_update($hashContext, $chunk);
            $receivedBytes += $length;
            $chunkCount++;
            $largestChunk = max($largestChunk, $length);
            if (strlen($content) < 65536) {
                $content .= $chunk;
            }
            if ($mode === 'stream-limit' && $receivedBytes > 16) {
                $isCut = true;
                break;
            }
        }
        file_put_contents($recordFile, json_encode(['bytes' => $receivedBytes, 'chunks' => $chunkCount, 'largestChunk' => $largestChunk, 'sha256' => hash_final($hashContext)]) . "\n", FILE_APPEND);
        $reply = match (true) {
            $isCut => 'INSTREAM size limit exceeded. ERROR',
            $mode === 'found' => 'stream: Eicar-Signature FOUND',
            $mode === 'limits' => 'stream: Heuristics.Limits.Exceeded.MaxFileSize FOUND',
            $mode === 'scantime' => 'stream: Heuristics.Limits.Exceeded.MaxScanTime FOUND',
            $mode === 'error' => 'stream: Can\'t allocate memory ERROR',
            $mode === 'by-content' => str_contains($content, 'EICAR') ? 'stream: Eicar-Signature FOUND' : 'stream: OK',
            $mode === 'silent' => null,
            default => 'stream: OK',
        };
        if ($reply === null) {
            sleep(5);
        } else {
            fwrite($connection, $reply . "\0");
        }
    }
    fclose($connection);
}
