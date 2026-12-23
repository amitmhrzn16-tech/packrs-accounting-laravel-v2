import { describe, expect, it } from 'vitest';
import { gapsIn, latest, monthName, notAtWork } from '../hrAnalytics';

const none = { no_join_date: 0, left_without_a_day: 0, fingerprint_users: 49, fingerprint_not_linked: 0 };
const connected = { connected: true, read_at: null, error: null, summary: null, forms: { waiting: 0, approved: 0, rejected: 0 } };

describe('hr analytics wording', () => {
  it('names a month without a timezone moving it', () => {
    expect(monthName('2026-01')).toBe('Jan');
    expect(monthName('2026-12', true)).toBe('Dec 2026');
  });

  it('takes the newest month that has a figure', () => {
    const rows = [{ n: 1 }, { n: 2 }, { n: 0 }];
    expect(latest(rows, (r) => r.n > 0)).toEqual({ n: 2 });
    expect(latest([], () => true)).toBeUndefined();
  });

  it('keeps nothing marked apart from nobody absent', () => {
    expect(notAtWork(null)).toBeNull();
    expect(notAtWork(100)).toBe(0);
    expect(notAtWork(92.3)).toBe(7.7);
  });

  it('says what is missing and nothing when nothing is', () => {
    expect(gapsIn(none, connected)).toEqual([]);
    const said = gapsIn({ ...none, no_join_date: 1, fingerprint_not_linked: 44 }, { ...connected, connected: false });
    expect(said.map((g) => g.page)).toEqual(['fingerprint-punches', 'staff', 'hr-onboarding']);
    expect(said[0].text).toContain('44 of 49');
    expect(said[1].text).toContain('1 active staff has');
  });

  it('leaves pay out when the answer did', () => {
    expect(gapsIn({ ...none, no_salary_this_month: 3 }, connected)).toHaveLength(1);
    expect(gapsIn(none, connected)).toHaveLength(0);
  });
});
