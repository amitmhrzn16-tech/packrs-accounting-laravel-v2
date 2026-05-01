import { useEffect, useState } from 'react';
import { NavLink, Outlet, Navigate } from 'react-router-dom';
import { LayoutDashboard, Coins, CalendarOff, LogOut, Bike, MessageSquareWarning, CalendarCheck } from 'lucide-react';
import { useAuth } from '@/contexts/AuthContext';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import api from '@/lib/api';

const NAV = [
  { to: '/r', end: true, label: 'Dashboard', icon: LayoutDashboard },
  { to: '/r/collections', label: 'Daily Collection', icon: Coins },
  { to: '/r/attendance', label: 'Attendance', icon: CalendarCheck },
  { to: '/r/leaves', label: 'Leave Requests', icon: CalendarOff },
  { to: '/r/complaints', label: 'Complaints', icon: MessageSquareWarning },
];

interface AttendanceSummary {
  present: number;
  absent: number;
  halfDay: number;
  leave: number;
  paidDays: number;
  total: number;
}

function useMonthlyAttendance(): AttendanceSummary | null {
  const [summary, setSummary] = useState<AttendanceSummary | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const now = new Date();
        const from = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
        const to = new Date(now.getFullYear(), now.getMonth() + 1, 0).toISOString().slice(0, 10);
        const res = await api.get('/rider/attendance', {
          params: { from, to, per_page: 200 },
          _skipAuthRedirect: true,
        } as any);
        if (cancelled) return;
        const rows: any[] = res.data?.data ?? [];
        const present = rows.filter((r) => r.status === 'present').length;
        const absent = rows.filter((r) => r.status === 'absent').length;
        const halfDay = rows.filter((r) => r.status === 'half_day').length;
        const leave = rows.filter((r) => r.status === 'leave').length;
        const paidDays = rows.reduce((s, r) => s + Number(r.paid_factor ?? 0), 0);
        setSummary({ present, absent, halfDay, leave, paidDays, total: rows.length });
      } catch {
        if (!cancelled) setSummary(null);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  return summary;
}

export default function RiderLayout() {
  const { user, logout } = useAuth();
  const attendance = useMonthlyAttendance();

  if (!user) return <Navigate to="/login" replace />;
  if (!user.is_staff_account) return <Navigate to="/dashboard" replace />;

  return (
    <div className="flex min-h-screen bg-background">
      <aside className="flex w-60 flex-col border-r bg-card">
        <div className="flex items-center gap-2 border-b px-4 py-4">
          <Bike className="h-5 w-5 text-primary" />
          <div>
            <div className="text-sm font-semibold">Rider Portal</div>
            <div className="text-xs text-muted-foreground truncate">{user.name}</div>
          </div>
        </div>
        <nav className="flex-1 space-y-1 p-2">
          {NAV.map(({ to, end, label, icon: Icon }) => (
            <NavLink
              key={to}
              to={to}
              end={end}
              className={({ isActive }) =>
                cn(
                  'flex items-center gap-2 rounded-md px-3 py-2 text-sm transition-colors',
                  isActive
                    ? 'bg-primary/10 text-primary'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                )
              }
            >
              <Icon className="h-4 w-4" />
              {label}
            </NavLink>
          ))}
        </nav>
        {attendance && (
          <div className="border-t px-3 py-3 text-xs">
            <div className="mb-2 flex items-center gap-1.5 font-semibold text-muted-foreground">
              <CalendarCheck className="h-3.5 w-3.5" />
              This month
            </div>
            <div className="space-y-1">
              <div className="flex justify-between">
                <span className="text-muted-foreground">Present</span>
                <span className="font-medium tabular-nums text-emerald-600">{attendance.present}</span>
              </div>
              {attendance.halfDay > 0 && (
                <div className="flex justify-between">
                  <span className="text-muted-foreground">Half day</span>
                  <span className="font-medium tabular-nums">{attendance.halfDay}</span>
                </div>
              )}
              {attendance.leave > 0 && (
                <div className="flex justify-between">
                  <span className="text-muted-foreground">Leave</span>
                  <span className="font-medium tabular-nums">{attendance.leave}</span>
                </div>
              )}
              <div className="flex justify-between">
                <span className="text-muted-foreground">Absent</span>
                <span className={cn('font-medium tabular-nums', attendance.absent > 0 ? 'text-red-600' : '')}>
                  {attendance.absent}
                </span>
              </div>
              <div className="flex justify-between border-t pt-1">
                <span className="text-muted-foreground">Paid days</span>
                <span className="font-semibold tabular-nums">{attendance.paidDays.toFixed(2)}</span>
              </div>
            </div>
          </div>
        )}
        <div className="border-t p-3">
          <Button
            variant="outline"
            size="sm"
            className="w-full justify-start"
            onClick={logout}
          >
            <LogOut className="mr-2 h-4 w-4" /> Log out
          </Button>
        </div>
      </aside>
      <main className="flex-1 overflow-x-auto">
        <div className="p-6">
          <Outlet />
        </div>
      </main>
    </div>
  );
}
