<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDrive\Unit\Foundation;

use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Services\Remote\DriveCallContextSigner;
use PHPUnit\Framework\TestCase;

class DriveCallContextSignerTest extends TestCase
{
    public function testTheJwsIsAnEd25519SignatureOverHeaderAndPayloadBoundToTheCall(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $driveCallContextSigner = DriveCallContextSigner::fromEncodedKey('host-test', 'key-1', base64_encode(sodium_crypto_sign_secretkey($keyPair)), 45);
        $jws = $driveCallContextSigner->sign(DriveCallContext::forSystem('sandbox'), 'post', '/api/drive/spaces/12/folders?x=1', 1_700_000_000);
        [$encodedHeader, $encodedPayload, $encodedSignature] = explode('.', $jws);
        $signature = base64_decode(strtr($encodedSignature, '-_', '+/'));
        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, $encodedHeader . '.' . $encodedPayload, sodium_crypto_sign_publickey($keyPair)));
        $header = json_decode((string)base64_decode(strtr($encodedHeader, '-_', '+/')), true);
        $this->assertSame(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'key-1'], $header);
        $payload = DriveCallContextSigner::decodePayload($jws);
        $this->assertSame('host-test', $payload['iss']);
        $this->assertSame('clouddrive-service', $payload['aud']);
        $this->assertSame(45, $payload['exp'] - $payload['iat']);
        $this->assertSame(32, strlen($payload['jti']));
        $this->assertSame(hash('sha256', 'POST /api/drive/spaces/12/folders'), $payload['cb']);
        $this->assertSame('system:sandbox', $payload['principalKey']);
        $this->assertSame(sodium_crypto_sign_publickey($keyPair), $driveCallContextSigner->getPublicKey());
    }

    public function testTheLifetimeIsCappedAt60SecondsAndTheCallPathIsPercentDecoded(): void
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $driveCallContextSigner = DriveCallContextSigner::fromEncodedKey('h', 'k', rtrim(strtr(base64_encode($seed), '+/', '-_'), '='), 600);
        $payload = DriveCallContextSigner::decodePayload($driveCallContextSigner->sign(new DriveCallContext(), 'PUT', '/api/drive/system/spaces/keys/world%3A12%3Afiles'));
        $this->assertSame(60, $payload['exp'] - $payload['iat']);
        $this->assertSame(hash('sha256', 'PUT /api/drive/system/spaces/keys/world:12:files'), $payload['cb']);
    }

    public function testAKeyOfTheWrongLengthIsRefused(): void
    {
        $this->expectException(\DDD\Infrastructure\Exceptions\InternalErrorException::class);
        DriveCallContextSigner::fromEncodedKey('h', 'k', base64_encode('too short'));
    }
}
