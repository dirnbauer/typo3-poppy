import { keyPair, proof } from './proof.mjs';

const $ = id => document.getElementById(id);
const origin = location.origin;
const csrf = document.querySelector('meta[name="poppy-csrf"]').content;
let dpop, metadata, token, expires = 0, last;
let busy = false;
const initial = new URL(location.href).searchParams.get('topic');
if (initial === 'pi-durable') $('topic').value = initial;

function step(id, state) { $(id + '-step').dataset.state = state; }
function controls(value) {
  busy = value; $('ask').disabled = value; $('topic').disabled = value;
  $('renew').disabled = value || !token; $('replay').disabled = value || !last;
}
async function request(path, options) {
  const response = await fetch(path, { credentials: 'same-origin', ...options });
  const entry = document.createElement('li');
  entry.textContent = `${options?.method ?? 'GET'} ${new URL(path, origin).pathname} → ${response.status}`;
  $('requests').append(entry);
  const data = await response.json();
  if (!response.ok) throw new Error(data.error ?? `HTTP ${response.status}`);
  return data;
}
async function discover() {
  step('discover', 'working');
  const d = await request('/.well-known/poppy.json');
  metadata = await request('/.well-known/oauth-authorization-server/poppy');
  if (d.protocol_version !== '0.1' || d.organization.domain !== location.hostname
      || d.auth.issuer !== origin + '/poppy' || metadata.issuer !== d.auth.issuer
      || !metadata.poppy_domains.includes(location.hostname)
      || metadata.token_endpoint !== origin + '/poppy/token') throw new Error('invalid_discovery');
  const api = d.apis.find(api => api.type === 'openapi');
  if (api?.url !== origin + '/poppy/openapi.json') throw new Error('invalid_openapi');
  const schema = await request(api.url);
  if (schema.servers[0].url !== origin || !schema.paths['/poppy/knowledge']) throw new Error('invalid_openapi');
  step('discover', 'done');
}
async function session(force = false) {
  if (!metadata) await discover();
  if (!force && token && expires > Date.now() + 30000) return;
  step('session', 'working');
  dpop ??= await keyPair();
  const assertions = await request('/poppy/demo/assertions', { method: 'POST', headers: { 'X-Poppy-CSRF': csrf } });
  const body = new URLSearchParams({ ...assertions,
    grant_type: 'urn:ietf:params:oauth:grant-type:jwt-bearer',
    client_assertion_type: 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
    ...(token ? { session_id: token.session_id } : {}) });
  const previous = token?.session_id;
  const next = await request(metadata.token_endpoint, { method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', DPoP: await proof(dpop, 'POST', metadata.token_endpoint) }, body });
  if (next.token_type !== 'DPoP' || next.signed_in !== false || next.scope !== '' || !(next.expires_in > 0)
      || (previous && next.session_id !== previous)) throw new Error('invalid_session_response');
  token = next; expires = Date.now() + next.expires_in * 1000;
  step('session', 'done');
}
async function read() {
  step('answer', 'working');
  const url = origin + '/poppy/knowledge?topic=' + encodeURIComponent($('topic').value);
  const headers = { Authorization: 'DPoP ' + token.access_token, DPoP: await proof(dpop, 'GET', url, token.access_token) };
  const answer = await request(url, { headers });
  if (new URL(answer.source).origin !== origin || answer.signed_in !== false) throw new Error('invalid_answer');
  last = { url, headers }; $('answer-heading').textContent = answer.title;
  $('answer').textContent = answer.answer; $('source').href = answer.source;
  $('result').hidden = false; step('answer', 'done');
  $('status').textContent = 'Published TYPO3 answer received. Guest session verified.';
}
async function run(action, target = 'status') {
  if (busy) return;
  controls(true);
  try { await action(); } catch (error) {
    $(target).textContent = error.message === 'invalid_session'
      ? 'This guest session expired. Reload the playground to start a new session.'
      : `Request failed: ${error.message}. See Setup and help below.`;
  } finally { controls(false); }
}
$('ask-form').addEventListener('submit', event => {
  event.preventDefault();
  run(async () => { $('status').textContent = 'Opening the protocol connection…'; await session(); await read(); });
});
$('renew').addEventListener('click', () => run(async () => {
  await session(true);
  $('check-result').textContent = 'Session renewed: same guest session, fresh DPoP-bound token.';
  await read();
}, 'check-result'));
$('replay').addEventListener('click', () => run(async () => {
  try {
    await request(last.url, { headers: last.headers });
    $('check-result').textContent = 'Unexpected result: the server accepted a replay.';
  } catch (error) {
    if (error.message !== 'invalid_dpop_proof') throw error;
    $('check-result').textContent = 'Replay blocked: HTTP 401 invalid_dpop_proof. A proof can be used only once.';
  }
}, 'check-result'));
