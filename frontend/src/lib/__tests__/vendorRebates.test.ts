import { describe, expect, it } from 'vitest';
import { nextWords, notYet, rateWords, shown, stepsOf, type RebateRow } from '../vendorRebates';

const row = (r: Partial<RebateRow>) => ({ vendor: 'Mint Leaf', state: 'open', rebate: 100, unit: 'parcel', next: null, ...r }) as RebateRow;

describe('vendor rebates', () => {
  it('says an amount in words', () => {
    expect(rateWords({ unit: 'parcel', rate: 10 })).toBe('Rs 10 a parcel');
    expect(rateWords({ unit: 'percent', rate: 7.5 })).toBe('7.5% of charges');
    expect(rateWords({ unit: 'percent', rate: 0 })).toBe('No rebate');
    expect(nextWords(row({ next: { from: 1000, rate: 10, more: 1 } }))).toBe('1 more parcel for Rs 10 a parcel');
  });

  it('saves the steps in order and refuses what makes no sense', () => {
    expect(stepsOf([{ from: '1000', rate: '10' }, { from: '', rate: ' ' }, { from: '1', rate: '5' }], 'parcel')).toEqual({ steps: [{ from: 1, rate: 5 }, { from: 1000, rate: 10 }], wrong: null });
    expect(stepsOf([], 'parcel')).toEqual({ steps: [], wrong: null });
    for (const [lines, unit, word] of [
      [[{ from: '1', rate: '' }], 'parcel', 'needs'], [[{ from: '0', rate: '5' }], 'parcel', 'needs'], [[{ from: '1.5', rate: '5' }], 'parcel', 'needs'], [[{ from: '1', rate: '-5' }], 'parcel', 'needs'],
      [[{ from: '1', rate: '5' }, { from: '1', rate: '6' }], 'parcel', 'same number'], [[{ from: '1', rate: '101' }], 'percent', '100'], [[{ from: '1', rate: '1001' }], 'parcel', 'more than'],
    ] as const) expect(stepsOf([...lines], unit).wrong).toContain(word);
  });

  it('lists under "to approve" only who gets something', () => {
    const rows = [row({}), row({ vendor: 'Paper Moon', rebate: 0 }), row({ vendor: 'Given', state: 'given' })];
    expect(shown(rows, 'open', '').map((r) => r.vendor)).toEqual(['Mint Leaf']);
    expect(shown(rows, 'all', 'MOON').map((r) => r.vendor)).toEqual(['Paper Moon']);
  });

  it('approves only a month that is over and was read after it', () => {
    expect(notYet({ month: '2027-01', over: false, whole: false })).toContain('January 2027 is still running');
    expect(notYet({ month: '2026-12', over: true, whole: false })).toContain('Read now');
    expect(notYet({ month: '2026-12', over: true, whole: true })).toBeNull();
  });
});
