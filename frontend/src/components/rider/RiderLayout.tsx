import { NavLink, Outlet, Navigate } from 'react-router-dom';
import { LayoutDashboard, Coins, CalendarOff, LogOut, Bike, MessageSquareWarning } from 'lucide-react';
import { useAuth } from '@/contexts/AuthContext';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

const NAV = [
  { to: '/r', end: true, label: 'Dashboard', icon: LayoutDashboard },
  { to: '/r/collections', label: 'Daily Collection', icon: Coins },
  { to: '/r/leaves', label: 'Leave Requests', icon: CalendarOff },
  { to: '/r/complaints', label: 'Complaints', icon: MessageSquareWarning },
];

export default function RiderLayout() {
  const { user, logout } = useAuth();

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
