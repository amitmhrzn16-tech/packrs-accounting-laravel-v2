import { describe, expect, it } from 'vitest';
import { dayNotes, dmsLine, missedLine, rejectedLine, type CodTotals, type MissedDay } from '../riderMissed';

const day = (d: Partial<MissedDay> = {}): MissedDay => ({
  date: '2026-12-10', status: 'missed', amount: 1500, delivered: 3, returned: 1, more_after_entry: false,
  rejected: null, maybe_in: null, read_at: null, can_read: true, ...d,
});
const totals = (t: Partial<CodTotals> = {}): CodTotals => ({
  transferred: 0, transferred_waiting: 0, rejected: 0, rejected_count: 0, rejected_open: 0, delivered_count: 0,
  delivered_prepaid: 0, dms_collection: 0, missed: 0, missed_days: 0, due: 0, unread_days: 0, counted_from: null, ...t,
});

describe('a missed day', () => {
  it('says what the DMS shows', () => {
    expect(dmsLine(day())).toBe('3 parcels delivered, 1 returned');
    expect(dmsLine(day({ delivered: 1, returned: 0 }))).toBe('1 parcel delivered');
    expect(dayNotes(day())).toEqual([]);
  });

  it('never gives a half-read amount as the whole one', () => {
    expect(dayNotes(day({ status: 'unread' }))[0]).toContain('may be too low');
    expect(dayNotes(day({ status: 'unread', can_read: false }))[0]).toContain('Ask the office');
    const never = day({ status: 'unread', amount: null, delivered: null, returned: null });
    expect(dmsLine(never)).toContain('has not been read');
    expect(dayNotes(never)[0]).not.toContain('too low');
  });

  it('warns before the same money is sent twice', () => {
    expect(dayNotes(day({ maybe_in: { date: '2026-12-09', amount: 1800 } }))[0]).toContain("don't send it again");
  });

  it('gives the reason it was rejected', () => {
    expect(dayNotes(day({ rejected: { amount: 900, comment: 'Bring the 100' } }))[0]).toBe('Rejected: Bring the 100. Correct it and send it again.');
    expect(dayNotes(day({ rejected: { amount: 900, comment: null } }))[0]).toBe('Rejected. Correct it and send it again.');
  });
});

describe('the lines under the totals', () => {
  it('keeps what is late apart from what is due and what is not known', () => {
    expect(missedLine(totals())).toBe('No missed days');
    const line = missedLine(totals({ missed: 2000, missed_days: 1, due: 300, unread_days: 2 }));
    expect(line).toMatch(/^1 day\. .*300\.00 more due today\. 2 days not read yet, not counted$/);
  });

  it('says how many rejected ones are still open', () => {
    expect(rejectedLine(totals())).toBe('None');
    expect(rejectedLine(totals({ rejected_count: 2, rejected_open: 1 }))).toBe('2 submissions, 1 to send again');
    expect(rejectedLine(totals({ rejected_count: 1 }))).toBe('1 submission, none left to send again');
  });
});
