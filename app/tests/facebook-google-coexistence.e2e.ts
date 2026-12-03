import { expect, test, type Page } from '@playwright/test';

test.use({ locale: 'en-US' });
const origin = 'http://localhost:4173';
const token = 'a'.repeat(43);
const tokens = { access_token: token, expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer' };
type Provider = 'facebook' | 'google';
const providers = ['facebook', 'google'] as const;
const names = { facebook: 'Facebook', google: 'Google' };
const states = { facebook: 'f'.repeat(43), google: 'g'.repeat(43) };
const proofs = { facebook: 'p'.repeat(43), google: 'q'.repeat(43) };
const key = (provider: Provider) => 'symsvel.' + provider + '-login.attempt';
const callback = (provider: Provider, state = states[provider]) =>
  origin + '/' + provider + '-login/callback?code=fixture-code&state=' + state;

async function fixture(page: Page, disabled?: Provider) {
  let authenticated = false;
  const exchanges: Provider[] = [];
  const starts: Provider[] = [];
  const thirdParty: string[] = [];
  const pendingProof: Partial<Record<Provider, string>> = {};
  let releaseStart: (() => void) | undefined;
  const gate = new Promise<void>(resolve => { releaseStart = resolve; });
  await page.route('**/apiopen/project*', route => route.fulfill({ json: { data: { name: 'Dual provider QA' } } }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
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
  for (const provider of providers) {
    await page.route('**/apiopen/' + provider + '-login/status?*', route =>
      route.fulfill({ json: { enabled: disabled !== provider } }));
    await page.route('**/api/' + provider + '-login/profile/status?*', async route => {
      expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
      return route.fulfill({ json: { enabled: disabled !== provider, linked: provider === 'google' } });
    });
    await page.route('**/apiopen/' + provider + '-login/start?*', async route => {
      starts.push(provider);
      const proof = route.request().postDataJSON().browser_proof;
      expect(proof).toMatch(/^[A-Za-z0-9_-]{43}$/);
      pendingProof[provider] = proof;
      await gate;
      const url = new URL(provider === 'facebook' ? 'https://www.facebook.com/v27.0/dialog/oauth' : 'https://accounts.google.com/o/oauth2/v2/auth');
      url.search = new URLSearchParams({
        state: states[provider], redirect_uri: origin + '/' + provider + '-login/callback',
        response_type: 'code', client_id: '123', code_challenge_method: 'S256'
      }).toString();
      return route.fulfill({ json: { authorization_url: url.href } });
    });
    await page.route('**/apiopen/auth/browser/external/' + provider + '?*', async route => {
      exchanges.push(provider);
      expect(route.request().postDataJSON()).toEqual({
        code: 'fixture-code', state: states[provider], browser_proof: pendingProof[provider] ?? proofs[provider]
      });
      expect(new URL(page.url()).search).toBe('');
      expect((await route.request().allHeaders()).referer).toBeUndefined();
      authenticated = true;
      return route.fulfill({ json: tokens });
    });
  }
  for (const [host, provider] of [['www.facebook.com', 'facebook'], ['accounts.google.com', 'google']] as const) {
    await page.route('https://' + host + '/**', route => {
      thirdParty.push(provider);
      return route.fulfill({ status: 302, headers: { location: callback(provider) } });
    });
  }
  return { exchanges, starts, thirdParty, release: () => releaseStart?.() };
}

for (const provider of providers) {
  test(provider + ' owns its login and disables competing actions until redirect', async ({ page }) => {
    const mock = await fixture(page);
    const other = provider === 'facebook' ? 'google' : 'facebook';
    await page.goto(origin + '/login');
    const selected = page.getByRole('button', { name: 'Continue with ' + names[provider] });
    const competing = page.getByRole('button', { name: 'Continue with ' + names[other] });
    await expect(selected).toBeVisible();
    await expect(competing).toBeVisible();
    expect(mock.thirdParty).toEqual([]);
    await selected.click();
    try {
      await expect.poll(() => mock.starts).toEqual([provider]);
      await expect(competing).toBeDisabled();
      await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeDisabled();
    } finally {
      mock.release();
    }
    await expect(page).toHaveURL(/\/dashboard$/);
    expect(mock.thirdParty).toEqual([provider]);
    expect(mock.exchanges).toEqual([provider]);
    expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key(provider))).toBeNull();
  });
}

test('foreign state cannot consume the other provider browser attempt', async ({ page }) => {
  const mock = await fixture(page);
  await page.goto(origin + '/login');
  await expect(page.getByRole('button', { name: 'Continue with Facebook' })).toBeVisible();
  await page.evaluate(({ fb, google }) => {
    const expiresAt = Date.now() + 300_000;
    sessionStorage.setItem(fb.key, JSON.stringify({ mode: 'login', state: fb.state, proof: fb.proof, expiresAt }));
    sessionStorage.setItem(google.key, JSON.stringify({ mode: 'login', state: google.state, proof: google.proof, expiresAt }));
  }, {
    fb: { key: key('facebook'), state: states.facebook, proof: proofs.facebook },
    google: { key: key('google'), state: states.google, proof: proofs.google }
  });
  await page.goto(callback('facebook', states.google));
  await expect(page.getByRole('alert')).toContainText('Facebook sign-in could not be completed');
  expect(mock.exchanges).toEqual([]);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key('facebook'))).toBeNull();
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key('google'))).not.toBeNull();
  await page.goto(callback('google'));
  await expect(page).toHaveURL(/\/dashboard$/);
  expect(mock.exchanges).toEqual(['google']);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key('google'))).toBeNull();
});

test('disabled Facebook leaves Google available and both native profile panels independent', async ({ page }) => {
  await fixture(page, 'facebook');
  const status = page.waitForResponse(response => new URL(response.url()).pathname === '/apiopen/facebook-login/status');
  await page.goto(origin + '/login');
  await status;
  await expect(page.getByRole('button', { name: 'Continue with Google' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Continue with Facebook' })).toHaveCount(0);
  await page.getByLabel('Email address').fill('profile@example.test');
  await page.getByLabel('Password', { exact: true }).fill('local-password');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await page.getByRole('link', { name: 'My profile' }).click();
  await page.getByRole('link', { name: 'Security' }).click();
  const panels = page.locator('[data-profile-security-provider]');
  await expect(panels).toHaveCount(2);
  const fb = panels.filter({ has: page.getByRole('heading', { name: 'Facebook sign-in', exact: true }) });
  const google = panels.filter({ has: page.getByRole('heading', { name: 'Google sign-in', exact: true }) });
  await expect(fb).toContainText('Facebook sign-in is currently disabled.');
  await expect(fb.getByRole('button', { name: 'Link Facebook account' })).toHaveCount(0);
  await expect(google).toContainText('Google account linked.');
  await expect(google.getByRole('button', { name: 'Unlink Google account' })).toBeVisible();
});
