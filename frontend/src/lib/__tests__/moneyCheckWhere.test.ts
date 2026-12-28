import { describe, expect, it } from 'vitest';
import type { Check, Gap } from '../moneyCheck';
import { digitsSwapped, PLACES, where, whereMost } from '../moneyCheckWhere';

const gap = (over: Partial<Gap> = {}): Gap => ({
  id: 'g1', kind: 'handover', what: 'short', subject: 'Ravi Lama', staff_id: 's1', date: '2026-12-14',
  expected: 5000, found: 4600, difference: -400,
  detail: { dates: ['2026-12-14'], entry_dates: ['2026-12-14'] },
  first_seen_at: '2026-12-16T15:15:00Z', ...over,
});

const check = (name: Check['name'], open: number): Check => ({ name, can: true, why: null, matched: 1, waiting: 0, open, missing: 0, extra: 0 });

const ALL: [Gap['kind'], string][] = [
  ['handover', 'no_entry'], ['handover', 'no_delivery'], ['handover', 'short'], ['handover', 'over'],
  ['fonepay', 'not_arrived'], ['fonepay', 'swapped'], ['fonepay', 'short'], ['fonepay', 'over'], ['fonepay', 'no_entry'],
  ['settled', 'not_in_bank'], ['settled', 'short'], ['settled', 'over'], ['payout', 'failed'], ['payout', 'not_in_bank'],
  ['transfer', 'not_in_bank'], ['cashout', 'paid_twice'], ['cashout', 'differs'], ['cashout', 'not_paid'],
];

describe('where the error is', () => {
  it('explains everything the check can find, with nothing left blank', () => {
    for (const [kind, what] of ALL) {
      for (const detail of [{ dates: ['2026-12-14'], entry_dates: ['2026-12-14'], arrived: ['2026-12-15'], reference: '25480', number: '1001', from: 'wallet' }, {}]) {
        const w = where(gap({ kind, what, detail }));
        expect(w.wrong, `${kind}:${what}`).not.toContain('The two do not match');
        expect(w.causes.length, `${kind}:${what}`).toBeGreaterThan(0);
        expect(w.ends[1].name).toBe(PLACES[kind][1]);
        expect(JSON.stringify(w)).not.toMatch(/undefined|NaN|null| {2}/);
      }
    }
  });

  it('says nothing about the reason when the records show nothing', () => {
    expect(where(gap()).shows).toEqual([]);
  });

  it('names the parcel for exactly what is missing', () => {
    const w = where(gap({ detail: { dates: ['2026-12-14'], entry_dates: ['2026-12-14'], parcels: 9, same_parcels: ['P-7'] } }));
    expect(w.ends[0].says).toContain('9 parcels');
    expect(w.shows).toHaveLength(1);
    expect(w.shows[0]).toContain('Parcel P-7 has a COD of');
  });

  it('tells of a rejected entry, a second entry, a parcel without cash and a name nobody linked', () => {
    const shows = where(gap({ detail: {
      dates: ['2026-12-14'], rejected: [{ date: '2026-12-14', amount: 5000 }], twice: ['2026-12-13'],
      no_cash: { group: 'Online Pay', numbers: ['P-1', 'P-2'] }, not_linked: true,
    } })).shows.join(' ');
    for (const word of ['was rejected', 'on 13 Dec', 'Parcels P-1 and P-2 are marked Online Pay', 'not linked']) expect(shows).toContain(word);
  });

  it('sees two digits that changed places, and only that', () => {
    expect(digitsSwapped(5400, 4500)).toBe(true);
    expect(digitsSwapped(5000, 4600)).toBe(false);
    expect(digitsSwapped(5430, 3450)).toBe(false);
    expect(digitsSwapped(5000, 500)).toBe(false);
    expect(digitsSwapped(5000, 5000)).toBe(false);
    expect(where(gap({ expected: 5400, found: 4500, difference: -900 })).shows[0]).toContain('typing mistake');
  });

  it('puts two lines together that can be the same money', () => {
    const short = gap();
    const extra = gap({ id: 'g2', what: 'over', difference: 400, date: '2026-12-20' });
    expect(where(short, [short, extra]).shows[0]).toContain('Ravi Lama also has');
    // Two of them, and nobody can say which.
    expect(where(short, [short, extra, gap({ id: 'g3', difference: 400 })]).shows).toEqual([]);

    const sita = (date: string) => gap({ id: 'g4', subject: 'Sita Rai', staff_id: 's2', difference: 400, date });
    expect(where(short, [short, sita('2026-12-15')]).shows[0]).toContain('wrong name');
    expect(where(short, [short, sita('2026-12-25')]).shows).toEqual([]);
  });

  it('never calls the reason known for a payment that failed', () => {
    const w = where(gap({ kind: 'payout', what: 'failed', detail: { marked_paid: true } }));
    expect(w.shows[0]).toContain('marked paid');
    expect(w.causes[0]).toContain('does not give the reason');
  });

  it('says which place has the most', () => {
    expect(whereMost([check('handover', 0)])).toBeNull();
    expect(whereMost([check('handover', 1), check('cashout', 0)])).toBe("The one difference is between DMS and Rider's entry.");
    expect(whereMost([check('handover', 5), check('cashout', 2)])).toBe("5 of 7 differences are between DMS and Rider's entry.");
    expect(whereMost([check('handover', 0), check('cashout', 3)])).toBe('All 3 differences are between Cashout and Bank.');
    expect(whereMost([check('handover', 2), check('cashout', 2), check('transfer', 1)])).toBe('5 differences, in 3 places.');
  });
});
