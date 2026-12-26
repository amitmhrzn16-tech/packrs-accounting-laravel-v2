import { describe, expect, it } from 'vitest';
import { compare, heldOn, warning } from '../cashoutInvoices';
import { estimate, holdProblem, some } from '../readyInvoices';

const parcel = (cod: number, delivery = 100, pickup = 0) => ({ number: 'AA11BB22', customer: '', address: '', cod, delivery, pickup });

describe('what an invoice comes to', () => {
  it('takes the charges, the bank and the hold off the COD', () => {
    expect(estimate([parcel(3000), parcel(2000, 150, 50)], 10, 1000)).toEqual({ cod: 5000, charges: 300, payable: 4690, pays: true, toPay: 3690 });
  });
  it('pays nothing when the charges eat the COD', () => {
    const s = estimate([parcel(0, 120)], 10, 0);
    expect([s.pays, s.toPay]).toEqual([false, 0]);
  });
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
