import { describe, it, expect } from 'vitest';
import { createSeededRandom, shuffleArray, selectRandomQuestions } from '../../gyanamexam/src/utils/random.js';

describe('random utils', () => {
  it('generates deterministic sequences in [0, 1) for the same seed', () => {
    const r1 = createSeededRandom(12345);
    const r2 = createSeededRandom(12345);
    const seq1 = Array.from({ length: 10 }, () => r1());
    const seq2 = Array.from({ length: 10 }, () => r2());
    expect(seq1).toEqual(seq2);
    for (const v of seq1) {
      expect(v).toBeGreaterThanOrEqual(0);
      expect(v).toBeLessThan(1);
    }
  });

  it('shuffles deterministically without mutating original array', () => {
    const items = ['A', 'B', 'C', 'D', 'E', 'F'];
    const snapshot = [...items];
    const s1 = shuffleArray(items, 999);
    const s2 = shuffleArray(items, 999);
    expect(items).toEqual(snapshot);
    expect(s1).toEqual(s2);
    expect([...s1].sort()).toEqual([...items].sort());
  });

  it('selects exact count deterministically and validates boundaries', () => {
    const bank = Array.from({ length: 50 }, (_, i) => ({ id: i + 1 }));
    const pick1 = selectRandomQuestions(bank, 10, 42);
    const pick2 = selectRandomQuestions(bank, 10, 42);
    expect(pick1).toHaveLength(10);
    expect(pick1).toEqual(pick2);
    expect(new Set(pick1.map((q) => q.id)).size).toBe(10);

    expect(() => selectRandomQuestions('not-array', 1, 1)).toThrow(TypeError);
    expect(() => selectRandomQuestions(bank, 51, 1)).toThrow(RangeError);
    expect(() => selectRandomQuestions(bank, -1, 1)).toThrow(RangeError);
  });
});
