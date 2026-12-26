import { describe, expect, it } from 'vitest';
import { inOrder, kycLine, payLine, stepLine, type NewVendor } from '../newVendors';

describe('new vendors', () => {
  it('says where a vendor is', () => {
    expect(stepLine('dms', { state: 'made', note: '' })).toBe('Made in the DMS');
    expect(stepLine('accounting', { state: 'linked', note: '' })).toBe('Already in accounting');
    expect(stepLine('dms', { state: 'needs a person', note: '' })).toBe('Stopped at the DMS');
  });
  it('says when COD goes out and how far the KYC is', () => {
    expect(payLine({ cod_days: ['Sunday', 'Wednesday'], has_bank: true })).toBe('COD on Sunday and Wednesday. Bank account given.');
    expect(payLine({ cod_days: [], has_bank: false })).toBe('');
    expect(kycLine({ state: 'made', note: '' })).toBe('KYC made in the DMS, verified');
  });
  it('puts what needs somebody on top', () => {
    const row = (id: string, state: NewVendor['state'], created_at: string) => ({ id, state, created_at }) as NewVendor;
    expect(inOrder([row('a', 'done', '2026-12-03'), row('b', 'needs a person', '2026-12-01'), row('c', 'done', '2026-12-04')]).map((r) => r.id)).toEqual(['b', 'c', 'a']);
  });
});
