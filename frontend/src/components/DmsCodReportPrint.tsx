import { useEffect } from 'react';
import { formatCurrency } from '@/lib/utils';

export interface PrintableCodRow {
  id: string;
  package_no: string;
  vendor_name?: string | null;
  branch?: string | null;
  customer?: string | null;
  date?: string | null;
  status?: string | null;
  cod_amount?: number | string | null;
  charge?: number | string | null;
  net_amount?: number | string | null;
}

function dateOnly(value?: string | null) {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return String(value);
  return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: '2-digit' });
}

function amount(value?: number | string | null) {
  // A blank cell, not a zero. The report not stating a figure and the figure
  // being nil are different facts, and printing the second for the first is how
  // a statement quietly understates what is owed.
  if (value === null || value === undefined || value === '') return '—';
  return formatCurrency(Number(value));
}

/**
 * The DMS COD report as a statement on paper.
 *
 * A4 and landscape-friendly column widths: this runs to hundreds of parcels and
 * is read beside a bank credit, which is the one moment squeezing it would cost
 * somebody real time.
 *
 * No PDF library, deliberately — the browser's own print dialog writes the PDF,
 * the same approach as the expense voucher slip and the NCM settlement. What
 * prints is what was on screen, and the server does no extra work.
 */
export default function DmsCodReportPrint({
  rows,
  companyName,
  range,
  totals,
  onClose,
}: {
  rows: PrintableCodRow[];
  companyName?: string | null;
  range?: { from?: string; to?: string } | null;
  totals?: { lines: number; cod_amount: number; charge: number; net_amount: number } | null;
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

  const summed = rows.reduce((s, r) => s + Number(r.net_amount ?? 0), 0);
  const stated = totals?.net_amount ?? summed;
  // Both figures when they disagree, because that disagreement is the finding.
  // It happens legitimately: the page prints what was fetched, and the total
  // covers the whole filtered range rather than the rows on screen.
  const partial = Math.abs(stated - summed) > 0.01;

  return (
    <div className="fixed inset-0 z-50 overflow-auto bg-white p-6 print:p-0">
      <style>{`
        @page { size: A4 landscape; margin: 10mm; }
        @media print {
          body * { visibility: hidden; }
          .dms-cod-print, .dms-cod-print * { visibility: visible; }
          .dms-cod-print { position: absolute; inset: 0; }
          .no-print { display: none !important; }
          thead { display: table-header-group; }
          tr { break-inside: avoid; }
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

      <div className="dms-cod-print mx-auto max-w-[277mm] text-[9pt] text-black">
        <div className="flex items-start justify-between border-b-2 border-black pb-2">
          <div>
            <div className="text-[13pt] font-bold">{companyName || 'COD Report'}</div>
            <div className="text-[8pt]">DMS COD report</div>
          </div>
          <div className="text-right text-[8pt]">
            <div className="font-semibold">
              {range?.from ? dateOnly(range.from) : 'from the beginning'} →{' '}
              {range?.to ? dateOnly(range.to) : 'today'}
            </div>
            <div>{totals?.lines ?? rows.length} parcels</div>
          </div>
        </div>

        <div className="mt-3 grid grid-cols-3 gap-2 text-[8pt]">
          <div>
            <div className="font-semibold uppercase tracking-wide">COD collected</div>
            <div>{amount(totals?.cod_amount)}</div>
          </div>
          <div>
            <div className="font-semibold uppercase tracking-wide">Charges</div>
            <div>{amount(totals?.charge)}</div>
          </div>
          <div>
            <div className="font-semibold uppercase tracking-wide">Net payable</div>
            <div className="font-bold">{amount(totals?.net_amount)}</div>
          </div>
        </div>

        {partial && (
          <p className="mt-2 text-[8pt] italic">
            Printed rows come to {formatCurrency(summed)}; the range totals {formatCurrency(stated)}.
            The difference is rows outside this page.
          </p>
        )}

        {rows.length === 0 ? (
          <p className="mt-6 text-center text-[9pt] italic">
            No COD lines in this range.
          </p>
        ) : (
          <table className="mt-4 w-full border-collapse text-[8pt]">
            <thead>
              <tr className="border-y border-black">
                <th className="py-1 text-left">Date</th>
                <th className="py-1 text-left">Package</th>
                <th className="py-1 text-left">Vendor</th>
                <th className="py-1 text-left">Customer</th>
                <th className="py-1 text-left">Status</th>
                <th className="py-1 text-right">COD</th>
                <th className="py-1 text-right">Charge</th>
                <th className="py-1 text-right">Net</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className="border-b border-gray-300">
                  <td className="py-1">{dateOnly(r.date)}</td>
                  <td className="py-1 font-mono">{r.package_no}</td>
                  <td className="py-1">{r.vendor_name || '—'}</td>
                  <td className="py-1">{r.customer || '—'}</td>
                  <td className="py-1">{r.status || '—'}</td>
                  <td className="py-1 text-right tabular-nums">{amount(r.cod_amount)}</td>
                  <td className="py-1 text-right tabular-nums">{amount(r.charge)}</td>
                  <td className="py-1 text-right tabular-nums">{amount(r.net_amount)}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr className="border-t-2 border-black font-bold">
                <td className="py-1" colSpan={5}>
                  {rows.length} parcels on this page
                </td>
                <td className="py-1 text-right tabular-nums">
                  {formatCurrency(rows.reduce((s, r) => s + Number(r.cod_amount ?? 0), 0))}
                </td>
                <td className="py-1 text-right tabular-nums">
                  {formatCurrency(rows.reduce((s, r) => s + Number(r.charge ?? 0), 0))}
                </td>
                <td className="py-1 text-right tabular-nums">{formatCurrency(summed)}</td>
              </tr>
            </tfoot>
          </table>
        )}
      </div>
    </div>
  );
}
