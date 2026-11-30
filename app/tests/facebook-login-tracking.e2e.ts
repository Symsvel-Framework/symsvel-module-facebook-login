import { expect, test } from '@playwright/test';

test.use({ locale: 'en-US' });
const origin = 'http://localhost:4173';
const callbackPath = '/facebook-login/callback';
const state = 's'.repeat(43);
const proof = 'p'.repeat(43);
const credential = 'c'.repeat(64) + '.' + 'd'.repeat(64);
const version = '1'.padStart(32, '0');
const ga = { subject: 'tracker-' + 'a'.repeat(32), revision: 1, provider: 'google-analytics', identifier: 'G-ABC' };
const meta = { subject: 'tracker-' + 'b'.repeat(32), revision: 1, provider: 'meta-pixel', identifier: '123' };
const trackers = [ga, meta];

test('consented GA4 and Meta never survive a navigation into the Facebook callback', async ({ page, context }) => {
  const expires = new Date(Date.now() + 3600000).toISOString();
  let reads = 0;
  let projections = 0;
  let exchanges = 0;
  let granted = false;
  const external: string[] = [];
  const consent = () => ({
    enabled: true, complete: granted, version: granted ? version : null, expires_at: granted ? expires : null,
    purposes: trackers.map(t => ({
      subject: t.subject, revision: t.revision, name: t.provider,
      purpose: 'Audience', description: 'Fixture', privacy_url: 'https://example.invalid/privacy',
      decided: granted, granted
    }))
  });
  await context.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.origin === origin) return route.fallback();
    external.push(url.href);
    if (url.hostname === 'www.googletagmanager.com' && url.pathname === '/gtag/js')
      return route.fulfill({ contentType: 'application/javascript', body: 'window.__gaFixtureLoaded = true;' });
    if (url.hostname === 'connect.facebook.net' && url.pathname === '/en_US/fbevents.js')
      return route.fulfill({ contentType: 'application/javascript', body: 'window.__metaFixtureLoaded = true;' });
    return route.abort();
  });
  await context.route('**/apiopen/project*', route => route.fulfill({ json: { data: { name: 'Facebook Tracking QA' } } }));
  await context.route('**/apiopen/gdpr/app/consent/state', route => {
    reads++;
    return route.fulfill({ json: { data: consent() } });
  });
  await context.route('**/apiopen/gdpr/app/consent', route => {
    granted = true;
    return route.fulfill({ json: { data: { ...consent(), credential } } });
  });
  await context.route('**/apiopen/tracking/app/authorized', route => {
    projections++;
    expect(route.request().headers().authorization).toBe('Bearer ' + credential);
    expect(route.request().postDataJSON().version).toBe(version);
    return route.fulfill({ json: { data: { version, expires_at: expires, trackers } } });
  });
  await context.route('**/apiopen/auth/browser/external/facebook?*', async route => {
    exchanges++;
    expect(route.request().postDataJSON()).toEqual({ code: 'fixture-code', state, browser_proof: proof });
    expect(new URL(page.url()).search).toBe('');
    expect((await route.request().allHeaders()).referer).toBeUndefined();
    return route.fulfill({ status: 409, json: { error: { code: 'unavailable' } } });
  });

  const sdkState = () => page.evaluate(() => ({
    ga: 'gtag' in window, meta: 'fbq' in window,
    loadedGa: '__gaFixtureLoaded' in window, loadedMeta: '__metaFixtureLoaded' in window,
    marker: '__trackedDocument' in window
  }));
  await page.goto(origin + '/tracking-public');
  await page.getByRole('button', { name: /Accept all|Tout accepter/ }).click();
  await expect.poll(async () => (await sdkState()).loadedGa).toBe(true);
  await expect.poll(async () => (await sdkState()).loadedMeta).toBe(true);
  await expect.poll(() => projections).toBeGreaterThan(0);
  expect(external).toHaveLength(2);
  const before = { reads, projections };
  await page.evaluate(({ state, proof, callbackPath }) => {
    Object.defineProperty(window, '__trackedDocument', { value: true });
    sessionStorage.setItem('symsvel.facebook-login.attempt', JSON.stringify({
      mode: 'login', state, proof, expiresAt: Date.now() + 300000
    }));
    const link = document.createElement('a');
    link.href = callbackPath + '?code=fixture-code&state=' + state;
    link.textContent = 'OAuth callback fixture';
    document.body.appendChild(link);
  }, { state, proof, callbackPath });
  await page.getByRole('link', { name: 'OAuth callback fixture' }).click();
  await expect(page).toHaveURL(origin + callbackPath);
  await expect(page.getByRole('alert')).toContainText('Facebook sign-in could not be completed');
  expect(exchanges).toBe(1);
  expect(await sdkState()).toEqual({ ga: false, meta: false, loadedGa: false, loadedMeta: false, marker: false });
  await expect(page.getByRole('button', { name: /Cookie preferences|Préférences cookies/ })).toHaveCount(0);
  expect(await page.evaluate(() => sessionStorage.getItem('symsvel.facebook-login.attempt'))).toBeNull();
  expect(await page.evaluate(() => localStorage.getItem('symsvel.gdpr.app'))).toBe(credential);
  expect({ reads, projections }).toEqual(before);
  expect(external).toHaveLength(2);
  await page.reload();
  await expect(page.getByRole('alert')).toContainText('Facebook sign-in could not be completed');
  expect(exchanges).toBe(1);
  expect(await sdkState()).toEqual({ ga: false, meta: false, loadedGa: false, loadedMeta: false, marker: false });
  expect({ reads, projections }).toEqual(before);
  expect(external).toHaveLength(2);
});
