import { describe, it, expect, vi } from 'vitest';
import { stableUnit, stampedeDelayMs, withBackoff } from '../../gyanamexam/src/utils/stampede.js';

describe('stampede utils', () => {
  it('computes deterministic stableUnit in [0, 1)', () => {
    const u1 = stableUnit('GIIT202622');
    const u2 = stableUnit('GIIT202622');
    expect(u1).toBe(u2);
    expect(u1).toBeGreaterThanOrEqual(0);
    expect(u1).toBeLessThan(1);
    expect(stableUnit('GIIT202620')).not.toBe(u1);
  });

  it('returns bounded stampedeDelayMs', () => {
    for (let i = 0; i < 20; i++) {
      const ms = stampedeDelayMs(`S${i}`, 5000, 500);
      expect(ms).toBeGreaterThanOrEqual(0);
      expect(ms).toBeLessThan(5500);
    }
  });

  it('retries 5xx/429 errors and succeeds', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    let calls = 0;
    const result = await withBackoff(async () => {
      calls++;
      if (calls === 1) throw Object.assign(new Error('rate limited'), { status: 429 });
      if (calls === 2) throw Object.assign(new Error('server error'), { status: 503 });
      return 'ok';
    }, { retries: 3, baseMs: 1, maxMs: 5, label: 'test' });
    expect(result).toBe('ok');
    expect(calls).toBe(3);
    warn.mockRestore();
  });

  it('does not retry non-retryable 4xx errors', async () => {
    let calls = 0;
    await expect(withBackoff(async () => {
      calls++;
      throw Object.assign(new Error('forbidden'), { status: 403 });
    }, { retries: 3, baseMs: 1, maxMs: 5 })).rejects.toThrow('forbidden');
    expect(calls).toBe(1);
  });
});
