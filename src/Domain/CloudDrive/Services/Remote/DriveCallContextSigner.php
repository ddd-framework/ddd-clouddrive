<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Remote;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use DDD\Domain\CloudDrive\Entities\Contexts\DriveCallContext;
use DDD\Infrastructure\Exceptions\InternalErrorException;

/**
 * Signs a call context as a compact JWS: `alg` EdDSA (Ed25519, ext-sodium), `kid` of the host's key,
 * `iss` the host deployment, `aud` `clouddrive-service`, at most 60 s, a random `jti`, and `cb`, the hash of the one
 * call that carries it ({@see self::hashOfCall()}).
 */
#[Exclude]
class DriveCallContextSigner
{
    public const string AUDIENCE = 'clouddrive-service';

    public const int DEFAULT_LIFETIME_SECONDS = 30;

    public const int MAX_LIFETIME_SECONDS = 60;

    /**
     * @param string $secretKey the Ed25519 secret key (64 bytes, as `sodium_crypto_sign_secretkey()` returns it)
     */
    public function __construct(
        public readonly string $hostId,
        public readonly string $keyId,
        protected readonly string $secretKey,
        public readonly int $lifetimeSeconds = self::DEFAULT_LIFETIME_SECONDS
    ) {
    }

    /**
     * A signer from the base64 (standard or URL alphabet) of a 64-byte secret key or a 32-byte seed
     *
     * @throws InternalErrorException
     */
    public static function fromEncodedKey(string $hostId, string $keyId, string $encodedKey, int $lifetimeSeconds = self::DEFAULT_LIFETIME_SECONDS): static
    {
        $keyBytes = base64_decode(strtr(trim($encodedKey), '-_', '+/'), true);
        if ($keyBytes === false) {
            throw new InternalErrorException('The drive context signing key is not base64.');
        }
        if (strlen($keyBytes) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $keyBytes = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($keyBytes));
        }
        if (strlen($keyBytes) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InternalErrorException('The drive context signing key must be an Ed25519 secret key (64 bytes) or seed (32 bytes).');
        }
        return new static($hostId, $keyId, $keyBytes, $lifetimeSeconds);
    }

    /** The canonical call of `cb`: method in upper case, a space, the percent-decoded path from the service's root, no query */
    public static function canonicalCall(string $method, string $path): string
    {
        $pathOnly = (string)(parse_url($path, PHP_URL_PATH) ?? $path);
        return strtoupper($method) . ' ' . rawurldecode($pathOnly);
    }

    public static function hashOfCall(string $method, string $path): string
    {
        return hash('sha256', static::canonicalCall($method, $path));
    }

    /** The JWS of `$driveCallContext` for the call `$method $path` */
    public function sign(DriveCallContext $driveCallContext, string $method, string $path, ?int $issuedAt = null): string
    {
        $issuedAt ??= time();
        $lifetimeSeconds = max(1, min(self::MAX_LIFETIME_SECONDS, $this->lifetimeSeconds));
        $header = ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $this->keyId];
        $payload = [
            'iss' => $this->hostId,
            'aud' => self::AUDIENCE,
            'iat' => $issuedAt,
            'exp' => $issuedAt + $lifetimeSeconds,
            'jti' => bin2hex(random_bytes(16)),
            'cb' => static::hashOfCall($method, $path),
            ...$driveCallContext->toClaims(),
        ];
        $signingInput = static::encodeBase64Url((string)json_encode($header, JSON_UNESCAPED_SLASHES))
            . '.' . static::encodeBase64Url((string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $signingInput . '.' . static::encodeBase64Url(sodium_crypto_sign_detached($signingInput, $this->secretKey));
    }

    /** The public key that belongs to the secret key (for the service's `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`) */
    public function getPublicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey);
    }

    public static function encodeBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array<string, mixed>|null the payload of a JWS (no check of the signature) */
    public static function decodePayload(string $jws): ?array
    {
        $parts = explode('.', $jws);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
        return is_array($payload) ? $payload : null;
    }
}
