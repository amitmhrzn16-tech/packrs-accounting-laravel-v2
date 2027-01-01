import { Fragment, useCallback, useEffect, useState } from 'react';
import { ChevronDown, ChevronRight, Loader2, RefreshCcw } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { type Lowered, statusCounts, statusLabel, statusTone, submittedText } from '@/lib/riderCod';
import LoweredNote from '@/components/LoweredNote';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Sum {
  submitted: number | null;
  parcels_total: number;
  by_status: Record<string, number>;
  delivered_cod: number;
  handed_total: number;
  difference: number;
  lowered: Lowered[];
}

interface Month {
  month: string;
  days_read: number;
  days_missing: string[];
  reading: { next: string; to: string } | null;
  riders: Array<Sum & { key: string; name: string; matched: boolean; days: Array<Sum & { date: string; status: string }> }>;
  totals: Sum;
}

interface Props {
  companyId: string;
  canEdit: boolean;
  onDay: (date: string) => void;
}

/** Last month in the first week of a new one, when that is the one being closed. */
function startMonth(now = new Date()): string {
  const d = new Date(now.getFullYear(), now.getMonth() - (now.getDate() <= 7 ? 1 : 0), 1);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function Figures({ s }: { s: Sum }) {
  return (
    <>
      <td className="px-3 py-2">
        <div className="whitespace-nowrap">{submittedText(s.submitted, s.parcels_total)}</div>
        <div className="text-xs text-muted-foreground">{statusCounts(s.by_status)}</div>
      </td>
      <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(s.delivered_cod)}</td>
      <td className="px-3 py-2 text-right tabular-nums">{formatCurrency(s.handed_total)}</td>
      <td className={`px-3 py-2 text-right font-medium tabular-nums ${s.difference < 0 ? 'text-red-600' : ''}`}>
        {formatCurrency(s.difference)}
      </td>
    </>
  );
}

/** Rider COD Check added up for a month, with a button that has every day of it read from the DMS. */
export default function RiderCodMonth({ companyId, canEdit, onDay }: Props) {
  const [month, setMonth] = useState(startMonth);
  const [data, setData] = useState<Month | null>(null);
  const [failed, setFailed] = useState(false);
  const [asking, setAsking] = useState(false);
  const [open, setOpen] = useState<string | null>(null);
  const [turn, setTurn] = useState(0);

  const load = useCallback(() => setTurn((t) => t + 1), []);

  useEffect(() => {
    if (!month) return;
    let current = true;
    setFailed(false);
    api
      .get(`/companies/${companyId}/dms-sync/rider-settlements/month`, { params: { month } })
      .then((res) => current && setData(res.data as Month))
      .catch(() => current && setFailed(true));
    return () => {
      current = false;
    };
  }, [companyId, month, turn]);

  // While days are still being read, the figures grow: look again each minute.
  const reading = data?.reading;
  useEffect(() => {
    if (!reading) return;
    const timer = setInterval(load, 60_000);
    return () => clearInterval(timer);
  }, [reading, load]);

  async function fetchMonth() {
    try {
      setAsking(true);
      const res = await api.post(`/companies/${companyId}/dms-sync/riders/run-month`, { month });
      toast.success(res.data?.message, { duration: 10_000 });
      load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'The DMS could not be asked for this month', { duration: 12_000 });
    } finally {
      setAsking(false);
    }
  }

  const shown = data?.month === month ? data : null;

  return (
    <>
      <Card>
        <CardContent className="flex flex-wrap items-end gap-4 py-4">
          <label className="space-y-1 text-xs text-muted-foreground">
            Month
            <Input type="month" value={month} onChange={(e) => setMonth(e.target.value)} className="w-44" />
          </label>
          {canEdit && (
            <Button variant="outline" onClick={fetchMonth} disabled={asking || !!reading || !month}>
              {asking || reading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCcw className="mr-2 h-4 w-4" />}
              Fetch whole month
            </Button>
          )}
          <p className="text-sm text-muted-foreground">
            {reading
              ? `Reading the DMS day by day. Now at ${formatDate(reading.next)}, up to ${formatDate(reading.to)}.`
              : shown &&
                (shown.days_missing.length === 0
                  ? `All ${shown.days_read} days have figures.`
                  : `${shown.days_read} days have figures, ${shown.days_missing.length} have none yet.`)}
          </p>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Riders in the month</CardTitle>
        </CardHeader>
        <CardContent>
          {failed ? (
            <p className="py-6 text-center text-sm text-muted-foreground">The month could not be loaded.</p>
          ) : !shown ? (
            <LoadingRows />
          ) : shown.riders.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">Nothing has been read from the DMS for this month yet.</p>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40 text-left">
                    <th className="w-8 px-2 py-2" />
                    <th className="px-3 py-2 font-semibold">Rider</th>
                    <th className="px-3 py-2 font-semibold">Parcels submitted</th>
                    <th className="px-3 py-2 text-right font-semibold">COD delivered</th>
                    <th className="px-3 py-2 text-right font-semibold">Handed in</th>
                    <th className="px-3 py-2 text-right font-semibold">Difference</th>
                    <th className="px-3 py-2 font-semibold">To check</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="border-b font-medium">
                    <td />
                    <td className="px-3 py-2">All riders</td>
                    <Figures s={shown.totals} />
                    <td className="px-3 py-2">{shown.totals.lowered.length > 0 ? `${shown.totals.lowered.length} lowered` : '—'}</td>
                  </tr>
                  {shown.riders.map((r) => (
                    <Fragment key={r.key}>
                      <tr className="cursor-pointer border-b hover:bg-muted/30" onClick={() => setOpen(open === r.key ? null : r.key)}>
                        <td className="px-2 py-2 text-muted-foreground">
                          {open === r.key ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
                        </td>
                        <td className="px-3 py-2">
                          <div className="font-medium">{r.name}</div>
                          <div className="text-xs text-muted-foreground">
                            {r.days.length} day{r.days.length === 1 ? '' : 's'}
                            {r.matched ? '' : ', no staff match'}
                          </div>
                        </td>
                        <Figures s={r} />
                        <td className="px-3 py-2">{r.lowered.length > 0 ? <LoweredNote row={r} /> : '—'}</td>
                      </tr>
                      {open === r.key &&
                        r.days.map((d) => (
                          <tr key={d.date} className="border-b bg-muted/20 text-xs">
                            <td />
                            <td className="px-3 py-2">
                              <button type="button" className="tap-text text-blue-600 underline" onClick={() => onDay(d.date)}>
                                {formatDate(d.date)}
                              </button>
                            </td>
                            <Figures s={d} />
                            <td className="px-3 py-2">
                              <Badge variant={statusTone(d.status)}>{statusLabel(d.status)}</Badge>
                            </td>
                          </tr>
                        ))}
                    </Fragment>
                  ))}
                </tbody>
              </table>
              <p className="px-3 py-2 text-xs text-muted-foreground">
                The same figures as each day’s list, added up. A rider who hands in a day late can be short on one
                day and over on the next; the month evens that out.
              </p>
            </div>
          )}
        </CardContent>
      </Card>
    </>
  );
}
