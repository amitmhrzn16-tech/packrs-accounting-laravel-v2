import { describe, expect, it } from 'vitest';
import { against, billText, lineText } from '../vendorBills';

const invoice = { number: '30003', issued_on: '2026-12-25', parcels: 4, charges: 400, cod: 0, amount: 400 };

describe('delivery bills', () => {
  it('says how the COD report compares, and forgives a rupee', () => {
    expect(against(null)).toBeNull();
    expect(against({ waiting: 400, more: 0.4 })).toMatchObject({ same: true });
    expect(against({ waiting: 520, more: 120 })!.text).toMatch(/120.* more/);
    expect(against({ waiting: 300, more: -100 })!.text).toMatch(/100.* less/);
  });

  it('shows the COD that was kept only when there was some', () => {
    expect(lineText(invoice).detail).not.toMatch(/COD/);
    expect(lineText({ ...invoice, cod: 100, amount: 300 }).detail).toMatch(/less COD/);
    expect(lineText({ label: 'Returns', amount: 120 })).toEqual({ title: 'Returns', detail: null });
  });

  it('writes the bill out with every line and its total', () => {
    const text = billText({ bill_no: 'VB-2026-00001', vendor_name: 'Sample Shop', billed_on: '2026-12-26', lines: [invoice, { label: 'Returns', amount: 120 }], amount: 520 }, 'Sample Courier');
    expect(text).toMatch(/VB-2026-00001/);
    expect(text).toMatch(/Invoice 30003 \(.*4 parcels\)/);
    expect(text).toMatch(/Returns: .*120/);
    expect(text).toMatch(/Total to pay: .*520/);
    expect(text.endsWith('Sample Courier')).toBe(true);
  });
});
