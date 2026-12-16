import { describe, it, expect } from 'vitest';
import { chunkPlan, uploadId } from '../src/lib/chunk.js';

describe('chunkPlan', () => {
  it('covers every byte exactly once, in order', () => {
    for (const [size, step] of [[0, 5], [1, 5], [5, 5], [6, 5], [10_000_001, 1_000_000], [17, 4]]) {
      const plan = chunkPlan(size, step);
      expect(plan[0][0]).toBe(0);
      expect(plan.at(-1)[1]).toBe(size);
      plan.forEach(([a, b], i) => {
        expect(b - a).toBeLessThanOrEqual(step);
        if (i) expect(a).toBe(plan[i - 1][1]);
      });
      expect(plan.length).toBe(Math.max(1, Math.ceil(size / step)));
    }
  });
});

describe('uploadId', () => {
  it('is 32 lowercase hex chars and unique', () => {
    const ids = new Set(Array.from({ length: 50 }, uploadId));
    expect(ids.size).toBe(50);
    for (const id of ids) expect(id).toMatch(/^[0-9a-f]{32}$/);
  });
});
