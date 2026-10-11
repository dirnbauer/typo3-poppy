<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Demo;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;
use Webconsulting\Poppy\Protocol\ProtocolError;
use Webconsulting\Poppy\Security\ProofVerifier;
use Webconsulting\Poppy\Storage\StateStore;

final readonly class Playground
{
    public function __construct(private Identity $identity, private StateStore $store) {}

    public function handle(ServerRequestInterface $request, string $origin): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path === '/poppy/demo/agent.json') {
            return new JsonResponse(['client_id' => $origin . '/poppy/demo/agent.json',
                'client_name' => 'TYPO3 Lab protocol playground', 'jwks_uri' => $origin . '/poppy/demo/jwks.json',
                'token_endpoint_auth_method' => 'private_key_jwt', 'redirect_uris' => []], 200,
                ['Cache-Control' => 'public, max-age=300']);
        }
        if ($path === '/poppy/demo/jwks.json') {
            return new JsonResponse($this->identity->jwks(), 200, ['Cache-Control' => 'public, max-age=300']);
        }
        $this->store->rateLimit('demo-ip:' . ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'), 60);
        $cookie = $request->getCookieParams()['poppy_demo'] ?? '';
        $state = is_string($cookie) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $cookie)
            ? $this->store->get('demo-browser:' . $cookie) : null;
        if ($path === '/poppy/demo/assertions') {
            if ($state === null || $request->getHeaderLine('Origin') !== $origin
                || !hash_equals($state['csrf'], $request->getHeaderLine('X-Poppy-CSRF'))) {
                throw new ProtocolError('invalid_request', 403);
            }
            $this->store->rateLimit('demo-user:' . $state['user'], 30);
            return new JsonResponse($this->identity->assertions($origin, $state['user']), 200,
                ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'"];
        if ($state === null) {
            $cookie = ProofVerifier::base64url(random_bytes(32));
            $state = ['user' => 'usr_' . ProofVerifier::base64url(random_bytes(24)),
                'csrf' => ProofVerifier::base64url(random_bytes(32))];
            $this->store->put('demo-browser:' . $cookie, $state, time() + 3600);
            $headers['Set-Cookie'] = 'poppy_demo=' . $cookie . '; Path=/poppy; Secure; HttpOnly; SameSite=Strict; Max-Age=3600';
        }
        $template = file_get_contents(GeneralUtility::getFileAbsFileName('EXT:poppy/Resources/Private/Playground.html'));
        if ($template === false) { throw new \RuntimeException('Playground template unavailable.'); }
        $config = $request->getAttribute('site')?->getConfiguration()['poppy']['playgroundLinks'] ?? [];
        $links = [];
        foreach (['feature' => '/features/poppy/', 'pi' => '/features/poppy/pi-durable/', 'help' => '/resources/poppy-help/', 'overview' => '/'] as $name => $default) {
            $url = $config[$name] ?? $default;
            $links['{{' . $name . '}}'] = htmlspecialchars(is_string($url) && str_starts_with($url, '/') && !str_starts_with($url, '//') ? $url : $default, ENT_QUOTES, 'UTF-8');
        }
        $html = strtr($template, $links + [
            '{{csrf}}' => htmlspecialchars($state['csrf'], ENT_QUOTES, 'UTF-8'),
            '{{css}}' => PathUtility::getPublicResourceWebPath('EXT:poppy/Resources/Public/Css/playground.css'),
            '{{js}}' => PathUtility::getPublicResourceWebPath('EXT:poppy/Resources/Public/JavaScript/playground.mjs'),
        ]);
        return new HtmlResponse($request->getMethod() === 'HEAD' ? '' : $html, 200, $headers);
    }
}
