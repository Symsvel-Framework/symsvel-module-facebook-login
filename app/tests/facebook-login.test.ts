import { describe, expect, it } from 'vitest';
import { prepareRedirect, readCallback, storageKey } from './flow';
import { facebookLabels } from './labels';
import en from '#lib/translations/facebook-login/en.js';
import fr from '#lib/translations/facebook-login/fr.js';

function storage(): Storage {
  const values = new Map<string, string>();
  return {
    get length() { return values.size; },
    clear: () => values.clear(),
    getItem: key => values.get(key) ?? null,
    setItem: (key, value) => { values.set(key, value); },
    removeItem: key => { values.delete(key); },
    key: index => [...values.keys()][index] ?? null
  };
}
const origin = 'https://app.example.test';
const state = 's'.repeat(43);
const proof = 'p'.repeat(43);
const now = 1000;
const authorization = new URL('https://www.facebook.com/v27.0/dialog/oauth');
authorization.search = new URLSearchParams({ state, redirect_uri: origin + '/facebook-login/callback',
  response_type: 'code', client_id: '123' }).toString();
const callback = new URL(origin + '/facebook-login/callback?code=fixture&state=' + state);

describe('Facebook browser-bound authorization', () => {
  it('stores only proof, mode, state and expiry, consumes once', () => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'login', origin, store, now);
    expect(JSON.parse(store.getItem(storageKey)!)).toEqual({ mode: 'login', state, proof, expiresAt: now + 300000 });
    expect(readCallback(callback, store, now)).toEqual({ mode: 'login', code: 'fixture', state, proof });
    expect(readCallback(callback, store, now)).toBeNull();
  });
  it.each(['https://evil.test/v27.0/dialog/oauth', 'https://www.facebook.com.evil.test/v27.0/dialog/oauth'])('rejects non-Facebook redirect %s', raw => {
    expect(() => prepareRedirect(raw + authorization.search, proof, 'login', origin, storage(), now)).toThrow();
  });
  it.each([origin + '/facebook-login/callback?error=access_denied&state=' + state,
    callback.href + '&state=' + state, callback.href + '&code=second',
    callback.href.replace(state, 'x'.repeat(43)), callback.href + '#fragment',
    callback.href + '#_=_&access_token=fixture', callback.href + '#%5F%3D%5F',
    callback.href + '&error=access_denied#_=_', callback.href + '&code=second#_=_',
    callback.href.replace(state, 'x'.repeat(43)) + '#_=_'])('rejects invalid response and consumes proof: %s', raw => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(new URL(raw), store, now)).toBeNull();
    expect(store.getItem(storageKey)).toBeNull();
  });
  it.each(['login', 'link'] as const)('accepts only the inert Meta fragment for %s and consumes once', mode => {
    const store = storage();
    prepareRedirect(authorization.href, proof, mode, origin, store, now);
    const url = new URL(callback.href + '#_=_');
    expect(readCallback(url, store, now)).toEqual({ mode, code: 'fixture', state, proof });
    expect(readCallback(url, store, now)).toBeNull();
    prepareRedirect(authorization.href, proof, mode, origin, store, now);
    expect(readCallback(url, store, now + 300000)).toBeNull();
    prepareRedirect(authorization.href, proof, mode, origin, store, now);
    const record = JSON.parse(store.getItem(storageKey)!);
    store.setItem(storageKey, JSON.stringify({ ...record, proof: 'invalid' }));
    expect(readCallback(url, store, now)).toBeNull();
  });
  it('rejects expired attempt and keeps link separate from login', () => {
    const store = storage();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(callback, store, now + 300000)).toBeNull();
    prepareRedirect(authorization.href, proof, 'link', origin, store, now);
    expect(readCallback(callback, store, now)?.mode).toBe('link');
  });
});

describe('Native Facebook translations', () => {
  it('provides the same nonempty keys for FR and EN and uses the native EN fallback', () => {
    expect(Object.keys(fr).sort()).toEqual(Object.keys(en).sort());
    for (const key of Object.keys(en) as (keyof typeof en)[]) {
      expect(en[key].trim()).not.toBe('');
      expect(fr[key].trim()).not.toBe('');
      expect(facebookLabels('fr-FR')[key]).toBe(fr[key]);
      expect(facebookLabels('en-GB')[key]).toBe(en[key]);
      expect(facebookLabels('de-DE')[key]).toBe(en[key]);
    }
  });
  it('maps each API error code in both languages', () => {
    for (const code of ['invalid_request', 'unauthorized', 'forbidden', 'unavailable'] as const) {
      expect(facebookLabels('fr')[code]).toBe(fr[code]);
      expect(facebookLabels('en')[code]).toBe(en[code]);
    }
  });
  it('rejects ambiguous or secret-bearing authorization URLs', () => {
    for (const extra of ['&client_id=456', '&response_type=token', '&redirect_uri=https://evil.test', '&client_secret=fixture']) {
      expect(() => prepareRedirect(authorization.href + extra, proof, 'login', origin, storage(), now)).toThrow();
    }
  });
});
