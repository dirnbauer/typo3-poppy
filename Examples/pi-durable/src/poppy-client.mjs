// Runtime-neutral Poppy transport. Private state belongs in durable storage, outside model messages.
import { keyPair, sign, proof } from '../../../Resources/Public/JavaScript/proof.mjs';
export { keyPair, sign, proof };
const b64 = value => btoa(String.fromCharCode(...new Uint8Array(value))).replace(/=/g, '').replace(/\+/g, '-').replace(/\//g, '_');
const now = () => Math.floor(Date.now() / 1000);
const random = () => b64(crypto.getRandomValues(new Uint8Array(24)));
export async function createState(identity) {
  return { identity, dpop: await keyPair(), user: 'usr_' + random() };
}
export class PoppyClient {
  constructor(origin, clientId, state, save, request = fetch) {
    this.origin = new URL(origin).origin; this.clientId = clientId; this.state = state; this.save = save; this.request = request;
    if (new URL(origin).protocol !== 'https:' || new URL(clientId).protocol !== 'https:') throw new Error('https_required');
  }
  async json(url, options) {
    if (new URL(url).origin !== this.origin) throw new Error('foreign_endpoint');
    const response = await this.request(url, options);
    if (!response.ok) {
      // Return only protocol errors to callers: never put tokens or arbitrary HTTP bodies into model context.
      const data = await response.json().catch(() => ({}));
      throw new Error(typeof data.error === 'string' ? data.error : 'http_' + response.status);
    }
    return response.json();
  }
  async discover() {
    const d = await this.json(this.origin + '/.well-known/poppy.json');
    if (d.protocol_version !== '0.1' || d.organization?.domain?.replace(/^www\./, '') !== new URL(this.origin).hostname.replace(/^www\./, '')
      || d.auth?.issuer !== this.origin + '/poppy') throw new Error('invalid_discovery');
    const m = await this.json(this.origin + '/.well-known/oauth-authorization-server/poppy');
    if (m.issuer !== d.auth.issuer || !m.poppy_domains?.includes(d.organization.domain)) throw new Error('invalid_issuer');
    for (const endpoint of [m.token_endpoint, m.revocation_endpoint, ...(d.apis ?? []).map(a => a.url)]) {
      if (new URL(endpoint).origin !== this.origin || new URL(endpoint).protocol !== 'https:') throw new Error('foreign_endpoint');
    }
    const api = (d.apis ?? []).find(a => a.type === 'openapi');
    if (!api) throw new Error('openapi_required');
    const schema = await this.json(api.url);
    if (!schema.paths?.['/poppy/knowledge']?.get || schema.servers?.[0]?.url !== this.origin) throw new Error('unsupported_api');
    this.state.metadata = m;
    await this.save(this.state);
    return { organization: d.organization, protocol_version: d.protocol_version, topics: schema.paths['/poppy/knowledge'].get.parameters[0].schema.enum };
  }
  async session(force = false) {
    if (!this.state.metadata) await this.discover();
    if (!force && this.state.token && this.state.expires > now() + 30) return;
    const endpoint = this.state.metadata.token_endpoint;
    const claims = subject => ({ iss: this.clientId, sub: subject, aud: endpoint, iat: now(), exp: now() + 60, jti: random() });
    const body = new URLSearchParams({ grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer',
      client_id: this.clientId, client_assertion_type: 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
      client_assertion: await sign(claims(this.clientId), this.state.identity),
      assertion: await sign(claims(this.state.user), this.state.identity),
      ...(this.state.token ? { session_id: this.state.token.session_id } : {}) });
    let token;
    try {
      token = await this.json(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded',
        DPoP: await proof(this.state.dpop, 'POST', endpoint) }, body });
    } catch (e) {
      if (e.message === 'invalid_session') { delete this.state.token; await this.save(this.state); return this.session(true); }
      throw e;
    }
    if (token.token_type !== 'DPoP' || token.signed_in !== false || token.scope !== '' || !(token.expires_in > 0)) throw new Error('invalid_token_response');
    this.state.token = token; this.state.expires = now() + token.expires_in; await this.save(this.state);
  }
  async knowledge(topic) {
    await this.session();
    const url = this.origin + '/poppy/knowledge?topic=' + encodeURIComponent(topic);
    return this.json(url, { headers: { Authorization: 'DPoP ' + this.state.token.access_token,
      DPoP: await proof(this.state.dpop, 'GET', url, this.state.token.access_token) } });
  }
}
