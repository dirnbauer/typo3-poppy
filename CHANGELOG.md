# Changelog

## 0.2.2 — 2026-10-23

- Update the Pi Durable example to Agents 0.30.1, Pi Durable/Pi AI 1.4.0, TypeScript 7.0.2 and Wrangler 4.152.0.
- Return tool text through Pi Durable’s `output` result channel.
- Refresh the dependency lock, including the patched `ip-address` transitive dependency; type checks, transport tests and the Worker dry-run pass.

## 0.2.1 — 2026-10-11

- Make playground navigation configurable for integration with a site’s field guide.

- Allow an administrator-selected knowledge source to name another configured TYPO3 site, with that site’s canonical URL and publication boundary.
- Resolve duplicate slugs by their selected site and reject ambiguous or unpublished sources.

## 0.2.0 — 2026-10-10

- Add an opt-in interactive browser playground with real discovery, guest sessions, native CMS answers, session renewal and replay checks.
- Keep the caller identity in private persistent storage; issue short-lived assertions with an HttpOnly visitor cookie and same-origin CSRF protection.
- Share WebCrypto/DPoP code between the browser playground and Pi Durable transport.

## 0.1.1 — 2026-10-10

- Run standalone CI without TYPO3 application installer plugins or site scripts.

## 0.1.0 — 2026-10-10

- Initial TYPO3 14.3 implementation of the Poppy draft 0.1 signed-out knowledge profile.
- Domain discovery, separate RFC 8414 OAuth issuer, registered client identity, verified JWT assertions and DPoP guest sessions.
- Persistent atomic replay protection, bounded sessions/tokens and rate limits.
- Read-only OpenAPI access to selected public native TYPO3 text, with page ancestry and publication checks.
- Pi Durable / Cloudflare PiHarness example with private durable protocol state and pinned dependencies.
- Unit, client and TYPO3 Lab integration/browser checks.
