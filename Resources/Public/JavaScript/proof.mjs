// Shared WebCrypto signing and DPoP implementation for the Pi caller and browser playground.
const enc = new TextEncoder();
const b64 = value => btoa(String.fromCharCode(...new Uint8Array(value))).replace(/=/g, '').replace(/\+/g, '-').replace(/\//g, '_');
const now = () => Math.floor(Date.now() / 1000);
const random = () => b64(crypto.getRandomValues(new Uint8Array(24)));
export async function keyPair() {
  const pair = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, true, ['sign', 'verify']);
  return { private: await crypto.subtle.exportKey('jwk', pair.privateKey), public: await crypto.subtle.exportKey('jwk', pair.publicKey) };
}
export async function sign(payload, pair, header = { typ: 'JWT', kid: 'agent-key-1' }) {
  const key = await crypto.subtle.importKey('jwk', pair.private, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign']);
  const input = b64(enc.encode(JSON.stringify({ ...header, alg: 'ES256' }))) + '.' + b64(enc.encode(JSON.stringify(payload)));
  const signature = await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, enc.encode(input));
  return input + '.' + b64(signature);
}
export async function proof(pair, method, url, token) {
  const target = new URL(url); target.search = ''; target.hash = '';
  return sign({ jti: random(), htm: method, htu: target.href, iat: now(),
    ...(token ? { ath: b64(await crypto.subtle.digest('SHA-256', enc.encode(token))) } : {}) },
    pair, { typ: 'dpop+jwt', jwk: pair.public });
}
