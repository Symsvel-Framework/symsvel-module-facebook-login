import { describe, expect, it } from 'vitest';
import { moduleId } from '../src/lib/modules/facebook-login';

describe('facebook-login module', () => {
  it('exports its identifier', () => {
    expect(moduleId).toBe('facebook-login');
  });
});
