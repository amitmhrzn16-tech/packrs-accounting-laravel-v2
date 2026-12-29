import { describe, expect, it } from 'vitest';
import { listForDates, localDay, localDaysAgo, needsPull, thisMonth, wholeRange } from '@/lib/codDates';

const today = [{ id: 1 }, { id: 2 }];
const waiting = [{ id: '2' }, { id: 3 }, { id: 4 }];

describe('listForDates', () => {
  it('lists only the picked days, and counts what waits on other days', () => {
    expect(listForDates(today, waiting, true)).toEqual({ rows: today, elsewhere: 2 });
  });

  it('shows none for a day with none, whatever waits elsewhere', () => {
    expect(listForDates([], waiting, true)).toEqual({ rows: [], elsewhere: 3 });
  });

  it('adds older ones still waiting to the window the page opens on, once each', () => {
    const { rows, elsewhere } = listForDates<{ id: string | number }>(today, waiting, false);
    expect(rows.map((r) => String(r.id))).toEqual(['1', '2', '3', '4']);
    expect(elsewhere).toBe(0);
  });
});

describe('the shortcuts', () => {
  // 02:00 in the morning on this device, the hours when UTC is still a day behind in Nepal.
  const early = new Date(2026, 11, 29, 2, 0);

  it('take today from the clock on the wall', () => {
    expect(localDay(early)).toBe('2026-12-29');
  });

  it('start the month on the 1st, not the last day of the one before', () => {
    expect(thisMonth(early)).toEqual({ from: '2026-12-01', to: '2026-12-29' });
  });

  it('count back over the end of a month', () => {
    expect(localDaysAgo(30, early)).toBe('2026-11-29');
  });
});

describe('needsPull', () => {
  const ask = { from: '2026-12-01', to: '2026-12-15', kept: 0, filtered: false, canPull: true, asked: new Set<string>() };

  it('asks once for dates nothing is kept for', () => {
    expect(needsPull(ask)).toBe(true);
    expect(needsPull({ ...ask, asked: new Set(['2026-12-01:2026-12-15']) })).toBe(false);
  });

  it('does not ask when the dates are kept, a filter hides them, or the person may not', () => {
    expect(needsPull({ ...ask, kept: 3 })).toBe(false);
    expect(needsPull({ ...ask, filtered: true })).toBe(false);
    expect(needsPull({ ...ask, canPull: false })).toBe(false);
  });

  it('waits for both dates, in order', () => {
    expect(wholeRange('2026-12-01', '')).toBe(false);
    expect(wholeRange('0002-12-01', '2026-12-15')).toBe(false);
    expect(wholeRange('2026-12-16', '2026-12-15')).toBe(false);
    expect(wholeRange('2026-12-15', '2026-12-15')).toBe(true);
  });
});
