import { describe, expect, it } from 'vitest';
import { approvalBlock, type ApprovableVoucher } from '@/lib/voucherApproval';

const voucher = (over: Partial<ApprovableVoucher> = {}): ApprovableVoucher => ({
  id: 'v1',
  status: 'pending',
  verification_status: 'verified',
  verified_by: 'checker',
  ...over,
});
const manager = { id: 'manager', isAdmin: false };
const admin = { id: 'admin', isAdmin: true };

describe('which vouchers can be ticked for bulk approval', () => {
  it('allows a pending voucher that somebody else verified', () => {
    expect(approvalBlock(voucher(), manager)).toBeNull();
  });

  it('refuses one that is decided, unchecked or failed', () => {
    expect(approvalBlock(voucher({ status: 'approved' }), admin)).toBe('Already approved');
    expect(approvalBlock(voucher({ verification_status: 'pending' }), admin)).toMatch(/verified by someone else/);
    expect(approvalBlock(voucher({ verification_status: null }), admin)).toMatch(/verified by someone else/);
    expect(approvalBlock(voucher({ verification_status: 'failed' }), admin)).toBe('Failed verification');
  });

  it('refuses the person who verified it, admin or not', () => {
    expect(approvalBlock(voucher({ verified_by: 'admin' }), admin)).toMatch(/You verified this/);
  });

  it('leaves an above-usual claim to an admin', () => {
    const above = voucher({ usual_check: { above_usual: true, lines: [] } });
    expect(approvalBlock(above, manager)).toMatch(/admin has to approve/);
    expect(approvalBlock(above, admin)).toBeNull();
  });
});
