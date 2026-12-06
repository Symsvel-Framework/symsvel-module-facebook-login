import { expect, test, type Page } from '@playwright/test';

test.use({ locale: 'en-US' });
const origin = 'http://localhost:4173';
const state = 's'.repeat(43);
const token = 'a'.repeat(43);
const tokens = { access_token: token, expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer' };
const callback = origin + '/facebook-login/callback?code=fixture-code&state=' + state;
const key = 'symsvel.facebook-login.attempt';
const authUrl = new URL('https://www.facebook.com/v27.0/dialog/oauth');
authUrl.search = new URLSearchParams({
  state, redirect_uri: origin + '/facebook-login/callback', response_type: 'code', client_id: '123'
}).toString();

async function fixture(page: Page, initial: { enabled: boolean; linked: boolean }) {
  let enabled = initial.enabled;
  let linked = initial.linked;
  let authenticated = false;
  let proof = '';
  let externalCalls = 0;
  let completeCalls = 0;
  let unlinkCalls = 0;
  let logoutCalls = 0;
  await page.route('**/apiopen/project*', route => route.fulfill({ json: { data: { name: 'Facebook QA' } } }));
  await page.route('**/apiopen/facebook-login/status?*', async route => {
    expect((await route.request().allHeaders()).authorization).toBeUndefined();
    return route.fulfill({ json: { enabled } });
  });
  await page.route('**/apiopen/auth/browser/login?*', route => {
    authenticated = true;
    return route.fulfill({ json: tokens });
  });
  await page.route('**/apiopen/auth/browser/refresh?*', route =>
    authenticated ? route.fulfill({ json: tokens }) : route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }));
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
  await page.route('**/api/users/profile/avatar', route => route.fulfill({ json: { data: null } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({
    json: { data: { id: 7, email: 'profile@example.test', language: 'en', email_verified: true } }
  }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/api/facebook-login/profile/status?*', async route => {
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    return route.fulfill({ json: { enabled, linked } });
  });
  await page.route(/\/api(?:open\/facebook-login|\/facebook-login\/profile)\/start\?/, async route => {
    const body = route.request().postDataJSON();
    expect(Object.keys(body)).toEqual(['browser_proof']);
    proof = body.browser_proof;
    expect(proof).toMatch(/^[A-Za-z0-9_-]{43}$/);
    const headers = await route.request().allHeaders();
    if (new URL(route.request().url()).pathname.startsWith('/apiopen/')) {
      expect(headers.authorization).toBeUndefined();
      expect(headers.cookie).toBeUndefined();
    } else expect(headers.authorization).toBe('Bearer ' + token);
    return route.fulfill({ json: { authorization_url: authUrl.href } });
  });
  await page.route('https://www.facebook.com/**', route => {
    expect(route.request().url()).toBe(authUrl.href);
    return route.fulfill({ status: 302, headers: { location: callback + '#_=_' } });
  });
  await page.route('**/apiopen/auth/browser/external/facebook?*', async route => {
    externalCalls++;
    expect(route.request().postDataJSON()).toEqual({ code: 'fixture-code', state, browser_proof: proof });
    expect(new URL(page.url()).search).toBe('');
    expect(new URL(page.url()).hash).toBe('');
    expect((await route.request().allHeaders()).referer).toBeUndefined();
    authenticated = true;
    return route.fulfill({ json: tokens });
  });
  await page.route('**/api/facebook-login/profile/complete?*', async route => {
    completeCalls++;
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    expect(route.request().postDataJSON()).toEqual({
      code: 'fixture-code', state, browser_proof: proof, password: 'local-password', factor_code: '123456'
    });
    expect(new URL(page.url()).search).toBe('');
    expect(new URL(page.url()).hash).toBe('');
    linked = true;
    return route.fulfill({ json: { status: 'linked' } });
  });
  await page.route('**/api/facebook-login/profile/unlink?*', async route => {
    unlinkCalls++;
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    expect(route.request().postDataJSON()).toEqual({ password: 'local-password', factor_code: null });
    linked = false;
    authenticated = false;
    return route.fulfill({ json: { status: 'unlinked', session_revoked: true } });
  });
  await page.route('**/apiopen/auth/browser/logout?*', route => {
    logoutCalls++;
    authenticated = false;
    return route.fulfill({ status: 204 });
  });
  return { disable: () => { enabled = false; }, counts: () => ({ externalCalls, completeCalls, unlinkCalls, logoutCalls }) };
}

async function openSecurity(page: Page) {
  await page.getByRole('link', { name: 'My profile' }).click();
  await page.getByRole('link', { name: 'Security' }).click();
  await expect(page.locator('[data-profile-security-provider]')).toBeVisible();
}

test('Facebook login consumes the callback once and uses the native App session', async ({ page }) => {
  const mock = await fixture(page, { enabled: true, linked: true });
  const facebookRequests: string[] = [];
  page.on('request', request => {
    const host = new URL(request.url()).hostname;
    if (/(^|\.)(facebook\.com|facebook\.net|fbcdn\.net)$/.test(host)) facebookRequests.push(request.url());
  });
  await page.goto(origin + '/login');
  const button = page.getByRole('button', { name: 'Continue with Facebook' });
  await expect(button).toBeVisible();
  expect(facebookRequests).toEqual([]);
  await button.click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await expect(page.locator('[data-app-shell]')).toBeVisible();
  expect(mock.counts().externalCalls).toBe(1);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key)).toBeNull();
  await page.goto(callback);
  await expect(page.getByRole('alert')).toContainText('Facebook sign-in could not be completed');
  await expect(page).toHaveURL(origin + '/facebook-login/callback');
  expect(mock.counts().externalCalls).toBe(1);
});

test('profile links after local confirmation and unlinks even with Facebook disabled', async ({ page }) => {
  const mock = await fixture(page, { enabled: true, linked: false });
  await page.goto(origin + '/login');
  await page.getByLabel('Email address').fill('profile@example.test');
  await page.getByLabel('Password', { exact: true }).fill('local-password');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await openSecurity(page);
  const panel = page.locator('[data-profile-security-provider]');
  const linkButton = panel.getByRole('button', { name: 'Link Facebook account' });
  await expect(linkButton).toBeVisible();
  await linkButton.click();
  await expect(page.getByRole('heading', { name: 'Confirm your account' })).toBeVisible();
  await expect(page).toHaveURL(origin + '/facebook-login/callback');
  expect(mock.counts().completeCalls).toBe(0);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key)).toBeNull();
  await page.getByLabel('Your application account password (not your Facebook password)').fill('local-password');
  await page.getByLabel('Authenticator or recovery code (if enabled)').fill('123456');
  await page.getByRole('button', { name: 'Link Facebook account' }).click();
  await expect(page.getByRole('status')).toContainText('Facebook account linked.');
  expect(mock.counts().completeCalls).toBe(1);
  expect(mock.counts().externalCalls).toBe(0);
  mock.disable();
  await page.getByRole('link', { name: 'Back to profile' }).click();
  await expect(panel).toContainText('Facebook sign-in is currently disabled.');
  await panel.getByRole('button', { name: 'Unlink Facebook account' }).click();
  await panel.getByLabel('Your application account password (not your Facebook password)').fill('local-password');
  await panel.getByRole('button', { name: 'Cancel' }).click();
  expect(mock.counts().unlinkCalls).toBe(0);
  await panel.getByRole('button', { name: 'Unlink Facebook account' }).click();
  await expect(panel.getByLabel('Your application account password (not your Facebook password)')).toHaveValue('');
  await panel.getByLabel('Your application account password (not your Facebook password)').fill('local-password');
  await panel.getByRole('button', { name: 'Unlink Facebook account' }).click();
  await expect(page).toHaveURL(/\/login$/);
  expect(mock.counts()).toEqual({ externalCalls: 0, completeCalls: 1, unlinkCalls: 1, logoutCalls: 1 });
  await page.goto(origin + '/profile?tab=security');
  await expect(page).toHaveURL(/\/login$/);
});

test('disabled provider does not expose the login action', async ({ page }) => {
  await fixture(page, { enabled: false, linked: false });
  const response = page.waitForResponse(r => new URL(r.url()).pathname === '/apiopen/facebook-login/status');
  await page.goto(origin + '/login');
  await response;
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Continue with Facebook' })).toHaveCount(0);
});
