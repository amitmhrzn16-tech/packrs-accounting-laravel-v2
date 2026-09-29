import { useEffect } from 'react';
import { formatCurrency } from '@/lib/utils';

export interface VoucherParticular {
  label: string;
  amount: number | string;
}

export interface PrintableVoucher {
  id: string;
  voucher_no?: string | null;
  date?: string | null;
  amount: number | string;
  status: string;
  particulars?: VoucherParticular[] | null;
  notes?: string | null;
  payment_method?: string | null;
  category_name?: string | null;
  category?: { name?: string } | null;
  staff_name?: string | null;
  staff?: { name?: string; phone?: string | null } | null;
  creator?: { name?: string; email?: string } | null;
  approver?: { name?: string; email?: string } | null;
  verifier?: { name?: string; email?: string } | null;
  verification_status?: string | null;
  verified_at?: string | null;
  verification_note?: string | null;
  rejecter?: { name?: string; email?: string } | null;
  created_at?: string | null;
  approved_at?: string | null;
  rejected_at?: string | null;
  rejection_reason?: string | null;
}

/** Date and time together: an approval stamp without a time proves half of nothing. */
function stamp(value?: string | null) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return String(value);
  return d.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function dateOnly(value?: string | null) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return String(value);
  return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: '2-digit' });
}

/**
 * The voucher as it goes on paper: one A5 sheet, and the only part of the app
 * that leaves the screen.
 *
 * Nothing here is decoration. A voucher is evidence that money left the
 * business, so the slip carries who asked, who approved, and the minute each
 * of them did it — the digital stand-in for the two signatures that used to
 * sit at the bottom of the page.
 */
export function ExpenseVoucherPrint({
  voucher,
  companyName,
  onClose,
}: {
  voucher: PrintableVoucher;
  companyName?: string | null;
  onClose: () => void;
}) {
  // Escape closes it, like every other overlay in the app.
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  const lines = (voucher.particulars ?? []).filter((l) => l && l.label);
  const categoryName = voucher.category_name ?? voucher.category?.name ?? null;
  const staffName = voucher.staff_name ?? voucher.staff?.name ?? null;
  const decided = voucher.status === 'approved' || voucher.status === 'rejected';

  return (
    <div className="fixed inset-0 z-50 overflow-y-auto bg-black/60 p-4 print:static print:bg-transparent print:p-0">
      <style>{`
        @media print {
          /* A5 is what the office prints vouchers on; the margin keeps the
             box clear of the printer's own dead border. */
          @page { size: A5 portrait; margin: 8mm; }
          body * { visibility: hidden !important; }
          #voucher-print, #voucher-print * { visibility: visible !important; }
          #voucher-print {
            position: absolute;
            left: 0;
            top: 0;
            width: 100%;
            box-shadow: none !important;
            border: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
          }
          .voucher-no-print { display: none !important; }
        }
      `}</style>

      <div className="mx-auto max-w-[148mm]">
        <div className="voucher-no-print mb-3 flex items-center justify-between gap-2">
          <p className="text-sm text-white/90">Print on A5 paper</p>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={() => window.print()}
              className="rounded-md bg-white px-3 py-1.5 text-sm font-medium text-black hover:bg-white/90"
            >
              Print
            </button>
            <button
              type="button"
              onClick={onClose}
              className="rounded-md border border-white/40 px-3 py-1.5 text-sm font-medium text-white hover:bg-white/10"
            >
              Close
            </button>
          </div>
        </div>

        <div
          id="voucher-print"
          className="rounded-md bg-white p-6 text-[11pt] leading-snug text-black shadow-xl"
        >
          <div className="border-b-2 border-black pb-2 text-center">
            <h1 className="text-[15pt] font-bold uppercase tracking-wide">
              {companyName || 'Expense Voucher'}
            </h1>
            <p className="mt-0.5 text-[10pt] font-semibold uppercase tracking-[0.2em]">
              Expense Voucher
            </p>
          </div>

          <div className="mt-3 flex justify-between text-[10pt]">
            <div>
              <div>
                <span className="font-semibold">Voucher No: </span>
                {voucher.voucher_no || '—'}
              </div>
              <div>
                <span className="font-semibold">Paid to: </span>
                {staffName || '—'}
              </div>
            </div>
            <div className="text-right">
              <div>
                <span className="font-semibold">Date: </span>
                {dateOnly(voucher.date)}
              </div>
              <div>
                <span className="font-semibold">Status: </span>
                <span className="uppercase">{voucher.status}</span>
              </div>
            </div>
          </div>

          <table className="mt-3 w-full border-collapse text-[10pt]">
            <thead>
              <tr>
                <th className="border border-black px-2 py-1 text-left">#</th>
                <th className="border border-black px-2 py-1 text-left">Particulars</th>
                <th className="border border-black px-2 py-1 text-right">Amount</th>
              </tr>
            </thead>
            <tbody>
              {lines.map((line, i) => (
                <tr key={i}>
                  <td className="border border-black px-2 py-1">{i + 1}</td>
                  <td className="border border-black px-2 py-1">{line.label}</td>
                  <td className="border border-black px-2 py-1 text-right tabular-nums">
                    {formatCurrency(Number(line.amount))}
                  </td>
                </tr>
              ))}
              {/* Blank rows so a short voucher still prints as a full box
                  rather than a table that trails off mid-page. */}
              {Array.from({ length: Math.max(0, 4 - lines.length) }).map((_, i) => (
                <tr key={`blank-${i}`}>
                  <td className="border border-black px-2 py-1">&nbsp;</td>
                  <td className="border border-black px-2 py-1">&nbsp;</td>
                  <td className="border border-black px-2 py-1">&nbsp;</td>
                </tr>
              ))}
              <tr>
                <td className="border border-black px-2 py-1 font-bold" colSpan={2}>
                  Total
                </td>
                <td className="border border-black px-2 py-1 text-right font-bold tabular-nums">
                  {formatCurrency(Number(voucher.amount))}
                </td>
              </tr>
            </tbody>
          </table>

          <div className="mt-3 grid grid-cols-2 gap-2 text-[10pt]">
            <div>
              <span className="font-semibold">Category: </span>
              {categoryName || '—'}
            </div>
            <div>
              <span className="font-semibold">Paid by: </span>
              {voucher.payment_method || '—'}
            </div>
          </div>

          {voucher.notes && (
            <p className="mt-2 text-[10pt]">
              <span className="font-semibold">Note: </span>
              {voucher.notes}
            </p>
          )}

          {voucher.status === 'rejected' && (
            <p className="mt-2 text-[10pt]">
              <span className="font-semibold">Rejected: </span>
              {voucher.rejection_reason || 'No reason given'}
            </p>
          )}

          {/* The signature block, except nobody signs it. Three columns for the
              three people the chain requires — the one who asked, the one who
              checked the claim, and the one who released the money. A slip
              showing only the last of them is evidence of a payment, not of the
              control that allowed it. */}
          <div className="mt-5 grid grid-cols-3 gap-3 text-[9pt]">
            <div className="border-t border-black pt-1">
              <div className="font-semibold uppercase tracking-wide">Requested by</div>
              <div>{staffName || voucher.creator?.name || '—'}</div>
              <div className="text-[8pt]">{stamp(voucher.created_at)}</div>
              {voucher.creator?.name && staffName && (
                <div className="text-[8pt]">Entered by {voucher.creator.name}</div>
              )}
            </div>
            <div className="border-t border-black pt-1">
              <div className="font-semibold uppercase tracking-wide">
                {voucher.verification_status === 'failed' ? 'Check failed' : 'Verified by'}
              </div>
              <div>{voucher.verifier?.name || '—'}</div>
              <div className="text-[8pt]">{stamp(voucher.verified_at)}</div>
              {voucher.verification_note && (
                <div className="text-[8pt] italic">{voucher.verification_note}</div>
              )}
            </div>
            <div className="border-t border-black pt-1">
              <div className="font-semibold uppercase tracking-wide">
                {voucher.status === 'rejected' ? 'Rejected by' : 'Approved by'}
              </div>
              <div>
                {voucher.status === 'rejected'
                  ? voucher.rejecter?.name || '—'
                  : voucher.approver?.name || '—'}
              </div>
              <div className="text-[8pt]">
                {voucher.status === 'rejected'
                  ? stamp(voucher.rejected_at)
                  : stamp(voucher.approved_at)}
              </div>
            </div>
          </div>

          <p className="mt-4 border-t border-dashed border-black pt-1 text-center text-[8pt]">
            {decided
              ? 'Verified and approved digitally in the Packrs accounting system — no signature required.'
              : voucher.verification_status === 'failed'
                ? 'This voucher failed verification. It authorises no payment.'
                : voucher.verification_status === 'verified'
                  ? 'Verified, awaiting approval. This voucher authorises no payment until it is approved.'
                  : 'Awaiting verification. This voucher authorises no payment until it is checked and approved.'}
          </p>
        </div>
      </div>
    </div>
  );
}

export default ExpenseVoucherPrint;
