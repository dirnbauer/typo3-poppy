# Poppy for TYPO3

Personal Agent Protocol **draft 0.1**, published 9 October 2026, implemented as a standalone TYPO3 14.3 extension. This first release implements the **signed-out knowledge profile**: discovery, verified guest sessions and a read-only OpenAPI content API. It is experimental and does not claim full protocol conformance.

Protocol: <https://personalagentprotocol.org/docs/spec> · Announcement: <https://sierra.ai/blog/poppy>

## Install

PHP 8.4+, TYPO3 14.3+, OpenSSL and a shared TYPO3 database are required.

```sh
composer config repositories.poppy git git@gitlab.webconsulting.at:extensions/typo3-poppy.git
composer require webconsulting/typo3-poppy:^0.2
vendor/bin/typo3 extension:setup --extension=poppy
vendor/bin/typo3 cache:flush
```

The GitLab repository is private. Composer/deployment needs an SSH identity with repository read access. Never commit credentials. In DDEV, authenticate the SSH agent before installing; the lab also supports its normal development link (`Build/Scripts/lab-link.sh webconsulting/typo3-poppy`).

Enable on exactly one **canonical domain root site** (`base` must be HTTPS with no path). The well-known document is domain-wide; path-based child sites and language prefixes do not get their own discovery files. Disabled sites pass through without changing routing.

```yaml
poppy:
  enabled: true
  organizationName: 'My TYPO3 website'
  allowedClients:
    - 'https://my-personal-agent.example/agent.json'
  sources:
    poppy:
      slug: /features/poppy
      header: 'What TYPO3 Lab says'
    pi-durable:
      slug: /features/poppy/pi-durable
      header: 'What TYPO3 Lab says'
```

`allowedClients` defaults to an empty list. Only exact administrator-registered HTTPS metadata URLs are fetched. Metadata must declare the exact `client_id`, a same-host HTTPS `jwks_uri`, public ES256 or RS256 keys with `kid` and `alg`, and `token_endpoint_auth_method: private_key_jwt`. Redirect URIs, if listed, must also use HTTPS on that host. No caller-supplied arbitrary URLs are fetched. TLS verification stays enabled and metadata redirects are rejected. Refresh signing keys by changing the hosted JWKS; keys are fetched for each authentication.

## Endpoints

| URL | Purpose |
| --- | --- |
| `/.well-known/poppy.json` | Draft discovery: organisation, issuer, website and OpenAPI channel |
| `/.well-known/oauth-authorization-server/poppy` | RFC 8414 metadata for issuer `https://your-host/poppy` |
| `/poppy/openapi.json` | OpenAPI 3.1 topic API and DPoP contract |
| `/poppy/token` | POST form: JWT bearer grant, independent client and user assertions, DPoP proof |
| `/poppy/knowledge?topic=poppy` | GET with `Authorization: DPoP …` and a fresh `DPoP` proof |
| `/poppy/revoke` | Required OAuth revocation endpoint; authenticated unknown Account Tokens return 200 |

The separate `/poppy` issuer avoids claiming the host-level OAuth metadata used by an existing TYPO3 MCP server. RFC 8414 inserts the well-known path **before** an issuer path component: <https://www.rfc-editor.org/rfc/rfc8414.html#section-3.1>.

Guest tokens have `scope: ""`, `signed_in: false`, a one-hour lifetime and an opaque random value. Sessions last 24 hours and can be renewed by the same client and opaque user ID. Each token is bound to the DPoP key used at issuance. Knowledge requests verify signature, key thumbprint, HTTP method, exact canonical URL without query/fragment, issuance time, token hash and a previously unused proof ID. Assertions must be recent, expire within 120 seconds, have exact string audiences and independent unpredictable IDs. The caller should use a random company-specific user ID, never personal information.

Replay claims and rate buckets use atomic database writes shared across PHP workers, outside TYPO3 caches. Cache flushes cannot reset replay protection. Token creation prunes expired rows. Session creation allows 60 requests per client/minute and 120 per source IP/minute; knowledge allows 120 per client/minute. Rate errors include `Retry-After: 60`. The opaque credentials themselves are not stored: lookup keys are SHA-256 hashes, and private protocol responses use `Cache-Control: no-store`.

## Editable knowledge

Create a public page and a normal `text` content element with the configured heading. Publish it through TYPO3. The API reads that live record each time and returns:

```json
{
  "title": "Poppy: personal agents meet TYPO3",
  "answer": "The editor-maintained explanation…",
  "source": "https://your-host/features/poppy/",
  "language": "en",
  "signed_in": false
}
```

Only explicitly configured sources are available. Sources belong to the enabled root site unless an administrator explicitly selects another configured site with the source’s `site` identifier. Every page ancestor and the selected content must be live, visible, within its publication window and free of frontend access restrictions and x402 gating. The API never renders plugins, reads frontend accounts, or performs writes. This release reads default-language English text; add a separate language-aware profile before using it for other source languages. Keep source headings stable or update the configuration when renaming them.

## Supported profile

Implemented: HTTPS discovery, reciprocal issuer metadata, pre-registered URL client identity, ES256/RS256 `private_key_jwt`, guest JWT grants, renewal, DPoP-bound opaque tokens, persistent replay rejection, rates, ordinary signed-out web browsing and one read-only OpenAPI channel.

Not advertised or implemented: direct/device/mediated sign-in, Account Tokens or signed-in scopes, browser-session exchange, MCP Bearer tokens, Poppy/A2A conversations, streaming, handoff and protocol extensions. The revocation endpoint issues no grants and returns the RFC 7009 success response for unknown Account Tokens; it does not revoke guest Session Tokens. Existing MCP credentials remain independent.

## Pi Durable example

[`Examples/pi-durable`](Examples/pi-durable) contains a pinned Cloudflare Agents SDK + `PiHarness` example and a WebCrypto Poppy client. It follows the personal-agent/company split demonstrated by <https://github.com/irvinebroque/poppy-demo>, without copying its simulated order workflow.

The Pi tool returns only public CMS data and a citation. Agent identity keys, per-user DPoP keys, Session Tokens and opaque user IDs are private durable state, outside tool/model messages. The Worker publishes public client metadata and JWKS. Expose `LabAssistant.ask` only through your own authenticated user-scoped application route. Cloudflare inference/deployment are optional and require your account; local transport tests do not invoke a model.

## Tests

```sh
composer install
Build/Scripts/runTests.sh -s ci -p 8.4
cd Examples/pi-durable
npm ci
npm test
npm run check
npm run build # Wrangler dry-run, no deployment
```

Within TYPO3 Lab:

```sh
ddev exec packages/poppy/Build/Scripts/runTests.sh -s ci -p 8.4
Build/Scripts/test-poppy.sh
ddev exec npx playwright test Tests/E2E/poppy.spec.js
```

The lab integration script temporarily registers a generated HTTPS test identity, performs real discovery/session/renewal/content requests, rejects replay and escalation, edits a native content record through DataHandler and restores it. It removes its test allowlist entry and private/public test files on exit. It is DDEV-only and requires the lab's default empty allowlist and trusted mkcert CA.

GPL-2.0-or-later. Poppy is a draft from its upstream authors; this extension is an independent implementation.

## Browser playground

Set `poppy.playground: true` to enable `/poppy/demo`. It reads the actual CMS API with browser-generated DPoP keys, independent signed assertions, a verified guest session and a source URL. Buttons renew the same session and resend a used proof to demonstrate replay rejection. The playground is a protocol test; Pi Durable model inference remains a separate runtime.

This opt-in caller registers its own `/poppy/demo/agent.json` URL in the effective allowed-client list. Its signing key lives in `var/poppy/identity.json` (directory 0700, file 0600), outside the document root. Browser identities expire after one hour. The assertion endpoint requires the visitor's Secure, HttpOnly, SameSite=Strict cookie, the canonical Origin header and a per-visitor CSRF token. Keys and access tokens are never displayed in the request trace. Disable the option to remove the caller and all demo routes.

When the website uses HTTP Basic Auth, exempt only Poppy discovery, token/revocation/knowledge routes and the caller's public metadata/JWKS. Poppy's API uses the Authorization header for DPoP. Keep `/poppy/demo` and `/poppy/demo/assertions` behind the lab login; the TYPO3 Lab Apache configuration demonstrates the exact route exemptions. Ordinary pages retain their existing login.

A knowledge source may explicitly set `site: agent-nexus` to select another configured TYPO3 site. Its slug is relative to that site; the returned source URL uses that site’s base. Without `site`, the issuer site remains the publication boundary. All page ancestors and selected text must be publicly published, and ambiguous slugs are rejected.

Configure `poppy.playgroundLinks` (`overview`, `feature`, `pi`, `help`) with local absolute paths to connect the optional playground to your editorial field guide. This does not change protocol endpoints.
