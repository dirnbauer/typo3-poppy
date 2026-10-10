<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Security;

use TYPO3\CMS\Core\Http\RequestFactory;
use Webconsulting\Poppy\Protocol\ProtocolError;

final readonly class ClientRegistry
{
    public function __construct(private RequestFactory $http) {}

    public function keys(string $client, array $allowed): array
    {
        if (!in_array($client, $allowed, true) || !self::https($client)) {
            throw new ProtocolError('invalid_client', 401);
        }
        try {
            // Only administrator-registered URLs are fetched, never arbitrary caller URLs.
            $metadata = $this->fetch($client);
            $jwksUri = $metadata['jwks_uri'] ?? '';
            if (($metadata['client_id'] ?? '') !== $client || !is_string($jwksUri) || !self::https($jwksUri)
                || parse_url($jwksUri, PHP_URL_HOST) !== parse_url($client, PHP_URL_HOST)
                || ($metadata['token_endpoint_auth_method'] ?? '') !== 'private_key_jwt') {
                throw new \UnexpectedValueException('Invalid client metadata.');
            }
            foreach ($metadata['redirect_uris'] ?? [] as $redirect) {
                if (!is_string($redirect) || !self::https($redirect)
                    || parse_url($redirect, PHP_URL_HOST) !== parse_url($client, PHP_URL_HOST)) {
                    throw new \UnexpectedValueException('Invalid redirect URI.');
                }
            }
            $jwks = $this->fetch($jwksUri);
            if (!is_array($jwks['keys'] ?? null) || count($jwks['keys']) < 1 || count($jwks['keys']) > 10) {
                throw new \UnexpectedValueException('Invalid key set.');
            }
            foreach ($jwks['keys'] as $jwk) {
                ProofVerifier::publicKey($jwk);
                if (!is_string($jwk['kid'] ?? null) || $jwk['kid'] === '') {
                    throw new \UnexpectedValueException('Missing key identifier.');
                }
            }
            return $jwks;
        } catch (\Throwable) {
            throw new ProtocolError('invalid_client', 401);
        }
    }

    private function fetch(string $url): array
    {
        $response = $this->http->request($url, 'GET', [
            'allow_redirects' => false, 'timeout' => 5, 'connect_timeout' => 3,
            'headers' => ['Accept' => 'application/json'], 'http_errors' => false,
            'stream' => true,
        ]);
        $json = $response->getBody()->read(65537);
        if ($response->getStatusCode() !== 200 || strlen($json) > 65536) {
            throw new \UnexpectedValueException('Client document unavailable.');
        }
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    public static function https(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_HOST) !== null
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null
            && parse_url($url, PHP_URL_FRAGMENT) === null;
    }
}
