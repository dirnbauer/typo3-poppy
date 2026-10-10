<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Protocol;

final class Documents
{
    public static function discovery(string $origin, string $name): array
    {
        return ['protocol_version' => '0.1', 'organization' => [
            'name' => $name, 'domain' => parse_url($origin, PHP_URL_HOST),
        ], 'auth' => ['issuer' => $origin], 'web' => new \stdClass(), 'apis' => [[
            'type' => 'openapi', 'url' => $origin . '/poppy/openapi.json',
            'description' => 'Read published TYPO3 explanations. Guest sessions only; no account access or content changes.',
        ]]];
    }

    public static function oauth(string $origin): array
    {
        return ['issuer' => $origin, 'poppy_domains' => [parse_url($origin, PHP_URL_HOST)],
            'token_endpoint' => $origin . '/poppy/token', 'revocation_endpoint' => $origin . '/poppy/revoke',
            'grant_types_supported' => ['urn:ietf:params:oauth:grant-type:jwt-bearer'],
            'token_endpoint_auth_methods_supported' => ['private_key_jwt'],
            'token_endpoint_auth_signing_alg_values_supported' => ['ES256', 'RS256'],
            'dpop_signing_alg_values_supported' => ['ES256', 'RS256'], 'scopes_supported' => []];
    }

    public static function openapi(string $origin, array $topics): array
    {
        $error = ['description' => 'Protocol error', 'content' => ['application/json' => ['schema' => [
            'type' => 'object', 'required' => ['error'], 'properties' => ['error' => ['type' => 'string']],
        ]]]];
        return ['openapi' => '3.1.0', 'info' => ['title' => 'TYPO3 Poppy published knowledge', 'version' => '0.1.0'],
            'servers' => [['url' => $origin]], 'paths' => ['/poppy/knowledge' => ['get' => [
                'operationId' => 'readPublishedKnowledge', 'summary' => 'Read a published explanation and its source URL',
                'security' => [['DPoPSession' => []]],
                'parameters' => [
                    ['name' => 'topic', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string', 'enum' => $topics]],
                    ['name' => 'DPoP', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'],
                        'description' => 'RFC 9449 proof bound to this HTTP method, URL and Session Token.'],
                ], 'responses' => ['200' => ['description' => 'Public CMS text', 'content' => ['application/json' => ['schema' => [
                    'type' => 'object', 'required' => ['title', 'answer', 'source', 'language', 'signed_in'], 'properties' => [
                        'title' => ['type' => 'string'], 'answer' => ['type' => 'string'],
                        'source' => ['type' => 'string', 'format' => 'uri'], 'language' => ['type' => 'string'],
                        'signed_in' => ['type' => 'boolean', 'const' => false],
                    ],
                ]]]], '400' => $error, '401' => $error, '404' => $error, '429' => $error],
            ]]], 'components' => ['securitySchemes' => ['DPoPSession' => [
                'type' => 'http', 'scheme' => 'DPoP', 'description' => 'Guest Session Token from the discovered token endpoint.',
            ]]]];
    }
}
