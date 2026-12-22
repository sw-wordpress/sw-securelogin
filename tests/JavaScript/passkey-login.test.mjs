import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const deferred = () => {
 let resolve, reject;
 const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
 return { promise, resolve, reject };
};
const flush = async () => { for (let i=0;i<20;i++) await Promise.resolve(); };

function harness(supported = true) {
 let focused;
 const elements = Object.fromEntries(['swsl-passkey-login','swsl-login-status','user_login','loginform','swsl-password-login','user_pass','rememberme'].map(id => {
  const listeners = new Map(), classes = new Set(), attributes = new Map();
  const element = {
   value: id === 'user_login' ? 'test-user' : '', disabled: false, hidden: false, textContent: '',
   classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name) },
   addEventListener: (name, callback) => listeners.set(name, callback),
   setAttribute: (name, value) => attributes.set(name, value), removeAttribute: name => attributes.delete(name),
   getAttribute: name => attributes.get(name), focus: () => { focused = id; },
   click: () => listeners.get('click')?.(), submit: event => listeners.get('submit')?.(event),
  };
  return [id, element];
 }));
 const requests = [], assertions = [], navigations = [], timers = new Map();
 let timer = 0;
 const window = {
  isSecureContext: true, PublicKeyCredential: supported ? class {} : undefined,
  location: { href: 'https://example.test/wp-login.php', origin: 'https://example.test', assign: url => navigations.push(url) },
 };
 const context = vm.createContext({
  window, document: { getElementById: id => elements[id], querySelector: () => null },
  navigator: { credentials: { get: options => {
   const pending = deferred(); assertions.push({ ...pending, ...options }); return pending.promise;
  } } },
  swslLogin: { url: '/login', error: 'Login failed', username: 'Username required' },
  fetch: (url, options) => { const pending = deferred(); requests.push({ ...pending, url, ...options }); return pending.promise; },
  AbortController, URL, Uint8Array, atob, btoa,
  setTimeout: callback => { timers.set(++timer, callback); return timer; }, clearTimeout: id => timers.delete(id),
 });
 vm.runInContext(readFileSync(new URL('../../assets/js/passkey-assertion.js', import.meta.url), 'utf8'), context);
 context.swslAssertion = window.swslAssertion;
 vm.runInContext(readFileSync(new URL('../../assets/js/passkey-login.js', import.meta.url), 'utf8'), context);
 const response = data => ({ ok: true, json: async () => data });
 const options = { transaction: 'opaque-test-transaction', publicKey: { challenge: 'AQ' } };
 const credential = { type: 'public-key', rawId: new Uint8Array([1]).buffer, response: Object.fromEntries(['userHandle','clientDataJSON','authenticatorData','signature'].map(key => [key, new Uint8Array([1]).buffer])) };
 return { elements, requests, assertions, navigations, timers, response, options, credential, focused: () => focused };
}

test('password submit without WebAuthn does not re-enable the unsupported passkey button', () => {
 const h = harness(false);
 assert.equal(h.elements['swsl-passkey-login'].disabled, true);
 h.elements.loginform.submit({ preventDefault: () => assert.fail('Password submit was prevented') });
 assert.equal(h.elements['swsl-passkey-login'].disabled, true);
});

for (const stage of ['verify', 'verify JSON']) {
 test(`switching during ${stage} prevents stale navigation and preserves recovery`, async () => {
  const h = harness();
  const pending = h.elements['swsl-passkey-login'].click();
  h.requests[0].resolve(h.response(h.options));
  await flush();
  h.assertions[0].resolve(h.credential);
  await flush();
  assert.equal(h.requests.length, 2);
  const json = deferred();
  if (stage === 'verify JSON') {
   h.requests[1].resolve({ ok: true, json: () => json.promise });
   await flush();
  }
  h.elements['swsl-password-login'].click();
  assert.equal(h.requests[1].signal.aborted, true);
  // The old response can arrive after a new attempt started. Its finally must not release that attempt.
  const recovery = h.elements['swsl-passkey-login'].click();
  if (stage === 'verify') h.requests[1].resolve(h.response({ redirect: '/wp-admin/' }));
  else json.resolve({ redirect: '/wp-admin/' });
  await pending;
  assert.equal(h.navigations.length, 0);
  assert.equal(h.elements['swsl-passkey-login'].disabled, true);
  assert.equal(h.elements['swsl-login-status'].textContent, '');
  h.requests[2].resolve(h.response(h.options));
  await flush();
  h.assertions[1].resolve(h.credential);
  await flush();
  h.requests[3].resolve(h.response({ redirect: '/wp-admin/' }));
  await recovery;
  assert.deepEqual(h.navigations, ['https://example.test/wp-admin/']);
  assert.equal(h.elements['swsl-passkey-login'].disabled, false);
  assert.equal(h.timers.size, 0);
 });
}

for (const stage of ['options JSON', 'assertion rejection', 'password submit']) {
 test(`cancellation during ${stage} keeps password fallback usable`, async () => {
  const h = harness();
  const pending = h.elements['swsl-passkey-login'].click();
  const json = deferred();
  h.requests[0].resolve(stage === 'options JSON' ? { ok: true, json: () => json.promise } : h.response(h.options));
  await flush();
  if (stage === 'password submit') h.elements.loginform.classList.remove('swsl-passkey-mode');
  else h.elements['swsl-password-login'].click();
  if (stage === 'password submit') {
   let prevented = false;
   h.elements.loginform.submit({ preventDefault: () => { prevented = true; } });
   assert.equal(prevented, false);
   assert.equal(h.assertions[0].signal.aborted, true);
  }
  if (stage === 'options JSON') json.resolve(h.options);
  else h.assertions[0].reject(new Error('Late authenticator failure'));
  await pending;
  assert.equal(h.requests.length, 1);
  assert.equal(h.navigations.length, 0);
  assert.equal(h.elements['swsl-login-status'].textContent, '');
  if (stage !== 'password submit') assert.equal(h.focused(), 'user_pass');
  assert.equal(h.elements['swsl-passkey-login'].disabled, false);
  assert.equal(h.timers.size, 0);
 });
}

test('current errors release busy state, preserve one active attempt, and allow retry', async () => {
 const h = harness();
 const first = h.elements['swsl-passkey-login'].click();
 await h.elements['swsl-passkey-login'].click();
 assert.equal(h.requests.length, 1);
 h.requests[0].reject(new Error('Network failed'));
 await first;
 assert.equal(h.elements['swsl-login-status'].textContent, 'Login failed');
 assert.equal(h.elements['swsl-passkey-login'].disabled, false);
 assert.equal(h.elements['swsl-passkey-login'].getAttribute('aria-busy'), undefined);
 const second = h.elements['swsl-passkey-login'].click();
 h.requests[1].resolve(h.response(h.options));
 await flush();
 h.assertions[0].resolve(h.credential);
 await flush();
 h.requests[2].resolve(h.response({ redirect: 'https://other.example.test/wp-admin/' }));
 await second;
 assert.equal(h.navigations.length, 0);
 assert.equal(h.elements['swsl-login-status'].textContent, 'Login failed');
 assert.equal(h.timers.size, 0);
});

// Deliberately ignore AbortSignal in this transport: late fulfillment still needs a generation guard.
test('switching to password while options are pending invalidates the attempt', async () => {
 const h = harness();
 const pending = h.elements['swsl-passkey-login'].click();
 h.elements['swsl-password-login'].click();
 assert.equal(h.requests[0].signal.aborted, true);
 h.requests[0].resolve(h.response(h.options));
 await pending;
 assert.equal(h.assertions.length, 0);
 assert.equal(h.requests.length, 1);
 assert.equal(h.navigations.length, 0);
 assert.equal(h.focused(), 'user_pass');
 assert.equal(h.elements['swsl-login-status'].textContent, '');
 assert.equal(h.elements['swsl-passkey-login'].disabled, false);
});

test('switching during assertion aborts WebAuthn and blocks a late verify', async () => {
 const h = harness();
 const pending = h.elements['swsl-passkey-login'].click();
 h.requests[0].resolve(h.response(h.options));
 await flush();
 assert.equal(h.assertions.length, 1);
 h.elements['swsl-password-login'].click();
 assert.equal(h.assertions[0].signal.aborted, true);
 h.assertions[0].resolve(h.credential);
 await pending;
 assert.equal(h.requests.length, 1);
 assert.equal(h.navigations.length, 0);
 assert.equal(h.focused(), 'user_pass');
 assert.equal(h.timers.size, 0);
});
