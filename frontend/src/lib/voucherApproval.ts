import type { UsualCheck } from '@/lib/riderUsual';

/** The most vouchers one bulk approval takes. The server has the same limit. */
export const BULK_APPROVE_LIMIT = 200;

export interface ApprovableVoucher {
  id: string;
  status: string;
  verification_status?: string | null;
  verified_by?: string | null;
  usual_check?: UsualCheck | null;
}

/**
 * Why this person cannot approve this voucher, or null if they can.
 *
 * The server decides again on approval. This only keeps the boxes that would
 * be refused from being ticked, and says why on each.
 */
export function approvalBlock(
  voucher: ApprovableVoucher,
  viewer: { id?: string | null; isAdmin: boolean },
): string | null {
  if (voucher.status !== 'pending') return `Already ${voucher.status}`;
  if (voucher.verification_status === 'failed') return 'Failed verification';
  if (voucher.verification_status !== 'verified') return 'This has to be verified by someone else first';
  if (viewer.id && String(voucher.verified_by ?? '') === String(viewer.id)) {
    return 'You verified this, so somebody else has to approve it';
  }
  if (voucher.usual_check?.above_usual && !viewer.isAdmin) return 'Above usual: an admin has to approve it';
  return null;
}
