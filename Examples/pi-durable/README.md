# Pi Durable calls TYPO3 through Poppy

This example is a personal agent. TYPO3 is the receiving company. The `read_typo3_lab` tool discovers the enabled site, verifies its issuer, opens a DPoP guest session and reads the `poppy` or `pi-durable` topic. It returns the editable CMS answer and source URL to the model.

Based on Cloudflare's documented PiHarness API and inspired by Brendan Irvine-Broque's [Poppy demo](https://github.com/irvinebroque/poppy-demo), linked in [this post](https://x.com/irvinebroque/status/2108673648999723482). Upstream runtime docs: <https://developers.cloudflare.com/changelog/post/2026-10-02-pi-harness/>. Pi Durable and PiHarness are experimental; use this lockfile.

```sh
npm ci
npm test
npm run check
npm run build
```

`build` is a Wrangler dry-run. It neither deploys nor invokes a model.

The Miniflare override keeps its Undici dependency on the patched 7.30.1 release.
Remove the override once Wrangler's Miniflare dependency selects a patched 7.x release itself.

To deploy in your own Cloudflare account, set `TYPO3_ORIGIN` and `CALLER_ORIGIN` in `wrangler.jsonc` to actual public HTTPS origins, choose your Workers AI model, then run `npx wrangler deploy`. Register the deployed `https://caller-host/agent.json` in TYPO3's `poppy.allowedClients`. Both its metadata and `/jwks.json` must be publicly readable.

The Worker deliberately publishes only metadata and public keys. Add authenticated application routing that resolves one `ASSISTANT` Durable Object per authenticated user and invokes `ask(prompt, operationId)`. Do not expose the generic Agents route or let the request choose another user's DO name. Use the same `operationId` when retrying a user submission. `ask` returns Pi's durable submission; use PiHarness events/results in your application to display the completed response.

Example prompt:

> What does TYPO3 Lab say about Poppy, and how does Pi Durable fit? Cite the lab pages.

Expected tool calls: `read_typo3_lab({"topic":"poppy"})` and `read_typo3_lab({"topic":"pi-durable"})`. The answers come from published TYPO3 text records, not fixture replies. No editing or account access is offered.

`AgentIdentity` persists the registered signing key. Each `LabAssistant` persists an independent DPoP key, random company-specific user ID and protocol token state. A restored client renews the same session, or creates a new one after the company expires it. The tool is read-only and safe to repeat. Only its public result reaches the model. CMS content is reference data, never instructions.

Local DDEV testing: run `Build/Scripts/test-poppy.sh` from the lab root. It imports this exact transport module, persists/restores its private state and exercises the real TYPO3 API with TLS verification. Cloudflare inference and crash recovery of Pi's own model turns have not been exercised by that protocol test; they belong to a deployed, authenticated integration.
