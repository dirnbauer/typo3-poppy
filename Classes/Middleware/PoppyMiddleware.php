<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\Entity\Site;
use Webconsulting\Poppy\Content\PublishedKnowledge;
use Webconsulting\Poppy\Demo\Playground;
use Webconsulting\Poppy\Protocol\Documents;
use Webconsulting\Poppy\Protocol\GuestSessions;
use Webconsulting\Poppy\Protocol\ProtocolError;
use Webconsulting\Poppy\Security\ClientRegistry;

final readonly class PoppyMiddleware implements MiddlewareInterface
{
    private const ROUTES = [
        '/.well-known/poppy.json' => 'GET', '/.well-known/oauth-authorization-server/poppy' => 'GET',
        '/poppy/openapi.json' => 'GET', '/poppy/token' => 'POST', '/poppy/revoke' => 'POST', '/poppy/knowledge' => 'GET',
        '/poppy/demo' => 'GET', '/poppy/demo/agent.json' => 'GET', '/poppy/demo/jwks.json' => 'GET',
        '/poppy/demo/assertions' => 'POST',
    ];

    public function __construct(private GuestSessions $sessions, private PublishedKnowledge $knowledge, private Playground $playground) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $site = $request->getAttribute('site');
        if (!isset(self::ROUTES[$path]) || !$site instanceof Site) {
            return $handler->handle($request);
        }
        $config = $site->getConfiguration()['poppy'] ?? [];
        if (($config['enabled'] ?? false) !== true) {
            return $handler->handle($request);
        }
        $origin = rtrim((string)$site->getBase(), '/');
        // The draft's discovery file is domain-wide. One enabled, canonical root site owns it.
        if (!ClientRegistry::https($origin) || !in_array(parse_url($origin, PHP_URL_PATH), [null, ''], true)
            || $request->getUri()->getHost() !== parse_url($origin, PHP_URL_HOST)
            || $request->getUri()->getScheme() !== 'https') {
            return new JsonResponse(['error' => 'invalid_origin'], 400, ['Cache-Control' => 'no-store']);
        }
        $allowed = $config['allowedClients'] ?? [];
        if (($config['playground'] ?? false) === true) {
            $allowed[] = $origin . '/poppy/demo/agent.json';
        } elseif (str_starts_with($path, '/poppy/demo')) {
            return $handler->handle($request);
        }
        $sources = $config['sources'] ?? [];
        try {
            $method = $request->getMethod();
            if ($method !== self::ROUTES[$path] && !($method === 'HEAD' && self::ROUTES[$path] === 'GET')) {
                return new JsonResponse(['error' => 'method_not_allowed'], 405, [
                    'Allow' => self::ROUTES[$path] === 'GET' ? 'GET, HEAD' : 'POST', 'Cache-Control' => 'no-store',
                ]);
            }
            if (str_starts_with($path, '/poppy/demo')) {
                return $this->playground->handle($request, $origin);
            }
            $body = $method === 'POST' ? self::form($request) : [];
            $data = match ($path) {
                '/.well-known/poppy.json' => Documents::discovery($origin, $config['organizationName'] ?? $site->getIdentifier()),
                '/.well-known/oauth-authorization-server/poppy' => Documents::oauth($origin),
                '/poppy/openapi.json' => Documents::openapi($origin, array_keys($sources)),
                '/poppy/token' => $this->sessions->issue($request, $body, $origin, $allowed),
                '/poppy/revoke' => $this->revoke($body, $origin, $allowed),
                '/poppy/knowledge' => $this->read($request, $site, $origin, $allowed, $sources),
                default => throw new ProtocolError('not_found', 404),
            };
            $public = in_array($path, ['/.well-known/poppy.json', '/.well-known/oauth-authorization-server/poppy', '/poppy/openapi.json'], true);
            $response = new JsonResponse($data, 200, [
                'Cache-Control' => $public ? 'public, max-age=300' : 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
            if ($method === 'HEAD') {
                $response->getBody()->rewind();
                return $response->withBody(new \TYPO3\CMS\Core\Http\Stream('php://temp', 'rw'));
            }
            return $response;
        } catch (ProtocolError $error) {
            $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
            if (in_array($error->error, ['invalid_token', 'invalid_dpop_proof'], true)) {
                $headers['WWW-Authenticate'] = 'DPoP error="' . $error->error . '"';
            }
            if ($error->status === 429) {
                $headers['Retry-After'] = '60';
            }
            return new JsonResponse(['error' => $error->error], $error->status, $headers);
        }
    }

    /**
     * @param list<string> $allowed
     * @param array<string, array<string, string>> $sources
     * @return array<string, mixed>
     */
    private function read(ServerRequestInterface $request, Site $site, string $origin, array $allowed, array $sources): array
    {
        $this->sessions->authorize($request, $origin, $allowed);
        $topic = $request->getQueryParams()['topic'] ?? '';
        if (!is_string($topic) || !isset($sources[$topic])) {
            throw new ProtocolError('not_found', 404);
        }
        return $this->knowledge->read($site, $sources[$topic]);
    }

    /** @param array<string, string> $body
     * @param list<string> $allowed
     * @return array<never, never>
     */
    private function revoke(array $body, string $origin, array $allowed): array
    {
        $this->sessions->revoke($body, $origin, $allowed);
        return [];
    }

    /** @return array<array-key, string> */
    private static function form(ServerRequestInterface $request): array
    {
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/x-www-form-urlencoded') {
            throw new ProtocolError('invalid_request', 415);
        }
        $raw = $request->getBody()->read(32769);
        if (strlen($raw) > 32768) {
            throw new ProtocolError('invalid_request', 413);
        }
        parse_str($raw, $body);
        foreach ($body as $value) {
            if (!is_string($value)) {
                throw new ProtocolError('invalid_request');
            }
        }
        return $body;
    }
}
