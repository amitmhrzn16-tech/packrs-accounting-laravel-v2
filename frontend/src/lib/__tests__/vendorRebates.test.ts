import { describe, expect, it } from 'vitest';
import { amountsOf, matches, nextWords, notYet, notesOf, rateOf, rateWords, rowWords, shown, stepWords, stepsOf, type Draft, type RebateRow } from '../vendorRebates';

const none = { of: 10, read: 10, back: 0, missing: 0, failed: 0 };
const line = (rate: number) => ({ parcels: 1, charges: 100, rate, rebate: rate });
const row = (r: Partial<RebateRow>) => ({ vendor: 'Mint Leaf', state: 'open', rebate: 100, unit: 'parcel', next: null, active: true, ready: true, reading: none, split: { inside: line(5), branch: line(10), home: line(20) }, ...r }) as RebateRow;
const d = (from: string, inside: string, branch: string, home: string): Draft => ({ from, inside, branch, home });

describe('vendor rebates', () => {
  it('says the amounts in words, each kind of delivery with its own', () => {
    expect(rateWords('parcel', { inside: 5, branch: 10, home: 20 })).toBe('Inside valley Rs 5, NCM branch Rs 10, NCM home Rs 20');
    expect(rateWords('percent', { inside: 7.5, branch: 7.5, home: 7.5 })).toBe('7.5% of charges');
    expect(rateWords('percent', { inside: 0, branch: 0, home: 0 })).toBe('No rebate');
    expect(rateWords('fixed', { inside: 100, branch: 100, home: 100 })).toBe('Fixed rate Rs 100');
    expect(rateWords('fixed', { inside: 90, branch: 150, home: 0 })).toBe('Fixed rates: Inside valley Rs 90, NCM branch Rs 150, NCM home none');
    expect([rateOf('fixed', 100), rateOf('fixed', 0), rateOf('percent', 5), rateOf('parcel', 0)]).toEqual(['Rs 100 fixed', 'None', '5%', 'Rs 0']);
    expect(stepWords({ unit: 'parcel', steps: [{ from: 1, inside: 5, branch: 5, home: 5 }, { from: 300, inside: 0, branch: 0, home: 0 }] })).toEqual(['From 1 parcel a month: Rs 5 a parcel', 'From 300 parcels a month: No rebate']);
  });

  it('says what a vendor lacks, and never shows a half-read month as a small one', () => {
    const next = { from: 500, inside: 5, branch: 5, home: 5, more: 1 };
    expect(nextWords(row({ next }))).toBe('1 more parcel for Rs 5 a parcel');
    expect(rowWords(row({ active: false, next: { ...next, more: 40 } }))).toBe('40 more parcels to activate the rebate');
    expect(rowWords(row({ ready: false, reading: { ...none, of: 1100, read: 340 } }))).toBe('Reading its parcels, 340 of 1,100 so far');
    expect(rowWords(row({ active: false }))).toBe('No rates set');
    expect(notesOf(row({ reading: { ...none, back: 1, missing: 2, failed: 3 } })).map((n) => n.split('.')[0])).toEqual([
      "1 parcel on the invoices came back, so it doesn't count", "2 parcels of the invoices aren't in the DMS's list, so they don't count", '3 parcels could not be read']);
  });

  it('saves the minimum and the bigger months in order and refuses what makes no sense', () => {
    expect(stepsOf([d('500', '5', '10', '20'), d('3000', '9', '9', '9'), d('', ' ', '', ''), d('1000', '7', '0', '2.5')], 'parcel')).toEqual({ steps: [
      { from: 500, inside: 5, branch: 10, home: 20 }, { from: 1000, inside: 7, branch: 0, home: 2.5 }, { from: 3000, inside: 9, branch: 9, home: 9 }], wrong: null });
    for (const [lines, unit, word] of [
      [[d('', '5', '5', '5')], 'parcel', 'how many parcels'], [[d('0', '5', '5', '5')], 'parcel', 'how many parcels'], [[d('1.5', '5', '5', '5')], 'parcel', 'how many parcels'],
      [[d('1', '5', '', '5')], 'parcel', 'all three'], [[d('1', '-5', '1', '1')], 'parcel', 'all three'], [[d('1', '1', '1', '1'), d('', '2', '2', '2')], 'parcel', 'bigger months needs'],
      [[d('500', '5', '5', '5'), d('400', '6', '6', '6')], 'parcel', 'above the minimum'], [[d('1', '1', '1', '1'), d('9', '2', '2', '2'), d('9', '3', '3', '3')], 'parcel', 'same number'],
      [[d('1', '100', '', '0')], 'fixed', 'fixed rates'], [[d('1', '1001', '0', '0')], 'fixed', 'more than'],
      [[d('1', '0', '101', '0')], 'percent', '100'], [[d('1', '0', '0', '1001')], 'parcel', 'more than'],
    ] as const) expect(stepsOf([...lines], unit).wrong).toContain(word);
    expect(amountsOf(d('', '0', '0', '0'), 'parcel')).toEqual({ rates: { inside: 0, branch: 0, home: 0 }, wrong: null });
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

  it('finds a vendor by part of its name, those that begin with it first', () => {
    const others = [{ vendor: 'Old Mint', parcels: 90 }, { vendor: 'Mint Leaf', parcels: 40 }, { vendor: 'Kite', parcels: 5 }];
    expect(matches(others, ' MINT ').map((o) => o.vendor)).toEqual(['Mint Leaf', 'Old Mint']);
    expect(matches(others, '')).toEqual([]);
  });
});
