<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Security;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Webconsulting\Poppy\Protocol\ProtocolError;
use Webconsulting\Poppy\Storage\StateStore;

final readonly class ProofVerifier
{
    public function __construct(private StateStore $store) {}

    public static function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function publicKey(array $jwk): \Firebase\JWT\Key
    {
        if (array_intersect(['d', 'p', 'q', 'dp', 'dq', 'qi', 'k', 'oth'], array_keys($jwk)) !== []) {
            throw new \UnexpectedValueException('Only public asymmetric keys are accepted.');
        }
        $alg = $jwk['alg'] ?? null;
        if (!(($alg === 'RS256' && ($jwk['kty'] ?? '') === 'RSA')
            || ($alg === 'ES256' && ($jwk['kty'] ?? '') === 'EC' && ($jwk['crv'] ?? '') === 'P-256'))) {
            throw new \UnexpectedValueException('Expected RS256 or ES256 public key.');
        }
        return JWK::parseKey($jwk);
    }

    public function assertion(string $jwt, array $jwks, string $client, string $audience, bool $isClient): array
    {
        $error = $isClient ? 'invalid_client' : 'invalid_grant';
        try {
            $keys = [];
            foreach ($jwks['keys'] ?? [] as $jwk) {
                $keys[(string)$jwk['kid']] = self::publicKey($jwk);
            }
            $header = new \stdClass();
            $claims = (array)JWT::decode($jwt, $keys, $header);
            $now = time();
            if (($claims['iss'] ?? '') !== $client || ($claims['aud'] ?? '') !== $audience
                || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
                || ($isClient && $claims['sub'] !== $client)
                || !in_array($header->typ ?? 'JWT', ['JWT', 'poppy-session+jwt'], true)
                || !is_int($claims['iat'] ?? null) || !is_int($claims['exp'] ?? null)
                || $claims['iat'] < $now - 120 || $claims['iat'] > $now
                || $claims['exp'] <= $now || $claims['exp'] > $claims['iat'] + 120
                || !is_string($claims['jti'] ?? null) || strlen($claims['jti']) < 22 || strlen($claims['jti']) > 255) {
                throw new \UnexpectedValueException('Invalid assertion claims.');
            }
            $this->store->claim($client . ':' . $claims['jti'], $claims['exp'] + 1, $error);
            return $claims;
        } catch (\Throwable) {
            throw new ProtocolError($error, $isClient ? 401 : 400);
        }
    }

    public function dpop(string $jwt, string $method, string $url, ?string $token = null, ?string $boundKey = null): string
    {
        try {
            if (strlen($jwt) > 16384 || count(explode('.', $jwt)) !== 3) {
                throw new \UnexpectedValueException('Invalid proof.');
            }
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true, 8, JSON_THROW_ON_ERROR);
            $jwk = $header['jwk'] ?? [];
            $key = self::publicKey($jwk + ['alg' => $header['alg'] ?? '']);
            $claims = (array)JWT::decode($jwt, $key);
            $thumbprint = self::thumbprint($jwk);
            if (($header['typ'] ?? '') !== 'dpop+jwt' || ($claims['htm'] ?? '') !== $method
                || ($claims['htu'] ?? '') !== $url || !is_int($claims['iat'] ?? null)
                || abs(time() - $claims['iat']) > 60
                || !is_string($claims['jti'] ?? null) || strlen($claims['jti']) < 16 || strlen($claims['jti']) > 255
                || ($token === null && array_key_exists('ath', $claims))
                || ($boundKey !== null && !hash_equals($boundKey, $thumbprint))
                || ($token !== null && (!is_string($claims['ath'] ?? null)
                    || !hash_equals(self::base64url(hash('sha256', $token, true)), $claims['ath'])))) {
                throw new \UnexpectedValueException('Invalid proof claims.');
            }
            $this->store->claim($thumbprint . ':' . $claims['jti'], time() + 121, 'invalid_dpop_proof');
            return $thumbprint;
        } catch (\Throwable) {
            throw new ProtocolError('invalid_dpop_proof');
        }
    }

    public static function thumbprint(array $jwk): string
    {
        $fields = match ($jwk['kty'] ?? '') {
            'RSA' => ['e', 'kty', 'n'],
            'EC' => ['crv', 'kty', 'x', 'y'],
            default => throw new \UnexpectedValueException('Unsupported key type.'),
        };
        $canonical = [];
        foreach ($fields as $field) {
            if (!is_string($jwk[$field] ?? null) || $jwk[$field] === '') {
                throw new \UnexpectedValueException('Missing JWK field.');
            }
            $canonical[$field] = $jwk[$field];
        }
        return self::base64url(hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true));
    }
}
