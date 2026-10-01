import { describe, expect, it } from 'vitest';
import { pendingNetParams } from '@/lib/pendingNet';

/**
 * The regression these cover, in one sentence: filtering COD cashouts to one
 * vendor narrowed the windowed list and then merged every other vendor's
 * pending cashouts straight back in, because the pending fetch carried no
 * filters but the status.
 */
describe('pendingNetParams', () => {
  it('keeps every filter that is not a date', () => {
    expect(
      pendingNetParams({
        vendor_name: 'Acme Traders',
        staff_id: 'rider-1',
        payment_method: 'bank',
        start_date: '2026-07-01',
        end_date: '2026-09-30',
      })
    ).toEqual({
      vendor_name: 'Acme Traders',
      staff_id: 'rider-1',
      payment_method: 'bank',
      status: 'pending',
    });
  });

  it('drops a single-day filter as well as a range', () => {
    const out = pendingNetParams({ date: '2026-09-20', staff_id: 'rider-1' });

    expect(out).not.toHaveProperty('date');
    expect(out.staff_id).toBe('rider-1');
  });

  it('keeps the type and the search terms', () => {
    // Expenses and Income are the same endpoint told apart by `type`. Dropping
    // it would have merged every pending income row into the expenses list.
    expect(pendingNetParams({ type: 'expense', search: 'fuel', category_id: 'c1' })).toEqual({
      type: 'expense',
      search: 'fuel',
      category_id: 'c1',
      status: 'pending',
    });
  });

  it('asks for pending whatever status the view was filtered to', () => {
    expect(pendingNetParams({ status: 'completed' }).status).toBe('pending');
  });

  it('takes a different status when one is given', () => {
    expect(pendingNetParams({ staff_id: 'r1' }, 'awaiting').status).toBe('awaiting');
  });

  it('asks only for pending when there was nothing to filter', () => {
    expect(pendingNetParams({})).toEqual({ status: 'pending' });
  });

  it('does not mutate what it was given', () => {
    const params = { vendor_name: 'Acme', start_date: '2026-07-01' };
    pendingNetParams(params);

    expect(params).toEqual({ vendor_name: 'Acme', start_date: '2026-07-01' });
  });

  it('drops the other date spellings the api uses', () => {
    const out = pendingNetParams({
      from: 'a', to: 'b', from_date: 'c', to_date: 'd', vendor: 'keep',
    });

    expect(out).toEqual({ vendor: 'keep', status: 'pending' });
  });
});
