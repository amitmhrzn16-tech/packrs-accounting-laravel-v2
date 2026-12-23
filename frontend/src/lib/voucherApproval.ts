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

/**
 * Why none of these can be ticked, counted by reason, for the note on the page.
 * For example: "18 not checked by anyone yet; 2 failed the check".
 */
export function blockedSummary(
  vouchers: ApprovableVoucher[],
  viewer: { id?: string | null; isAdmin: boolean },
): string {
  const counts = new Map<string, number>();
  for (const voucher of vouchers) {
    if (!approvalBlock(voucher, viewer)) continue;
    const reason =
      voucher.verification_status === 'failed' ? 'failed the check'
      : voucher.verification_status !== 'verified' ? 'not checked by anyone yet'
      : viewer.id && String(voucher.verified_by ?? '') === String(viewer.id)
        ? 'checked by you, so somebody else has to approve'
        : 'above usual, so an admin has to approve';
    counts.set(reason, (counts.get(reason) ?? 0) + 1);
  }
  return [...counts].map(([reason, count]) => `${count} ${reason}`).join('; ');
}
