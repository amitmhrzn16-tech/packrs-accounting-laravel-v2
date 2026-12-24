import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readPageLoads, startPage, trackRead } from '../loads';

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

describe('what the page is still waiting for', () => {
  it('settles once every read is back, not between two of them', () => {
    startPage();
    const first = trackRead();
    vi.advanceTimersByTime(500);
    expect(readPageLoads().settled).toBe(false);
    first();
    vi.advanceTimersByTime(50);
    const second = trackRead();
    vi.advanceTimersByTime(500);
    expect(readPageLoads().settled).toBe(false);
    second();
    vi.advanceTimersByTime(200);
    expect(readPageLoads()).toEqual({ settled: true, problem: null });
  });

  it('keeps a failure in view until the page is asked for again', () => {
    startPage();
    const lost = trackRead();
    const fine = trackRead();
    lost('offline');
    fine();
    vi.advanceTimersByTime(200);
    expect(readPageLoads()).toEqual({ settled: true, problem: 'offline' });
    startPage();
    expect(readPageLoads().problem).toBeNull();
  });

  it('ignores a late answer to the page before', () => {
    startPage();
    const late = trackRead();
    startPage();
    late('server');
    vi.advanceTimersByTime(200);
    expect(readPageLoads()).toEqual({ settled: true, problem: null });
  });

  it('shows what there is when a read hangs', () => {
    startPage();
    trackRead();
    vi.advanceTimersByTime(8000);
    expect(readPageLoads().settled).toBe(true);
  });
});
