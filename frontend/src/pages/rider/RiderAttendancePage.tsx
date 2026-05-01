import { useEffect, useMemo, useState } from 'react';
import { CalendarCheck, CheckCircle2, XCircle, Clock } from 'lucide-react';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';

interface AttendanceRow {
  id: string;
  date: string;
  status: string;
  half_day_period?: string | null;
  check_in?: string | null;
  check_out?: string | null;
  hours?: number | string | null;
  paid_factor?: number | string | null;
  notes?: string | null;
}

function statusBadge(status: string) {
  if (status === 'present') return <Badge className="capitalize">{status}</Badge>;
  if (status === 'half_day') return <Badge variant="secondary" className="capitalize">half day</Badge>;
  if (status === 'leave') return <Badge variant="secondary" className="capitalize">{status}</Badge>;
  if (status === 'absent') return <Badge variant="destructive" className="capitalize">{status}</Badge>;
  if (status === 'holiday') return <Badge variant="outline" className="capitalize">{status}</Badge>;
  return <Badge variant="outline" className="capitalize">{status}</Badge>;
}

export default function RiderAttendancePage() {
  const [rows, setRows] = useState<AttendanceRow[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get('/rider/attendance', { params: { per_page: 100 } });
        if (cancelled) return;
        setRows(res.data?.data ?? []);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  const summary = useMemo(() => {
    const monthKey = new Date().toISOString().slice(0, 7);
    const inMonth = rows.filter((r) => (r.date ?? '').startsWith(monthKey));
    const present = inMonth.filter((r) => r.status === 'present').length;
    const halfDay = inMonth.filter((r) => r.status === 'half_day').length;
    const leave = inMonth.filter((r) => r.status === 'leave').length;
    const absent = inMonth.filter((r) => r.status === 'absent').length;
    const paidDays = inMonth.reduce((s, r) => s + Number(r.paid_factor ?? 0), 0);
    return { inMonth: inMonth.length, present, halfDay, leave, absent, paidDays };
  }, [rows]);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">My Attendance</h1>
        <p className="text-sm text-muted-foreground">
          Attendance recorded by admin. Submit a change request via Leave Requests if anything looks off.
        </p>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard
          title="Present this month"
          value={String(summary.present)}
          subtitle={`${summary.halfDay} half · ${summary.leave} leave`}
          icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Absent this month"
          value={String(summary.absent)}
          icon={<XCircle className={`h-4 w-4 ${summary.absent > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
        />
        <StatCard
          title="Paid days (month)"
          value={summary.paidDays.toFixed(2)}
          icon={<CalendarCheck className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Records"
          value={String(rows.length)}
          subtitle="all time"
          icon={<Clock className="h-4 w-4 text-amber-500" />}
        />
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Attendance Records</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
            </div>
          ) : rows.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No attendance records yet.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Check In</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Check Out</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Hours</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Paid</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Notes</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                      <td className="py-2 px-3">{statusBadge(r.status)}</td>
                      <td className="py-2 px-3 text-muted-foreground">{r.check_in ?? '—'}</td>
                      <td className="py-2 px-3 text-muted-foreground">{r.check_out ?? '—'}</td>
                      <td className="py-2 px-3 text-right tabular-nums">
                        {r.hours != null ? Number(r.hours).toFixed(2) : '—'}
                      </td>
                      <td className="py-2 px-3 text-right tabular-nums">
                        {r.paid_factor != null ? Number(r.paid_factor).toFixed(2) : '—'}
                      </td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{r.notes ?? '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
