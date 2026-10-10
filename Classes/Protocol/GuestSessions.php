<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Protocol;

use Psr\Http\Message\ServerRequestInterface;
use Webconsulting\Poppy\Security\ClientRegistry;
use Webconsulting\Poppy\Security\ProofVerifier;
use Webconsulting\Poppy\Storage\StateStore;

final readonly class GuestSessions
{
    public function __construct(private StateStore $store, private ClientRegistry $clients, private ProofVerifier $proofs) {}

    public function issue(ServerRequestInterface $request, array $body, string $origin, array $allowed): array
    {
        $this->store->prune();
        $this->store->rateLimit('ip:' . ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'), 120);
        if (($body['grant_type'] ?? '') !== 'urn:ietf:params:oauth:grant-type:jwt-bearer') {
            throw new ProtocolError('unsupported_grant_type');
        }
        if (($body['scope'] ?? '') !== '') {
            throw new ProtocolError('invalid_scope');
        }
        if (isset($body['resource']) && $body['resource'] !== $origin . '/poppy/knowledge') {
            throw new ProtocolError('invalid_target');
        }
        if (($body['client_assertion_type'] ?? '') !== 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer') {
            throw new ProtocolError('invalid_client', 401);
        }
        $client = $body['client_id'] ?? '';
        $this->store->rateLimit('client:' . $client);
        $keys = $this->clients->keys($client, $allowed);
        $endpoint = $origin . '/poppy/token';
        $this->proofs->assertion($body['client_assertion'] ?? '', $keys, $client, $endpoint, true);
        $assertion = $this->proofs->assertion($body['assertion'] ?? '', $keys, $client, $endpoint, false);
        $boundKey = $this->proofs->dpop($request->getHeaderLine('DPoP'), 'POST', $endpoint);
        $sessionId = $body['session_id'] ?? '';
        $session = ['client' => $client, 'user' => $assertion['sub'], 'origin' => $origin];
        if ($sessionId !== '') {
            $existing = $this->store->get('session:' . $sessionId);
            if ($existing !== $session) {
                throw new ProtocolError('invalid_session');
            }
        } else {
            $sessionId = 'ses_' . ProofVerifier::base64url(random_bytes(24));
            $this->store->put('session:' . $sessionId, $session, time() + 86400);
        }
        $token = ProofVerifier::base64url(random_bytes(32));
        $this->store->put('token:' . $token, $session + ['session_id' => $sessionId, 'jkt' => $boundKey], time() + 3600);
        return ['access_token' => $token, 'token_type' => 'DPoP', 'expires_in' => 3600,
            'scope' => '', 'session_id' => $sessionId, 'signed_in' => false];
    }

    public function authorize(ServerRequestInterface $request, string $origin, array $allowed): array
    {
        $authorization = $request->getHeaderLine('Authorization');
        if (!preg_match('/^DPoP ([A-Za-z0-9_-]{43})$/iD', $authorization, $matches)
            || isset($request->getQueryParams()['access_token'])) {
            throw new ProtocolError('invalid_token', 401);
        }
        $token = $matches[1];
        $state = $this->store->get('token:' . $token);
        if ($state === null || $state['origin'] !== $origin || !in_array($state['client'], $allowed, true)
            || $this->store->get('session:' . $state['session_id']) === null) {
            throw new ProtocolError('invalid_token', 401);
        }
        $url = $origin . $request->getUri()->getPath();
        try {
            $this->proofs->dpop($request->getHeaderLine('DPoP'), $request->getMethod(), $url, $token, $state['jkt']);
        } catch (ProtocolError) {
            throw new ProtocolError('invalid_dpop_proof', 401);
        }
        $this->store->rateLimit('api:' . $state['client'], 120);
        return $state;
    }

    public function revoke(array $body, string $origin, array $allowed): void
    {
        // Required OAuth endpoint. This profile issues no Account Tokens; RFC 7009 returns 200 for unknown tokens.
        $client = $body['client_id'] ?? '';
        $this->store->rateLimit('revoke:' . $client);
        $keys = $this->clients->keys($client, $allowed);
        if (($body['client_assertion_type'] ?? '') !== 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer') {
            throw new ProtocolError('invalid_client', 401);
        }
        $this->proofs->assertion($body['client_assertion'] ?? '', $keys, $client, $origin . '/poppy/revoke', true);
    }
}
