export type Mode = 'login' | 'link';
export type Attempt = { mode: Mode; state: string; proof: string; expiresAt: number };
export type Callback = { mode: Mode; code: string; state: string; proof: string };
export const storageKey = 'symsvel.facebook-login.attempt';
const opaque = /^[A-Za-z0-9_-]{43}$/;
export function browserProof(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(32));
  return btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

export function prepareRedirect(raw: unknown, proof: string, mode: Mode, origin: string, storage: Storage, now = Date.now()): URL {
  if (typeof raw !== 'string' || !opaque.test(proof)) throw new Error('Invalid authorization');
  const url = new URL(raw);
  const state = url.searchParams.get('state');
  if (url.origin !== 'https://www.facebook.com' || url.pathname !== '/v27.0/dialog/oauth' ||
    url.username || url.password || url.hash || !state || !opaque.test(state) ||
    url.searchParams.getAll('state').length !== 1 ||
    url.searchParams.getAll('redirect_uri').length !== 1 || url.searchParams.getAll('response_type').length !== 1 ||
    url.searchParams.has('client_secret') || url.searchParams.getAll('client_id').length !== 1 ||
    !/^[0-9]{1,32}$/.test(url.searchParams.get('client_id') ?? '') ||
    url.searchParams.get('redirect_uri') !== origin + '/facebook-login/callback' ||
    url.searchParams.get('response_type') !== 'code') {
    throw new Error('Invalid authorization');
  }
  const attempt: Attempt = { mode, state, proof, expiresAt: now + 300_000 };
  storage.setItem(storageKey, JSON.stringify(attempt));
  return url;
}

/** Caller strips the URL before any network request. Consume the tab record on every callback. */
export function readCallback(url: URL, storage: Storage, now = Date.now()): Callback | null {
  const raw = storage.getItem(storageKey);
  storage.removeItem(storageKey);
  // Meta can append the inert legacy fragment. Never accept fragment-supplied OAuth data.
  if (!raw || (url.hash && url.hash !== '#_=_') || url.searchParams.has('error') ||
    url.searchParams.getAll('code').length !== 1 || url.searchParams.getAll('state').length !== 1) return null;
  const code = url.searchParams.get('code');
  const state = url.searchParams.get('state');
  if (!code || code.length > 4096 || !state || !opaque.test(state)) return null;
  try {
    const attempt = JSON.parse(raw) as Partial<Attempt> | null;
    if (!attempt || (attempt.mode !== 'login' && attempt.mode !== 'link') ||
      attempt.state !== state || typeof attempt.proof !== 'string' || !opaque.test(attempt.proof) ||
      typeof attempt.expiresAt !== 'number' || !Number.isFinite(attempt.expiresAt) || attempt.expiresAt <= now) return null;
    return { mode: attempt.mode, code, state, proof: attempt.proof };
  } catch { return null; }
}
