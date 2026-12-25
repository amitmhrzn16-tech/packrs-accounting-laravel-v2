import { describe, expect, it } from 'vitest';
import { canJoin, chargeLines, compare, invoiceNumbers, isRead, payable, readyLines, warning, type CashoutFigures, type DmsInvoice } from '@/lib/cashoutInvoices';

const invoice = (number: string, over: Partial<DmsInvoice> = {}): DmsInvoice => ({
  id: number, number, vendor_name: 'Shop', issued_on: '2026-12-25', parcels: 2, cod: 10000, pickup_charge: 0,
  inside_charge: 300, outside_charge: 170, paid_in_dms: false, ...over,
});
const cashout = (over: Partial<CashoutFigures> = {}): CashoutFigures => ({
  id: 'a', vendor_name: 'Shop', status: 'pending', reference_no: '30001', payment_method: null,
  total_cod_payment: '10000.00', inside_valley_charges: '300.00', outside_valley_charges: '170.00', banking_charges: '10.00',
  dms_invoices: [invoice('30001')], ...over,
});

describe('invoiceNumbers', () => {
  it('reads the numbers the team types and nothing else', () => {
    expect(invoiceNumbers('27722')).toEqual(['27722']);
    expect(invoiceNumbers(' 27039 / 27037 ')).toEqual(['27039', '27037']);
    expect(invoiceNumbers('27039/27039')).toEqual(['27039']);
    for (const other of ['', null, 'cheque 27722', 'DMS-2026-09-01-acme', '27722a']) expect(invoiceNumbers(other)).toEqual([]);
  });
});

describe('extra charges', () => {
  it('turns an old single charge into one line', () => {
    expect(chargeLines({ additional_charges: '250.00', additional_charges_label: null })).toEqual([{ label: 'Additional', amount: '250' }]);
    expect(chargeLines({ additional_charges: '0.00' })).toEqual([]);
    expect(chargeLines({ extra_charges: [{ label: 'Tape', amount: 5 }], additional_charges: 5 })).toEqual([{ label: 'Tape', amount: '5' }]);
  });

  it('drops empty rows and names what is missing', () => {
    expect(readyLines([{ label: ' Tape ', amount: '5.555' }, { label: '', amount: '' }])).toEqual({ lines: [{ label: 'Tape', amount: 5.56 }], problem: null });
    expect(readyLines([{ label: '', amount: '5' }]).problem).toMatch(/what each/);
    expect(readyLines([{ label: 'Tape', amount: '' }]).problem).toMatch(/amount/);
  });

  it('comes off what is paid', () => {
    expect(payable(cashout(), 200, 10)).toBe(9320);
    expect(payable(cashout({ commission: 5, cancellation_charges: '20.00' }), 0, 0)).toBe(9505);
  });
});

describe('the cashout beside its invoice', () => {
  it('adds up several invoices', () => {
    const c = cashout({ reference_no: '30001/30002', total_cod_payment: 15000, inside_valley_charges: 500, dms_invoices: [invoice('30001'), invoice('30002', { cod: 5000, inside_charge: 200, outside_charge: 0 })] });
    expect(compare(c).every((r) => r.same)).toBe(true);
    expect(warning(c)).toBeNull();
  });

  it('says so when they differ, and only when every invoice was read', () => {
    expect(warning(cashout({ inside_valley_charges: 0 }))).toBe('Differs from invoice');
    const half = cashout({ reference_no: '30001/29000', total_cod_payment: 12000 });
    expect(isRead(half)).toBe(false);
    expect(warning(half)).toBeNull();
    expect(warning(cashout({ dms_invoices: undefined }))).toBeNull();
    expect(warning(cashout({ dms_invoices: [invoice('30001', { gone_at: '2026-12-25' })] }))).toBe('Invoice deleted in the DMS');
  });

  it('offers only the same vendor\'s unpaid cashouts to join', () => {
    const all = [cashout(), cashout({ id: 'b', reference_no: '30002', vendor_name: 'shop ' }), cashout({ id: 'c', vendor_name: 'Other' }),
      cashout({ id: 'd', payment_method: 'cash' }), cashout({ id: 'e', status: 'completed' }), cashout({ id: 'f', reference_no: 'cheque' })];
    expect(canJoin(all[0], all).map((c) => c.id)).toEqual(['b']);
    expect(canJoin(all[3], all)).toEqual([]);
  });
});
