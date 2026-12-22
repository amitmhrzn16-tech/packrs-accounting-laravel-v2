import { describe, expect, it } from 'vitest';
import { byState, gaps, inBatches, matchAmount, needsNote, toConfirm, type SuggestedMatch } from '../bankMatches';

const match = (over: Partial<SuggestedMatch> = {}): SuggestedMatch => ({
  kind: 'cod_cashout',
  state: 'certain',
  reason: 'Settlement number and amount',
  difference: 8,
  lines: [{ id: 'l1', date: '2026-11-22', description: 'CIPS/Gentle(26649)', debit: 47103, credit: 0 }],
  entries: [{ type: 'cod_cashout', id: 'c1', date: '2026-11-22', title: 'Gentle', reference: '26649', amount: 47095 }],
  earlier: [],
  ...over,
});

describe('bank matches', () => {
  it('sends only ids, and a note only when there is one', () => {
    expect(toConfirm(match())).toEqual({ lines: ['l1'], entries: [{ type: 'cod_cashout', id: 'c1' }] });
    expect(toConfirm(match(), '  ')).not.toHaveProperty('note');
    expect(toConfirm(match(), ' vendor returned it ').note).toBe('vendor returned it');
  });

  it('asks why for a second payment and for another amount', () => {
    expect(needsNote(match())).toBe(false);
    expect(needsNote(match({ state: 'check' }))).toBe(false);
    expect(needsNote(match({ state: 'repeat' }))).toBe(true);
    expect(needsNote(match({ state: 'differs' }))).toBe(true);
  });

  it('keeps every state apart', () => {
    const sorted = byState([match(), match({ state: 'repeat' }), match()]);
    expect(sorted.certain).toHaveLength(2);
    expect(sorted.repeat).toHaveLength(1);
    expect(sorted.likely).toEqual([]);
  });

  it('adds up money in and money out alike', () => {
    expect(matchAmount(match())).toBe(47103);
    expect(matchAmount(match({ lines: [{ id: 'l2', date: '2026-11-22', description: '', debit: 0, credit: 500 }] }))).toBe(500);
  });

  it('splits a long statement without losing any', () => {
    const batches = inBatches(Array.from({ length: 1201 }, (_, i) => i));
    expect(batches.map((b) => b.length)).toEqual([500, 500, 201]);
    expect(inBatches([])).toEqual([]);
  });

  it('names the days between two statements', () => {
    const review = { groups: [], unmatched: [], cashouts_without_payment: [] };
    expect(gaps({ ...review, statement_covers: [{ from: '2026-08-01', to: '2026-09-22' }, { from: '2026-10-01', to: '2026-11-30' }] }))
      .toEqual([{ from: '2026-09-23', to: '2026-09-30' }]);
    expect(gaps(review)).toEqual([]);
  });
});
