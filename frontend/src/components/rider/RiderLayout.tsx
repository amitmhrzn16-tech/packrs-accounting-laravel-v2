import { useEffect, useState } from 'react';
import { NavLink, Navigate, useLocation } from 'react-router-dom';
import {
  LayoutDashboard,
  Coins,
  CalendarOff,
  LogOut,
  Bike,
  MessageSquareWarning,
  CalendarCheck,
  Menu,
  X,
  RefreshCcw,
  ReceiptText,
  Phone,
  Package,
  Store,
  Megaphone,
} from 'lucide-react';
import { useAuth } from '@/contexts/AuthContext';
import { PageOutlet } from '@/components/PageOutlet';
import { AlertBell, AlertList } from '@/components/rider/RiderAlerts';
import { WhatsNew } from '@/components/rider/WhatsNew';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import api from '@/lib/api';
import { startTracking, stopTracking } from '@/lib/riderTracking';
import { useRiderAlerts } from '@/hooks/use-rider-alerts';
import { toast } from 'sonner';

const NAV = [
  { to: '/r', end: true, label: 'Dashboard', icon: LayoutDashboard },
  { to: '/r/pickups', label: 'My Pickups', icon: Store },
  { to: '/r/parcels', label: 'My Parcels', icon: Package },
  { to: '/r/call-list', label: 'Call List', icon: Phone },
  { to: '/r/collections', label: 'Daily Collection', icon: Coins },
  { to: '/r/attendance', label: 'Attendance', icon: CalendarCheck },
  { to: '/r/leaves', label: 'Leave Requests', icon: CalendarOff },
  { to: '/r/complaints', label: 'Complaints', icon: MessageSquareWarning },
  { to: '/r/exchange-orders', label: 'Exchange Orders', icon: RefreshCcw },
  { to: '/r/expense-vouchers', label: 'Expense Vouchers', icon: ReceiptText },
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
  const location = useLocation();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [newsAsked, setNewsAsked] = useState(false);
  const [newsDone, setNewsDone] = useState(false);
  // Alerts wait until What's new is closed: under an open dialog they can't be tapped.
  const { alerts, unread, read } = useRiderAlerts(user?.is_staff_account ? user.id : undefined, !newsDone || newsAsked);
  const [alertsOpen, setAlertsOpen] = useState(false);
  // Read on closing, not on opening, so the new ones stand out while the list is open.
  const closeAlerts = () => {
    setAlertsOpen(false);
    if (unread > 0) void read();
  };

  // Auto-close the drawer on route change so tapping a nav item doesn't
  // leave the overlay sitting on top of the new page.
  useEffect(() => {
    setSidebarOpen(false);
  }, [location.pathname]);

  // Lock body scroll while the drawer is open on mobile.
  useEffect(() => {
    if (sidebarOpen) {
      const prev = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      return () => {
        document.body.style.overflow = prev;
      };
    }
  }, [sidebarOpen]);

  // Location tracking is gated on check-in. If the rider is already checked in
  // (and hasn't checked out), resume streaming automatically — this restarts
  // background tracking after an app restart mid-shift. Checking in/out is done
  // from the Attendance page; this only resumes an in-progress shift.
  useEffect(() => {
    if (!user?.is_staff_account) return;
    let cancelled = false;
    let warned = false;
    (async () => {
      try {
        const res = await api.get('/rider/attendance/today', { _skipAuthRedirect: true } as never);
        if (cancelled) return;
        const t = res.data ?? {};
        if (t.checked_in && !t.checked_out) {
          void startTracking({
            onError: (msg) => {
              if (!warned) {
                warned = true;
                toast.error(`Location off — enable location so dispatch can see you. (${msg})`);
              }
            },
          });
        }
      } catch {
        /* ignore — the Attendance page will let them check in */
      }
    })();
    return () => {
      cancelled = true;
      void stopTracking();
    };
  }, [user?.is_staff_account]);

  if (!user) return <Navigate to="/login" replace />;
  if (!user.is_staff_account) return <Navigate to="/dashboard" replace />;

  const sidebarBody = (
    <>
      <div className="flex items-center justify-between gap-2 border-b px-4 py-4">
        <div className="flex items-center gap-2 min-w-0">
          <Bike className="h-5 w-5 shrink-0 text-primary" />
          <div className="min-w-0">
            <div className="text-sm font-semibold">Rider Portal</div>
            <div className="text-xs text-muted-foreground truncate">{user.name}</div>
          </div>
        </div>
        <div className="hidden lg:block">
          <AlertBell unread={unread} onClick={() => setAlertsOpen(true)} />
        </div>
        <button
          type="button"
          onClick={() => setSidebarOpen(false)}
          className="lg:hidden -mr-2 flex h-11 w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
          aria-label="Close menu"
        >
          <X className="h-5 w-5" />
        </button>
      </div>
      <nav className="flex-1 space-y-1 overflow-y-auto p-2">
        {NAV.map(({ to, end, label, icon: Icon }) => (
          <NavLink
            key={to}
            to={to}
            end={end}
            className={({ isActive }) =>
              cn(
                'flex items-center gap-3 rounded-md px-3 py-3 text-sm font-medium transition-colors lg:py-2',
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
      <div className="space-y-2 border-t p-3">
        <Button
          variant="ghost"
          size="sm"
          className="w-full justify-start"
          onClick={() => {
            setSidebarOpen(false);
            setNewsAsked(true);
          }}
        >
          <Megaphone className="mr-2 h-4 w-4" /> What&rsquo;s new
        </Button>
        <Button
          variant="outline"
          size="sm"
          className="w-full justify-start"
          onClick={logout}
        >
          <LogOut className="mr-2 h-4 w-4" /> Log out
        </Button>
      </div>
    </>
  );

  return (
    <div className="flex min-h-[100svh] bg-canvas">
      <WhatsNew riderId={user.id} asked={newsAsked} onClose={() => { setNewsDone(true); setNewsAsked(false); }} />
      <AlertList open={alertsOpen} alerts={alerts} onClose={closeAlerts} />
      {/* Mobile drawer + backdrop */}
      <div
        className={cn(
          'fixed inset-0 z-40 bg-[#14142b]/40 transition-opacity lg:hidden',
          sidebarOpen ? 'opacity-100' : 'pointer-events-none opacity-0',
        )}
        onClick={() => setSidebarOpen(false)}
        aria-hidden="true"
      />
      <aside
        className={cn(
          'fixed inset-y-0 left-0 z-50 flex w-64 max-w-[85vw] flex-col border-r bg-card transition-transform lg:hidden',
          sidebarOpen ? 'translate-x-0' : '-translate-x-full',
        )}
        aria-hidden={!sidebarOpen}
      >
        {sidebarBody}
      </aside>

      {/* Desktop sidebar */}
      <aside className="hidden w-60 shrink-0 flex-col border-r bg-card lg:flex">
        {sidebarBody}
      </aside>

      <main className="flex min-w-0 flex-1 flex-col">
        {/* Mobile top bar */}
        <header className="sticky top-0 z-30 flex items-center gap-2 border-b bg-card px-2 py-1.5 lg:hidden">
          <button
            type="button"
            onClick={() => setSidebarOpen(true)}
            className="flex h-11 w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
            aria-label="Open menu"
            aria-expanded={sidebarOpen}
          >
            <Menu className="h-5 w-5" />
          </button>
          <div className="flex min-w-0 flex-1 items-center gap-2">
            <Bike className="h-4 w-4 shrink-0 text-primary" />
            <div className="text-sm font-semibold truncate">Rider Portal</div>
          </div>
          <AlertBell unread={unread} onClick={() => setAlertsOpen(true)} />
        </header>
        <div className="flex-1 overflow-x-auto p-4 sm:p-6">
          <PageOutlet />
        </div>
      </main>
    </div>
  );
}
