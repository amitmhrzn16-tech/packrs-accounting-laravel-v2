import { beforeEach, describe, expect, it, vi } from 'vitest';
import { RIDER_NEWS, markNewsSeen, missedLine, seenNews, unseenNews } from '../riderNews';

let store: Record<string, string>;

beforeEach(() => {
  store = {};
  vi.stubGlobal('localStorage', {
    getItem: (k: string) => store[k] ?? null,
    setItem: (k: string, v: string) => { store[k] = v; },
  });
});

describe('rider news', () => {
  it('shows each entry until the rider closes it', () => {
    expect(unseenNews('r1')).toEqual(RIDER_NEWS);
    markNewsSeen('r1', RIDER_NEWS);
    expect(unseenNews('r1')).toEqual([]);
  });

  it('keeps riders who share a phone apart', () => {
    markNewsSeen('r1', RIDER_NEWS);
    expect(unseenNews('r2')).toEqual(RIDER_NEWS);
  });

  it('shows only the newer entry to a rider who closed the older one', () => {
    markNewsSeen('r1', RIDER_NEWS);
    const next = { id: 'next', date: '2027-01-05', title: 'Next', points: ['One'] };
    expect(unseenNews('r1', [next, ...RIDER_NEWS])).toEqual([next]);
    markNewsSeen('r1', [next]);
    expect(seenNews('r1')).toEqual([...RIDER_NEWS.map((n) => n.id), 'next']);
  });

  it('survives storage it cannot read or write', () => {
    store['rider-news-seen:r1'] = '{broken';
    expect(unseenNews('r1')).toEqual(RIDER_NEWS);
    vi.stubGlobal('localStorage', { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } });
    expect(() => markNewsSeen('r1', RIDER_NEWS)).not.toThrow();
    expect(unseenNews('r1')).toEqual(RIDER_NEWS);
  });

  it('has a different id for every entry', () => {
    expect(new Set(RIDER_NEWS.map((n) => n.id)).size).toBe(RIDER_NEWS.length);
  });

  it('counts only days that were missed', () => {
    expect(missedLine(0, 'Rs 0')).toBeNull();
    expect(missedLine(1, 'Rs 500')).toBe('You have 1 missed day to hand in, Rs 500.');
    expect(missedLine(3, 'Rs 900')).toBe('You have 3 missed days to hand in, Rs 900.');
  });
});
