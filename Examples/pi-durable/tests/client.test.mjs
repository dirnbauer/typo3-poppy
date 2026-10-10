import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createState, keyPair, PoppyClient, proof, sign } from '../src/poppy-client.mjs';
const decode = part => JSON.parse(Buffer.from(part,'base64url'));
test('WebCrypto creates a valid JOSE ES256 signature', async () => {
  const pair = await keyPair(); const jwt = await sign({sub:'opaque-user'},pair);
  const [h,p,s] = jwt.split('.'); assert.equal(decode(h).alg,'ES256');
  const key = await crypto.subtle.importKey('jwk',pair.public,{name:'ECDSA',namedCurve:'P-256'},false,['verify']);
  assert.equal(await crypto.subtle.verify({name:'ECDSA',hash:'SHA-256'},key,Buffer.from(s,'base64url'),new TextEncoder().encode(h+'.'+p)),true);
});
test('proof binds method, URL without query and token hash with fresh nonce', async () => {
  const pair = await keyPair(); const one = await proof(pair,'GET','https://lab.example/poppy/knowledge?topic=poppy#x','secret');
  const two = await proof(pair,'GET','https://lab.example/poppy/knowledge?topic=poppy','secret');
  const h = decode(one.split('.')[0]); const p = decode(one.split('.')[1]);
  assert.equal(h.typ,'dpop+jwt'); assert.equal(h.jwk.d,undefined); assert.equal(p.htu,'https://lab.example/poppy/knowledge');
  assert.equal(p.htm,'GET'); assert.equal(p.ath,Buffer.from(await crypto.subtle.digest('SHA-256',new TextEncoder().encode('secret'))).toString('base64url'));
  assert.notEqual(p.jti,decode(two.split('.')[1]).jti);
});
test('opaque user and separate keys survive private JSON state restore', async () => {
  const state = await createState(await keyPair()); const copy = JSON.parse(JSON.stringify(state));
  assert.match(copy.user,/^usr_[A-Za-z0-9_-]{32}$/); assert.notEqual(copy.identity.public.x,copy.dpop.public.x);
  assert.equal(copy.dpop.private.d,state.dpop.private.d);
});
const d = { protocol_version:'0.1',organization:{domain:'lab.example'},auth:{issuer:'https://lab.example/poppy'},apis:[{type:'openapi',url:'https://lab.example/poppy/openapi.json'}] };
function mock(discovery = d, metadata = {issuer:'https://lab.example/poppy',poppy_domains:['lab.example'],token_endpoint:'https://lab.example/poppy/token',revocation_endpoint:'https://lab.example/poppy/revoke'}) {
  return async url => Response.json(url.includes('poppy.json') ? discovery : url.includes('authorization-server') ? metadata : {servers:[{url:'https://lab.example'}],paths:{'/poppy/knowledge':{get:{parameters:[{schema:{enum:['poppy']}}]}}}});
}
test('client verifies issuer and only returns public discovery data', async () => {
  const c = new PoppyClient('https://lab.example','https://agent.example/agent.json',await createState(await keyPair()),async()=>{},mock());
  const result = await c.discover(); assert.equal(result.protocol_version,'0.1'); assert.equal(result.access_token,undefined);
});
test('issuer substitution and major-version substitution fail closed', async () => {
  for (const bad of [{...d,protocol_version:'1.0'},{...d,auth:{issuer:'https://evil.example'}},{...d,organization:{domain:'evil.example'}}]) {
    const c = new PoppyClient('https://lab.example','https://agent.example/agent.json',{},async()=>{},mock(bad));
    await assert.rejects(()=>c.discover(),/invalid_discovery/);
  }
});
test('reciprocal domain check prevents company issuer impersonation', async () => {
  const c = new PoppyClient('https://lab.example','https://agent.example/agent.json',{},async()=>{},mock(d,{issuer:'https://lab.example/poppy',poppy_domains:['other.example']}));
  await assert.rejects(()=>c.discover(),/invalid_issuer/);
});
test('caller rejects non-HTTPS configuration', () => {
  assert.throws(()=>new PoppyClient('http://lab.example','https://agent.example/agent.json',{},async()=>{}),/https_required/);
});
