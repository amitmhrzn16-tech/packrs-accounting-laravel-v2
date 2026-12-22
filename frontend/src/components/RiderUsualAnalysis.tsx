import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { usualRange, type RiderUsualRow } from '@/lib/riderUsual';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

interface Analysis {
  from_date: string;
  to_date: string;
  window_days: number;
  min_days: number;
  data: RiderUsualRow[];
}

interface Props {
  companyId?: string;
  /** The page's own date filter; empty means the last 90 days. */
  fromDate: string;
  toDate: string;
  /** 'all', or one staff member's id. */
  staffId: string;
}

/** What each rider usually claims in a day, and how often they went above it. */
export default function RiderUsualAnalysis({ companyId, fromDate, toDate, staffId }: Props) {
  const [analysis, setAnalysis] = useState<Analysis | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let current = true;
    setAnalysis(null);
    setFailed(false);

    const params: Record<string, string> = {};
    if (fromDate) params.from_date = fromDate;
    if (toDate) params.to_date = toDate;

    api
      .get(`/companies/${companyId}/expense-vouchers/rider-usual`, { params })
      .then((res) => {
        if (current) setAnalysis(res.data as Analysis);
      })
      .catch(() => {
        if (!current) return;
        setFailed(true);
        toast.error('Failed to load the rider analysis');
      });

    return () => {
      current = false;
    };
  }, [companyId, fromDate, toDate]);

  const rows = (analysis?.data ?? []).filter((r) => staffId === 'all' || r.staff_id === staffId);

  return (
    <Card>
      <CardHeader>
        <CardTitle className="text-base">What each rider usually claims</CardTitle>
        {analysis && (
          <p className="text-sm text-muted-foreground">
            {formatDate(analysis.from_date)} to {formatDate(analysis.to_date)}. The usual amount is
            the rider&apos;s own median per day. A claim that takes a day above the median of the{' '}
            {analysis.window_days} days before it needs an admin. A rider with fewer than{' '}
            {analysis.min_days} earlier days of an expense has no usual amount yet.
          </p>
        )}
      </CardHeader>
      <CardContent>
        {failed ? (
          <p className="py-6 text-center text-sm text-muted-foreground">
            The analysis could not be loaded.
          </p>
        ) : !analysis ? (
          <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p>
        ) : rows.length === 0 ? (
          <p className="py-6 text-center text-sm text-muted-foreground">
            No rider vouchers in this period.
          </p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                  <th className="px-2 py-2">Rider</th>
                  <th className="px-2 py-2">Expense</th>
                  <th className="px-2 py-2 text-right">Vouchers</th>
                  <th className="px-2 py-2 text-right">Usual a day</th>
                  <th className="px-2 py-2 text-right">Most days</th>
                  <th className="px-2 py-2 text-right">Highest day</th>
                  <th className="px-2 py-2 text-right">Above usual</th>
                  <th className="px-2 py-2 text-right">Approved</th>
                  <th className="px-2 py-2 text-right">Pending</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={`${r.staff_id}-${r.type}`} className="border-b last:border-0">
                    <td className="px-2 py-2">{r.staff_name}</td>
                    <td className="px-2 py-2">{r.label}</td>
                    <td className="px-2 py-2 text-right tabular-nums">{r.vouchers}</td>
                    <td className="px-2 py-2 text-right font-medium tabular-nums">
                      {r.enough_history ? formatCurrency(r.usual) : 'Too few days'}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {r.enough_history ? usualRange(r) : '—'}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {formatCurrency(r.highest)}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {r.above_count > 0
                        ? `${r.above_count} (${formatCurrency(r.above_amount)} over)`
                        : '—'}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {formatCurrency(r.approved_total)}
                    </td>
                    <td className="px-2 py-2 text-right tabular-nums">
                      {formatCurrency(r.pending_total)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </CardContent>
    </Card>
  );
}
