import { describe, expect, it } from 'vitest';
import { compare, heldOn, warning } from '../cashoutInvoices';
import { chargeOf, createdText, oldestFirst, dueReason, estimate, holdProblem, readyChoices, readyRows, some, type DueState, type ReadyVendor } from '../readyInvoices';

const parcel = (cod: number, delivery = 100, pickup = 0) => ({ number: 'AA11BB22', customer: '', address: '', cod, delivery, pickup });

describe('what an invoice comes to', () => {
  it('takes the charges, the bank and the hold off the COD', () => {
    expect(estimate([parcel(3000), parcel(2000, 150, 50)], 10, 1000)).toEqual({ cod: 5000, charges: 300, payable: 4690, pays: true, left: 4690, toPay: 3690 });
  });
  it('pays nothing when the charges eat the COD', () => {
    const s = estimate([parcel(0, 120)], 10, 0);
    expect([s.pays, s.toPay]).toEqual([false, 0]);
  });
});

it('says when a parcel was created', () => {
  expect(createdText(null, 'A1')).toBe('Finding its date');
  expect(createdText({ A1: '2026-12-22' }, 'A1')).toMatch(/^Created .*22/);
  expect(createdText({}, 'A1')).toBe('Date not found');
});

it('puts the parcel created first on top', () => {
  const list = ['A', 'B', 'C', 'D', 'E'].map((number) => ({ number, customer: '', address: '', cod: 0, pickup: 0, delivery: 0 }));
  const order = (dates: Record<string, string> | null) => oldestFirst(list, dates).map((p) => p.number).join('');
  expect(order({ A: '2026-12-24', C: '2026-11-30', D: '2026-12-24', E: '2026-12-02' })).toBe('CEADB');
  expect(order(null)).toBe('ABCDE');
  expect(order({})).toBe('ABCDE');
});

it('takes cancelled charges off what is paid, and not off the invoice', () => {
  const parcels = [{ number: 'A', customer: '', address: '', cod: 1000, pickup: 0, delivery: 100 }];
  expect(estimate(parcels, 10, 50, 40.5)).toMatchObject({ payable: 890, left: 849.5, toPay: 799.5, pays: true });
  expect(estimate(parcels, 10, 0, 900)).toMatchObject({ left: -10, toPay: 0, pays: true });
  expect(chargeOf([{ number: '1', issued_on: '2026-12-01', parcels: 1, charge: 20.1, earlier: false }, { number: '2', issued_on: '2026-12-01', parcels: 1, charge: 145.2, earlier: false }])).toBe(165.3);
});

describe('a hold', () => {
  it('needs an amount below the payment, and a reason', () => {
    expect(holdProblem('', '', 500)).toBeNull();
    expect(holdProblem('0', 'x', 500)).toMatch(/how much/);
    expect(holdProblem('500', 'x', 500)).toMatch(/less than/);
    expect(holdProblem('100', ' ', 500)).toMatch(/why/);
    expect(holdProblem('100', 'Return', 500)).toBeNull();
  });
  it('is not a difference from the invoice', () => {
    const invoice = { id: 'i', number: '30002', vendor_name: 'A', issued_on: '2026-12-27', parcels: 2, cod: 5000, pickup_charge: 0, inside_charge: 0, outside_charge: 0, paid_in_dms: false };
    const cashout = { id: 'c', vendor_name: 'A', status: 'pending', reference_no: '30002', total_cod_payment: '4000.00', dms_invoices: [invoice], holds: [{ id: 'h', amount: '1000.00', reason: 'Return' }] };
    expect(heldOn(cashout)).toBe(1000);
    expect(compare(cashout)[0]).toMatchObject({ invoice: 5000, cashout: 5000, same: true });
    expect(warning(cashout)).toBeNull();
    expect(warning({ ...cashout, holds: [] })).toBe('Differs from invoice');
  });
});

it('counts in words', () => expect([some(1, 'parcel'), some(3, 'parcel')]).toEqual(['1 parcel', '3 parcels']));

describe('the vendors to invoice', () => {
  const vendor = (vendor_name: string, state: DueState, last_parcel_on: string | null = '2026-12-20'): ReadyVendor =>
    ({ vendor_name, parcels: 2, amount: 0, verified: null, last_parcel_on, left_out: false, due: { state, on: null, last: null, days: [], every: null } });
  const rows = [vendor('A', 'late'), vendor('E', 'likely', '2026-12-01'), vendor('B', 'today', '2026-12-26'), vendor('C', 'later'), vendor('D', 'none', null)];
  const names = (...a: [Parameters<typeof readyRows>[1], string, string]) => readyRows(rows, ...a).map((v) => v.vendor_name).join('');

  it('offers what is due now first, and only kinds there are', () => {
    expect(readyChoices(rows).map((c) => c.label)).toEqual(['Due now (3)', 'Late (1)', 'Due today (1)', 'Likely due (1)', 'Due later (1)', 'No usual day (1)', 'All (5)']);
    expect(readyChoices([rows[3]]).map((c) => c.label)).toEqual(['Due later (1)', 'All (1)']);
  });
  it('filters by due day, by vendor and by parcel date', () => {
    expect(names('now', 'all', '')).toBe('AEB');
    expect(names('all', 'all', '')).toBe('AEBCD');
    expect(names('now', 'C', '')).toBe('C');
    // D's last parcel is not known, so it is not hidden.
    expect(names('all', 'all', '2026-12-25')).toBe('BD');
  });
  it('says why', () => {
    const due = (days: string[], every: number | null) => dueReason({ state: 'today', on: null, last: null, days, every });
    expect([due(['Sunday', 'Tuesday'], null), due([], 9), due([], null)]).toEqual(['Usually Sun, Tue', 'About every 9 days', 'No usual day']);
    expect(due(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], null)).toBe('Usually every day');
  });
});
