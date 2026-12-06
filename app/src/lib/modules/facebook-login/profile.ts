export type ProfileStatus = { enabled: boolean; linked: boolean };
export function readProfileStatus(value: unknown): ProfileStatus {
  if (!value || typeof value !== 'object') throw new Error('Invalid Facebook profile status');
  const status = value as Partial<ProfileStatus>;
  if (typeof status.enabled !== 'boolean' || typeof status.linked !== 'boolean') throw new Error('Invalid Facebook profile status');
  return { enabled: status.enabled, linked: status.linked };
}
export function profileActions(status: ProfileStatus) {
  return { link: status.enabled && !status.linked, unlink: status.linked };
}
export function confirmedUnlink(value: unknown): boolean {
  if (!value || typeof value !== 'object') return false;
  const result = value as { status?: unknown; session_revoked?: unknown };
  return result.status === 'unlinked' && result.session_revoked === true;
}
