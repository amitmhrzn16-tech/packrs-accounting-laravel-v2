import { describe, expect, it } from 'vitest';
import { linkDays, readDailyCash } from '../dailyCashLink';
import type { Gap } from '../moneyCheck';
import { where } from '../moneyCheckWhere';

const gap = (over: Partial<Gap> = {}): Gap => ({
  id: 'g1', kind: 'fonepay', what: 'not_arrived', subject: 'Ravi Lama', staff_id: 's1', date: '2026-12-22',
  expected: 5000, found: 0, difference: -5000, detail: {}, first_seen_at: '2026-12-26T15:15:00Z', ...over,
});
/** What Daily Cash reads back from the button's address. */
const opens = (g: Gap) => {
  const [page, query] = where(g).page.to.split('?');
  return { page, link: readDailyCash(new URLSearchParams(query)) };
};

describe('Open Daily Cash on a Money Check line', () => {
  it("opens on the rider and the entry's day", () => {
    for (const what of ['not_arrived', 'swapped', 'short', 'over']) {
      expect(opens(gap({ what })), what).toEqual({ page: 'daily-cash', link: { staff_id: 's1', from: '2026-12-22', to: '2026-12-22' } });
    }
  });

  it('opens on every day the entry can be on when a payment has none', () => {
    expect(opens(gap({ what: 'no_entry', date: '2027-01-02' })).link).toEqual({ staff_id: 's1', from: '2026-12-29', to: '2027-01-03' });
  });

  it('never puts a name in the address, and works without a staff member', () => {
    expect(where(gap()).page.to).not.toContain('Ravi');
    expect(opens(gap({ staff_id: null })).link?.staff_id).toBe('all');
  });

  it('leaves the other pages as they were', () => {
    expect(where(gap({ kind: 'handover', what: 'short' })).page.to).toBe('rider-cod-check');
  });

  it('opens as usual on an address with no days, or days that make no sense', () => {
    for (const q of ['', 'staff=s1', 'from=2026-12-22', 'from=2026-02-31&to=2026-03-02', 'from=2026-12-23&to=2026-12-22', 'from=x&to=y']) {
      expect(readDailyCash(new URLSearchParams(q)), q).toBeNull();
    }
  });

  it('says the days in words', () => {
    expect(linkDays({ from: '2026-12-22', to: '2026-12-22' })).toBe('22 Dec');
    expect(linkDays({ from: '2026-12-29', to: '2027-01-03' })).toBe('29 Dec to 3 Jan');
  });
});
