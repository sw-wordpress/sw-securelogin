import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

// Called only inside the guarded, disposable WordPress/virtual-authenticator suite.
export async function checkLoginCancellation({page, context, cdp, authenticator, navigate, origin, loginPath, wordpress}) {
 const sessions = (clear = false) => Number(execFileSync('php', ['-r', `
  require $argv[1].'/wp-load.php';
  if (DB_NAME !== 'swsl_m0_test' || $GLOBALS['wpdb']->prefix !== 'swsltest_') throw new RuntimeException('Unsafe fixture.');
  $manager = WP_Session_Tokens::get_instance(get_user_by('login','swsl-test-admin')->ID);
  if ($argv[2] === 'clear') $manager->destroy_all();
  echo count($manager->get_all());
 `, wordpress, clear ? 'clear' : 'count'], {encoding:'utf8'}));
 assert.equal(sessions(true), 0);
 for (const stage of ['options', 'assertion', 'verify']) {
  await navigate(`${origin}${loginPath}`);
  await page.locator('#user_login').fill('swsl-test-admin');
  assert.equal(sessions(), 0);
  let release, reached, finished;
  const gate = new Promise(resolve => { release = resolve; });
  const waiting = new Promise(resolve => { reached = resolve; });
  const handled = new Promise(resolve => { finished = resolve; });
  const bounded = async promise => {
   let timer;
   try {
    return await Promise.race([promise,new Promise((_,reject) => {
     timer = setTimeout(() => reject(new Error(`Cancellation fixture stalled during ${stage}`)),15000);
    })]);
   } finally { clearTimeout(timer); }
  };
  let verifies = 0;
  const count = request => { if (request.url().includes('/passkeys/login/verify')) ++verifies; };
  page.on('request', count);
  const handler = async route => {
   const path = route.request().url();
   if (!path.includes(`/passkeys/login/${stage}`) || stage === 'assertion') return route.fallback();
   try {
    const response = await route.fetch();
    assert.equal(response.status(), 200);
    reached();
    await gate;
    await route.fulfill({response});
   } finally { finished(); }
  };
  if (stage === 'assertion') {
   await cdp.send('WebAuthn.setAutomaticPresenceSimulation', {authenticatorId:authenticator,enabled:false});
   await page.evaluate(() => {
    window.swslGet = navigator.credentials.get.bind(navigator.credentials);
    navigator.credentials.get = async options => {
     window.swslPendingSignal = options.signal;
     try { return await window.swslGet(options); }
     finally { window.swslPromptFinished = true; }
    };
   });
  } else await page.route('**/*', handler);
  try {
   await page.locator('#swsl-passkey-login').click();
   if (stage === 'assertion') await page.waitForFunction(() => Boolean(window.swslPendingSignal));
   else await bounded(waiting);
   if (stage === 'verify') assert.equal(sessions(), 1, 'Verify is already accepted: browser cancellation is not server rollback.');
   await page.locator('#swsl-password-login').click();
   assert.equal(await page.locator('#user_pass').isEnabled(), true);
   assert.equal(await page.locator('#user_pass').evaluate(element => document.activeElement === element), true);
   if (stage === 'assertion') {
    await page.waitForFunction(() => window.swslPromptFinished);
    assert.equal(await page.evaluate(() => window.swslPendingSignal.aborted), true);
   } else { release(); await bounded(handled); }
   assert.equal(page.url(), `${origin}${loginPath}`, 'Cancelled flow must not navigate.');
   assert.equal(await page.locator('#swsl-login-status').textContent(), '');
   assert.equal(await page.locator('#swsl-passkey-login').isEnabled(), true);
   assert.equal(verifies, stage === 'verify' ? 1 : 0);
   assert.equal(sessions(), stage === 'verify' ? 1 : 0);
  } finally {
   release();
   page.off('request', count);
   if (stage === 'assertion') {
    await cdp.send('WebAuthn.setAutomaticPresenceSimulation', {authenticatorId:authenticator,enabled:true});
    await page.evaluate(() => { navigator.credentials.get = window.swslGet; });
   } else await page.unroute('**/*', handler);
  }
  // Clean up only the explicit fixture account after testing the accepted-verify boundary.
  assert.equal(sessions(true), 0);
  await context.clearCookies({name:/^wordpress_(?!test_cookie)/});
  await page.locator('#user_pass').fill('swsl-disposable-test-password');
  await Promise.all([page.waitForURL('**/wp-admin/**'),page.locator('#wp-submit').click()]);
  const logout = await page.locator('#wp-admin-bar-logout a').getAttribute('href');
  await navigate(logout);
  assert.equal(sessions(), 0);
 }
 console.log('PASS: password switch during options, live WebAuthn prompt and accepted verify; no stale verify/navigation, native password recovery.');
}
