import { describe, expect, it } from 'vitest';
import { confirmedUnlink, profileActions, readProfileStatus } from './profile';
describe('Facebook profile actions', () => {
  it.each([[true, false, true, false], [true, true, false, true], [false, false, false, false], [false, true, false, true]])(
    'enabled=%s linked=%s yields link=%s unlink=%s', (enabled, linked, link, unlink) => {
      expect(profileActions(readProfileStatus({ enabled, linked }))).toEqual({ link, unlink });
    });
  it.each([null, {}, { enabled: 'true', linked: false }, { enabled: true }, { enabled: false, linked: 1 }])(
    'rejects invalid status %j', value => { expect(() => readProfileStatus(value)).toThrow(); });
  it('requires explicit unlink and revocation confirmation', () => {
    expect(confirmedUnlink({ status: 'unlinked', session_revoked: true })).toBe(true);
    expect(confirmedUnlink({ status: 'unlinked', session_revoked: false })).toBe(false);
    expect(confirmedUnlink({ status: 'unlinked' })).toBe(false);
    expect(confirmedUnlink({ status: 'linked', session_revoked: true })).toBe(false);
    expect(confirmedUnlink(null)).toBe(false);
  });
});
