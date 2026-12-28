import { describe, expect, it } from 'vitest';
import { amount, checkLine, days, filtered, inOrder, NO_FILTER, sentence, WHO, type Check, type Filter, type Gap, type Who } from '../moneyCheck';

const gap = (over: Partial<Gap> = {}): Gap => ({
  id: 'g1', kind: 'handover', what: 'short', subject: 'Ravi Lama', staff_id: 's1', date: '2026-12-14',
  expected: 5000, found: 4600, difference: -400,
  detail: { dates: ['2026-12-14'], entry_dates: ['2026-12-14'] },
  first_seen_at: '2026-12-16T15:15:00Z', ...over,
});

const check = (over: Partial<Check> = {}): Check => ({
  name: 'handover', can: true, why: null, matched: 61, waiting: 0, open: 3, missing: 0, extra: 0, from: '2026-12-20', ...over,
});

describe('money check', () => {
  it('writes days the short way', () => {
    expect(days(['2026-12-15', '2026-12-14', '2026-12-14'])).toBe('14 and 15 Dec');
    expect(days(['2026-12-14', '2026-12-15', '2026-12-16'])).toBe('14, 15 and 16 Dec');
    expect(days(['2026-11-30', '2026-12-01'])).toBe('30 Nov and 1 Dec');
    expect(days([])).toBe('');
  });

  it('names the entry date only when it is another day', () => {
    expect(sentence(gap())).not.toContain('dated');
    expect(sentence(gap({ detail: { dates: ['2026-12-14'], entry_dates: ['2026-12-13'] } }))).toContain('dated 13 Dec');
  });

  it('has its own sentence for everything the check can find', () => {
    const all: [Gap['kind'], string][] = [
      ['handover', 'no_entry'], ['handover', 'no_delivery'], ['handover', 'short'], ['handover', 'over'],
      ['fonepay', 'not_arrived'], ['fonepay', 'swapped'], ['fonepay', 'short'], ['fonepay', 'over'], ['fonepay', 'no_entry'],
      ['settled', 'not_in_bank'], ['settled', 'short'], ['settled', 'over'], ['payout', 'failed'], ['payout', 'not_in_bank'], ['transfer', 'not_in_bank'], ['cashout', 'paid_twice'], ['cashout', 'differs'], ['cashout', 'not_paid'],
    ];
    for (const [kind, what] of all) {
      const said = sentence(gap({ kind, what, detail: { dates: ['2026-12-14'], entry_dates: ['2026-12-14'], arrived: ['2026-12-15'] } }));
      expect(said, `${kind}:${what}`).not.toContain('expected,');
      expect(said).not.toMatch(/undefined|NaN/);
    }
  });

  it('shows no amount for a swap', () => {
    expect(amount(gap({ difference: 0 }))).toBe('');
    expect(amount(gap())).toMatch(/^−/);
    expect(amount(gap({ difference: 400 }))).toMatch(/^\+/);
  });

  it('never calls a failed payment paid', () => {
    const failed = gap({ kind: 'payout', what: 'failed', detail: { marked_paid: true } });
    expect(sentence(failed)).toContain('failed on 14 Dec, and nothing shows that it was sent again. Its cashout is marked paid.');
    expect(sentence(gap({ kind: 'payout', what: 'failed', detail: {} }))).not.toContain('marked paid');
  });

  it('puts riders first, then staff, vendors and the rest, by name and with numbers that run on', () => {
    const groups = inOrder([
      gap({ id: 't', kind: 'transfer', what: 'not_in_bank', subject: 'A deposit', staff_id: null, difference: -61000 }),
      gap({ id: 'v', kind: 'cashout', what: 'not_paid', subject: 'Best Shop', staff_id: null }),
      gap({ id: 'o', kind: 'settled', what: 'not_in_bank', subject: 'Anil Shah', staff_id: 's9', position: 'Accountant' }),
      gap({ id: 'a', subject: 'ravi Lama', position: 'Rider', difference: 100 }),
      gap({ id: 'b', subject: 'Mina Gurung', staff_id: 's2', position: 'Senior rider', date: '2026-12-16' }),
      gap({ id: 'c', subject: 'ravi Lama', position: 'Rider', date: '2026-12-12' }),
    ]);
    expect(groups.map((g) => [g.who, g.subject, g.first])).toEqual([
      ['rider', 'Mina Gurung', 1], ['rider', 'ravi Lama', 2], ['staff', 'Anil Shah', 4], ['vendor', 'Best Shop', 5], ['other', 'A deposit', 6],
    ]);
    expect(groups[1].gaps.map((g) => g.id)).toEqual(['c', 'a']);
    expect(groups[1].net).toBe(-300);
  });

  it('keeps two riders of the same name apart, and a DMS name nobody linked with the riders', () => {
    const groups = inOrder([gap({ id: 'a' }), gap({ id: 'b', staff_id: 's2' }), gap({ id: 'c', staff_id: null, subject: 'Unknown' })]);
    expect(groups.map((g) => [g.who, g.gaps.length])).toEqual([['rider', 1], ['rider', 1], ['rider', 1]]);
  });

  it('gives every kind of line a place, so none is hidden', () => {
    const all = (['handover', 'fonepay', 'settled', 'transfer', 'cashout', 'payout'] as const).flatMap((kind) => ['failed', 'short'].map((what) => gap({ id: kind + what, kind, what, staff_id: null })));
    expect(inOrder(all).reduce((n, g) => n + g.gaps.length, 0)).toBe(all.length);
    expect(filtered(all, NO_FILTER)).toHaveLength(all.length);
    const bySection = (Object.keys(WHO) as Who[]).reduce((n, w) => n + filtered(all, { ...NO_FILTER, person: `all:${w}` }).length, 0);
    expect(bySection).toBe(all.length);
  });

  it('filters by person, place and missing or extra, together', () => {
    const all = [gap({ id: 'a' }), gap({ id: 'b', kind: 'fonepay', difference: 50 }), gap({ id: 'c', staff_id: 's2' }), gap({ id: 'd', kind: 'fonepay', what: 'swapped', difference: 0 })];
    const ids = (f: Partial<Filter>) => filtered(all, { ...NO_FILTER, ...f }).map((g) => g.id);
    expect(ids({ person: 's1' })).toEqual(['a', 'b', 'd']);
    expect(ids({ person: 's1', place: 'fonepay' })).toEqual(['b', 'd']);
    expect(ids({ way: 'missing' })).toEqual(['a', 'c']);
    expect(ids({ person: 's1', place: 'fonepay', way: 'extra' })).toEqual(['b']);
  });

  it('says what a check could not tell, and never a zero in its place', () => {
    expect(checkLine(check({ can: false, why: 'no_statement' }))).toContain("Can't tell yet");
    expect(checkLine(check({ waiting: 4 }))).toBe('61 agree · 4 too new to tell · from 20 Dec');
    expect(checkLine(check({ from: undefined, covered: [{ from: '2026-11-01', to: '2026-11-30' }] }))).toBe('61 agree · statement 1 Nov to 30 Nov');
  });
});
