import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '@/contexts/AuthContext';
import { useSidebarCollapsed, toggleSidebar } from '@/hooks/use-sidebar';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import {
  LayoutDashboard,
  ArrowDownUp,
  TrendingUp,
  TrendingDown,
  Settings,
  LogOut,
  FileSpreadsheet,
  FileText,
  Wallet,
  Database,
  PanelLeftClose,
  PanelLeft,
  Users,
  UserCheck,
  Banknote,
  HandCoins,
  Coins,
  ArrowLeftRight,
  Repeat,
  Landmark,
  Truck,
  Store,
  UserCog,
  Briefcase,
  CalendarCheck,
  ClipboardList,
  ClipboardEdit,
  MessageSquareWarning,
  Box,
  Trash2,
  ClipboardCheck,
} from 'lucide-react';
import { cn } from '@/lib/utils';

interface SidebarProps {
  companyId?: string;
  companyName?: string;
}

export function Sidebar({ companyId, companyName }: SidebarProps) {
  const location = useLocation();
  const pathname = location.pathname;
  const collapsed = useSidebarCollapsed();
  const { user, logout } = useAuth();
  const { has: hasFeature } = useCompanyFeatures(companyId);

  const masterLinks = [
    { to: '/dashboard', label: 'Master Dashboard', icon: LayoutDashboard },
    ...(user?.role === 'super_admin'
      ? [{ to: '/dashboard/users', label: 'User Management', icon: Users }]
      : []),
    { to: '/dashboard/account', label: 'My Account', icon: UserCog },
  ];

  const allCompanyLinks = companyId
    ? [
        { to: `/dashboard/companies/${companyId}`, label: 'Dashboard', icon: LayoutDashboard, feature: 'dashboard' },
        { to: `/dashboard/companies/${companyId}/income`, label: 'Income', icon: TrendingUp, feature: 'income' },
        { to: `/dashboard/companies/${companyId}/expenses`, label: 'Expenses', icon: TrendingDown, feature: 'expenses' },
        { to: `/dashboard/companies/${companyId}/transactions`, label: 'Transactions', icon: ArrowDownUp, feature: 'transactions' },
        { to: `/dashboard/companies/${companyId}/payables`, label: 'Payables', icon: ClipboardCheck, feature: 'payables' },
        { to: `/dashboard/companies/${companyId}/hr`, label: 'HR Dashboard', icon: Briefcase, feature: 'hr' },
        { to: `/dashboard/companies/${companyId}/staff`, label: 'Staff & Riders', icon: UserCheck, feature: 'staff' },
        { to: `/dashboard/companies/${companyId}/attendance`, label: 'Attendance', icon: CalendarCheck, feature: 'attendance' },
        { to: `/dashboard/companies/${companyId}/attendance/change-requests`, label: 'Attendance Changes', icon: ClipboardEdit, feature: 'attendance' },
        { to: `/dashboard/companies/${companyId}/leave-requests`, label: 'Leave Requests', icon: UserCheck, feature: 'attendance' },
        { to: `/dashboard/companies/${companyId}/hr-reports`, label: 'HR Reports', icon: ClipboardList, feature: 'attendance' },
        { to: `/dashboard/companies/${companyId}/staff-report`, label: 'Staff Report', icon: UserCheck, feature: 'staff' },
        { to: `/dashboard/companies/${companyId}/salary`, label: 'Salary Payments', icon: Banknote, feature: 'salary' },
        { to: `/dashboard/companies/${companyId}/advances`, label: 'Advances', icon: HandCoins, feature: 'advances' },
        { to: `/dashboard/companies/${companyId}/daily-cash`, label: 'Daily Cash', icon: Coins, feature: 'daily_cash' },
        { to: `/dashboard/companies/${companyId}/vendors`, label: 'Vendors / Clients', icon: Store, feature: 'vendors' },
        { to: `/dashboard/companies/${companyId}/creditors`, label: 'Creditors', icon: HandCoins, feature: 'vendors' },
        { to: `/dashboard/companies/${companyId}/cod-cashout`, label: 'COD Cashout', icon: Truck, feature: 'cod_cashout' },
        { to: `/dashboard/companies/${companyId}/intercompany`, label: 'Intercompany', icon: ArrowLeftRight, feature: 'intercompany' },
        { to: `/dashboard/companies/${companyId}/contra`, label: 'Contra Entries', icon: Repeat, feature: 'contra' },
        { to: `/dashboard/companies/${companyId}/bank-recon`, label: 'Bank Reconciliation', icon: Landmark, feature: 'bank_recon' },
        { to: `/dashboard/companies/${companyId}/assets`, label: 'Assets', icon: Box, feature: 'fixed_assets' },
        { to: `/dashboard/companies/${companyId}/reconciliation`, label: 'Legacy Reconciliation', icon: FileSpreadsheet, feature: 'reconciliation' },
        { to: `/dashboard/companies/${companyId}/cash-reconciliation`, label: 'Cash Reconciliation', icon: Wallet, feature: 'cash_reconciliation' },
        { to: `/dashboard/companies/${companyId}/reports`, label: 'Reports', icon: FileText, feature: 'reports' },
        { to: `/dashboard/companies/${companyId}/profit-loss`, label: 'Profit & Loss', icon: TrendingUp, feature: 'reports' },
        { to: `/dashboard/companies/${companyId}/dms-sync`, label: 'DMS Sync', icon: Database, feature: 'dms_sync' },
        { to: `/dashboard/companies/${companyId}/settings`, label: 'Settings', icon: Settings, feature: 'settings' },
      ]
    : [];

  const companyLinks = allCompanyLinks.filter((l) => hasFeature(l.feature));

  // Admin-only links bypass the per-module feature gate.
  const isAdmin = user?.role === 'super_admin' || user?.role === 'company_admin';
  if (companyId && isAdmin) {
    companyLinks.push({
      to: `/dashboard/companies/${companyId}/complaints`,
      label: 'Complaints',
      icon: MessageSquareWarning,
      feature: 'admin_only',
    });
    companyLinks.push({
      to: `/dashboard/companies/${companyId}/deleted-entries`,
      label: 'Deleted Entries',
      icon: Trash2,
      feature: 'admin_only',
    });
    companyLinks.push({
      to: `/dashboard/companies/${companyId}/audit-log`,
      label: 'Audit Log',
      icon: ClipboardList,
      feature: 'admin_only',
    });
  }

  return (
    <aside
      className={cn(
        'fixed left-0 top-0 z-40 h-screen border-r bg-card transition-all duration-300',
        collapsed ? 'w-16' : 'w-64'
      )}
    >
      <div className="flex h-full flex-col">
        <div className="flex h-16 items-center justify-between border-b px-3">
          <Link
            to="/dashboard"
            className={cn('flex items-center gap-2', collapsed && 'justify-center w-full')}
          >
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary text-primary-foreground text-sm font-bold">
              P
            </div>
            {!collapsed && <span className="text-lg font-bold">Packrs</span>}
          </Link>
          {!collapsed && (
            <button
              onClick={toggleSidebar}
              className="rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground transition-colors"
              title="Collapse sidebar"
            >
              <PanelLeftClose className="h-4 w-4" />
            </button>
          )}
        </div>

        {collapsed && (
          <div className="flex justify-center py-2">
            <button
              onClick={toggleSidebar}
              className="rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground transition-colors"
              title="Expand sidebar"
            >
              <PanelLeft className="h-4 w-4" />
            </button>
          </div>
        )}

        <nav className="flex-1 space-y-1 overflow-y-auto p-2">
          {!collapsed && (
            <p className="mb-2 px-3 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
              Overview
            </p>
          )}
          {masterLinks.map((link) => (
            <Link
              key={link.to}
              to={link.to}
              title={collapsed ? link.label : undefined}
              className={cn(
                'flex items-center rounded-lg py-2 text-sm font-medium transition-colors',
                collapsed ? 'justify-center px-2' : 'gap-3 px-3',
                pathname === link.to
                  ? 'bg-primary/10 text-primary'
                  : 'text-muted-foreground hover:bg-accent hover:text-foreground'
              )}
            >
              <link.icon className="h-4 w-4 shrink-0" />
              {!collapsed && link.label}
            </Link>
          ))}

          {companyId && (
            <>
              <div className="my-4 border-t" />
              {!collapsed && (
                <p className="mb-2 px-3 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                  {companyName || 'Company'}
                </p>
              )}
              {companyLinks.map((link) => (
                <Link
                  key={link.to}
                  to={link.to}
                  title={collapsed ? link.label : undefined}
                  className={cn(
                    'flex items-center rounded-lg py-2 text-sm font-medium transition-colors',
                    collapsed ? 'justify-center px-2' : 'gap-3 px-3',
                    pathname === link.to
                      ? 'bg-primary/10 text-primary'
                      : 'text-muted-foreground hover:bg-accent hover:text-foreground'
                  )}
                >
                  <link.icon className="h-4 w-4 shrink-0" />
                  {!collapsed && link.label}
                </Link>
              ))}
            </>
          )}
        </nav>

        <div className="border-t p-2">
          <button
            type="button"
            onClick={logout}
            title={collapsed ? 'Sign Out' : undefined}
            className={cn(
              'flex w-full items-center rounded-lg py-2 text-sm font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground',
              collapsed ? 'justify-center px-2' : 'gap-3 px-3'
            )}
          >
            <LogOut className="h-4 w-4 shrink-0" />
            {!collapsed && 'Sign Out'}
          </button>
        </div>
      </div>
    </aside>
  );
}
