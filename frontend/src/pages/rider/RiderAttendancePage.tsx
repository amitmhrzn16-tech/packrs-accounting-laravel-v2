import { useEffect, useMemo, useState } from 'react';
import { CalendarCheck, CheckCircle2, XCircle, Clock, Navigation, LogIn, LogOut } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import {
  checkIn as trackCheckIn,
  checkOut as trackCheckOut,
  fixFailureMessage,
  nativeTrackingStatus,
  allowBackgroundLocation,
  allowUnrestrictedBattery,
  type FixFailure,
  type NativeTrackingStatus,
} from '@/lib/riderTracking';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';

interface TodayStatus {
  tracking?: boolean;
  checked_in?: boolean;
  checked_out?: boolean;
  check_in?: string | null;
  check_out?: string | null;
  distance_km?: number;
}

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
  distance_km?: number | string | null;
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
  const [todayKm, setTodayKm] = useState(0);
  const [today, setToday] = useState<TodayStatus>({});
  const [busy, setBusy] = useState(false);
  // What the phone allows: null on the web, where tracking stops with the tab.
  const [phone, setPhone] = useState<NativeTrackingStatus | null>(null);

  async function refreshPhone() {
    setPhone(await nativeTrackingStatus());
  }

  useEffect(() => {
    void refreshPhone();
    // Coming back from a settings page is when the answer changes.
    const onVisible = () => {
      if (document.visibilityState === 'visible') void refreshPhone();
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, []);

  async function refreshToday() {
    try {
      const t = await api.get('/rider/attendance/today');
      setToday(t.data ?? {});
      setTodayKm(Number(t.data?.distance_km ?? 0));
    } catch {
      /* ignore */
    }
  }

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get('/rider/attendance', { params: { per_page: 100 } });
        if (cancelled) return;
        setRows(res.data?.data ?? []);
        await refreshToday();
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  async function handleCheckIn() {
    setBusy(true);
    try {
      await trackCheckIn({
        onError: (msg) => toast.error(`Location off — enable it so dispatch can see you. (${msg})`),
      });
      toast.success('Checked in — location tracking started');
      await refreshToday();
      await refreshPhone();
    } catch (err: any) {
      // When the office geofence turned somebody away for sending no location,
      // the useful half of the message is why their phone gave none. Held on
      // screen rather than flashed past, because it ends in an instruction.
      const failure: FixFailure | undefined = err?.locationFailure;
      if (failure) {
        toast.error(fixFailureMessage(failure), { duration: 12_000 });
      } else {
        toast.error(err?.response?.data?.message || 'Check-in failed');
      }
    } finally {
      setBusy(false);
    }
  }

  async function handleCheckOut() {
    setBusy(true);
    try {
      await trackCheckOut();
      toast.success('Checked out — tracking stopped');
      await refreshToday();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Check-out failed');
    } finally {
      setBusy(false);
    }
  }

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
          Your shift starts when you open the app, and your route is shared until you check out.
        </p>
      </div>

      {/* Shift check-in / check-out + live tracking status */}
      <Card>
        <CardContent className="p-4 sm:p-6">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              <span
                className={`flex h-9 w-9 items-center justify-center rounded-full ${
                  today.tracking ? 'bg-emerald-100 text-emerald-600' : 'bg-muted text-muted-foreground'
                }`}
              >
                <Navigation className="h-4 w-4" />
              </span>
              <div>
                <p className="font-semibold">
                  {today.tracking
                    ? 'On shift — location tracking active'
                    : today.checked_out
                      ? 'Shift ended for today'
                      : 'Not checked in'}
                </p>
                <p className="text-sm text-muted-foreground">
                  {today.checked_in && today.check_in && (
                    <>Checked in {today.check_in}</>
                  )}
                  {today.checked_out && today.check_out && (
                    <> · Checked out {today.check_out}</>
                  )}
                  {!today.checked_in && 'Check in to start sharing your location with dispatch.'}
                </p>
              </div>
            </div>
            <div className="flex items-center gap-4">
              <div className="text-right">
                <p className="text-2xl font-bold tabular-nums">
                  {todayKm.toFixed(2)}
                  <span className="text-sm font-normal text-muted-foreground"> km</span>
                </p>
                <p className="text-xs text-muted-foreground">today</p>
              </div>
              {today.tracking ? (
                <Button variant="outline" onClick={handleCheckOut} disabled={busy}>
                  <LogOut className="mr-2 h-4 w-4" /> Check out
                </Button>
              ) : (
                <Button onClick={handleCheckIn} disabled={busy}>
                  <LogIn className="mr-2 h-4 w-4" />
                  {today.checked_out ? 'Check in again' : 'Check in'}
                </Button>
              )}
            </div>
          </div>
        </CardContent>
      </Card>

      {/* Whether the phone lets sharing carry on with the app closed. */}
      {phone && today.tracking && (
        <Card>
          <CardContent className="p-4 sm:p-6 space-y-3">
            <p className="font-semibold">
              {phone.active
                ? 'Location sharing keeps running when you close the app'
                : 'Location sharing is off on this phone'}
            </p>
            <p className="text-sm text-muted-foreground">
              You will see a &ldquo;Packrs — location on&rdquo; notification until you check out.
              {phone.queued > 0 && ` ${phone.queued} position${phone.queued === 1 ? '' : 's'} waiting for signal, sent automatically.`}
            </p>
            {(!phone.batteryUnrestricted || !phone.background) && (
              <div className="flex flex-wrap gap-2">
                {!phone.batteryUnrestricted && (
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={async () => setPhone(await allowUnrestrictedBattery())}
                  >
                    Stop battery saver closing Packrs
                  </Button>
                )}
                {!phone.background && (
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={async () => setPhone(await allowBackgroundLocation())}
                  >
                    Allow location all the time
                  </Button>
                )}
              </div>
            )}
          </CardContent>
        </Card>
      )}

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
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Check In</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Check Out</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Hours</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Km</th>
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
                          {r.distance_km != null && Number(r.distance_km) > 0 ? Number(r.distance_km).toFixed(2) : '—'}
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

              <div className="space-y-3 sm:hidden">
                {rows.map((r) => (
                  <div key={r.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{formatDate(r.date)}</p>
                      </div>
                      <div className="shrink-0 text-right">{statusBadge(r.status)}</div>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Check In: {r.check_in ?? '—'}</span>
                      <span>Check Out: {r.check_out ?? '—'}</span>
                      <span className="tabular-nums">Hours: {r.hours != null ? Number(r.hours).toFixed(2) : '—'}</span>
                      <span className="tabular-nums">Km: {r.distance_km != null && Number(r.distance_km) > 0 ? Number(r.distance_km).toFixed(2) : '—'}</span>
                      <span className="tabular-nums">Paid: {r.paid_factor != null ? Number(r.paid_factor).toFixed(2) : '—'}</span>
                    </div>
                    <div className="mt-2 flex items-start gap-1 border-t pt-2 text-xs text-muted-foreground">
                      <span className="break-words">Notes: {r.notes ?? '—'}</span>
                    </div>
                  </div>
                ))}
              </div>
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
