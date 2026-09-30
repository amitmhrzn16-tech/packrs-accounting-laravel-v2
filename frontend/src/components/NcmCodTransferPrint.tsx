import { useEffect } from 'react';
import { formatCurrency } from '@/lib/utils';

export interface NcmTransferLine {
  id: string;
  ncm_order_id: string;
  reference?: string | null;
  customer_name?: string | null;
  cod: number | string;
  charge: number | string;
  net: number | string;
}

export interface PrintableTransfer {
  id: string;
  cod_id: string;
  transfer_date?: string | null;
  orders_count?: number | null;
  amount: number | string;
  details_synced_at?: string | null;
  lines?: NcmTransferLine[] | null;
}

function dateOnly(value?: string | null) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return String(value);
  return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: '2-digit' });
}

/**
 * A COD settlement as a statement on paper — the batch, and every order it
 * paid for.
 *
 * A4 rather than the A5 the expense voucher uses: a settlement runs to dozens
 * of order lines, and squeezing them onto a half sheet is how a statement
 * becomes unreadable at exactly the moment somebody is checking it against a
 * bank credit.
 *
 * There is no PDF library here on purpose. This is the same approach as the
 * expense voucher slip: the browser's own print dialog writes the PDF, which
 * keeps the rendering identical to what is on screen and adds nothing to the
 * server.
 */
export default function NcmCodTransferPrint({
  transfer,
  companyName,
  lineTotals,
  onClose,
}: {
  transfer: PrintableTransfer;
  companyName?: string | null;
  lineTotals?: { cod: number; charge: number; net: number; count: number } | null;
  onClose: () => void;
}) {
  useEffect(() => {
    const t = setTimeout(() => window.print(), 120);
    const done = () => onClose();
    window.addEventListener('afterprint', done);
    return () => {
      clearTimeout(t);
      window.removeEventListener('afterprint', done);
    };
  }, [onClose]);

  const lines = transfer.lines ?? [];
  // NCM's figure for the batch, beside what the lines come to. Shown as two
  // numbers because when they disagree that is the finding, and a statement
  // that silently prints only one of them hides it.
  const stated = Number(transfer.amount ?? 0);
  const summed = lineTotals?.net ?? lines.reduce((s, l) => s + Number(l.net ?? 0), 0);
  const mismatch = Math.abs(stated - summed) > 0.01;

  return (
    <div className="fixed inset-0 z-50 overflow-auto bg-white p-6 print:p-0">
      <style>{`
        @page { size: A4 portrait; margin: 12mm; }
        @media print {
          body * { visibility: hidden; }
          .ncm-print, .ncm-print * { visibility: visible; }
          .ncm-print { position: absolute; inset: 0; }
          .no-print { display: none !important; }
        }
      `}</style>

      <div className="no-print mb-4 flex justify-end gap-2">
        <button className="rounded border px-3 py-1 text-sm" onClick={() => window.print()}>
          Print / Save as PDF
        </button>
        <button className="rounded border px-3 py-1 text-sm" onClick={onClose}>
          Close
        </button>
      </div>

      <div className="ncm-print mx-auto max-w-[190mm] text-[10pt] text-black">
        <div className="border-b-2 border-black pb-2">
          <div className="flex items-start justify-between">
            <div>
              <div className="text-[13pt] font-bold">{companyName || 'COD Settlement'}</div>
              <div className="text-[9pt]">Nepal Can Move — COD settlement statement</div>
            </div>
            <div className="text-right">
              <div className="font-mono text-[12pt] font-bold">{transfer.cod_id}</div>
              <div className="text-[9pt]">{dateOnly(transfer.transfer_date)}</div>
            </div>
          </div>
        </div>

        <div className="mt-3 grid grid-cols-3 gap-2 text-[9pt]">
          <div>
            <div className="font-semibold uppercase tracking-wide">Orders</div>
            <div>{lines.length || transfer.orders_count || 0}</div>
          </div>
          <div>
            <div className="font-semibold uppercase tracking-wide">Amount paid</div>
            <div>{formatCurrency(stated)}</div>
          </div>
          <div>
            <div className="font-semibold uppercase tracking-wide">Statement pulled</div>
            <div>{transfer.details_synced_at ? dateOnly(transfer.details_synced_at) : 'not yet'}</div>
          </div>
        </div>

        {lines.length === 0 ? (
          <p className="mt-6 text-center text-[9pt] italic">
            The per-order statement for this settlement has not been pulled yet. It arrives with the
            next NCM sync.
          </p>
        ) : (
          <table className="mt-4 w-full border-collapse text-[9pt]">
            <thead>
              <tr className="border-y border-black">
                <th className="py-1 text-left">Order ID</th>
                <th className="py-1 text-left">Reference</th>
                <th className="py-1 text-left">Customer</th>
                <th className="py-1 text-right">COD</th>
                <th className="py-1 text-right">Charge</th>
                <th className="py-1 text-right">Net</th>
              </tr>
            </thead>
            <tbody>
              {lines.map((l) => (
                <tr key={l.id} className="border-b border-gray-300">
                  <td className="py-1 font-mono">{l.ncm_order_id}</td>
                  <td className="py-1">{l.reference || '—'}</td>
                  <td className="py-1">{l.customer_name || '—'}</td>
                  <td className="py-1 text-right">{formatCurrency(Number(l.cod))}</td>
                  <td className="py-1 text-right">{formatCurrency(Number(l.charge))}</td>
                  <td className="py-1 text-right">{formatCurrency(Number(l.net))}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="border-t-2 border-black font-bold">
                <td className="py-1" colSpan={3}>
                  Statement total ({lines.length} order{lines.length === 1 ? '' : 's'})
                </td>
                <td className="py-1 text-right">
                  {formatCurrency(lineTotals?.cod ?? lines.reduce((s, l) => s + Number(l.cod ?? 0), 0))}
                </td>
                <td className="py-1 text-right">
                  {formatCurrency(lineTotals?.charge ?? lines.reduce((s, l) => s + Number(l.charge ?? 0), 0))}
                </td>
                <td className="py-1 text-right">{formatCurrency(summed)}</td>
              </tr>
            </tfoot>
          </table>
        )}

        {mismatch && lines.length > 0 && (
          <p className="mt-3 border border-black p-2 text-[9pt]">
            <strong>The lines do not add up to the amount paid.</strong> NCM settled{' '}
            {formatCurrency(stated)} and the statement comes to {formatCurrency(summed)}, a
            difference of {formatCurrency(Math.abs(stated - summed))}. Worth asking about before
            this is filed.
          </p>
        )}

        <p className="mt-6 border-t border-dashed border-black pt-1 text-center text-[8pt]">
          Read from the Nepal Can Move vendor portal. This is a copy of NCM&rsquo;s record, not a
          document issued by {companyName || 'this company'}.
        </p>
      </div>
    </div>
  );
}
