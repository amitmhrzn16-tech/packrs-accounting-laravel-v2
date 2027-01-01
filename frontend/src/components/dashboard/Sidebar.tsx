import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '@/contexts/AuthContext';
import { useSidebarCollapsed, toggleSidebar } from '@/hooks/use-sidebar';
import { useIsMobile } from '@/hooks/use-is-mobile';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import {
  ReceiptText,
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
  X,
  Users,
  UserCheck,
  UserPlus,
  ChartColumn,
  Banknote,
  HandCoins,
  Coins,
  ArrowLeftRight,
  Repeat,
  Landmark,
  ShieldCheck,
  ShoppingBag,
  MapPin,
  PackageCheck,
  Truck,
  Store,
  UserCog,
  Briefcase,
  CalendarCheck,
  CalendarDays,
  Navigation,
  ClipboardList,
  ClipboardEdit,
  MessageSquareWarning,
  Box,
  Boxes,
  RefreshCcw,
  Trash2,
  ClipboardCheck,
  Paperclip,
  Plug,
  ChevronDown,
  ChevronRight,
  type LucideIcon,
  BookMarked,
  Scale,
  BookOpen,
  Fingerprint,
} from 'lucide-react';
import { cn } from '@/lib/utils';

interface SidebarProps {
  companyId?: string;
  companyName?: string;
  /** Per-company label for the vendors/clients area (falls back to "Vendors / Clients"). */
  vendorLabel?: string;
  /** A vendor's own portal: it runs no fleet, so courier reports don't apply. */
  isVendorPortal?: boolean;
  /** Mobile drawer open state (ignored on lg+ where the sidebar is a fixed rail). */
  mobileOpen?: boolean;
  /** Close the mobile drawer (e.g. tapping the X). */
  onClose?: () => void;
}

interface SidebarLink {
  to: string;
  label: string;
  icon: LucideIcon;
  feature: string;
  /**
   * Admin-only entries: visible to admins only, and additionally hidden when
   * the company switches the module off. `feature` holds the module key so the
   * same /my-features payload drives both.
   */
  adminOnly?: boolean;
}

interface SidebarGroup {
  kind: 'group';
  key: string;
  label: string;
  icon: LucideIcon;
  // If any of the listed features is enabled, the group renders.
  children: SidebarLink[];
}

type SidebarItem = ({ kind: 'link' } & SidebarLink) | SidebarGroup;

export function Sidebar({ companyId, companyName, vendorLabel, isVendorPortal = false, mobileOpen = false, onClose }: SidebarProps) {
  const vendorsLabel = vendorLabel || 'Vendors / Clients';
  const location = useLocation();
  const pathname = location.pathname;
  const collapsedPref = useSidebarCollapsed();
  const isMobile = useIsMobile();
  // The icon-only rail is a desktop-only affordance; the mobile drawer always
  // shows full labels.
  const collapsed = isMobile ? false : collapsedPref;
  const { user, logout } = useAuth();
  const { has: hasFeature } = useCompanyFeatures(companyId);

  const masterLinks = [
    { to: '/dashboard', label: 'Master Dashboard', icon: LayoutDashboard },
    ...(user?.role === 'super_admin'
      ? [{ to: '/dashboard/users', label: 'User Management', icon: Users }]
      : []),
    { to: '/dashboard/account', label: 'My Account', icon: UserCog },
  ];

  // Items can set adminOnly to require the admin role on top of the company
  // module toggle. Lets the same visibility filter handle both regular and
  // admin-only children inside groups, instead of a separate
  // push-after-filter path.
  const isAdmin = user?.role === 'super_admin' || user?.role === 'company_admin';

  const allCompanyItems: SidebarItem[] = companyId
    ? [
        { kind: 'link', to: `/dashboard/companies/${companyId}`, label: 'Dashboard', icon: LayoutDashboard, feature: 'dashboard' },
        {
          kind: 'group',
          key: 'transactions',
          label: 'Transactions',
          icon: ArrowDownUp,
          children: [
            { to: `/dashboard/companies/${companyId}/income`, label: 'Income', icon: TrendingUp, feature: 'income' },
            { to: `/dashboard/companies/${companyId}/online-orders`, label: 'Online Orders', icon: ShoppingBag, feature: 'online_orders' },
            { to: `/dashboard/companies/${companyId}/expenses`, label: 'Expenses', icon: TrendingDown, feature: 'expenses' },
            { to: `/dashboard/companies/${companyId}/payables`, label: 'Payables', icon: ClipboardCheck, feature: 'payables' },
            { to: `/dashboard/companies/${companyId}/transactions`, label: 'All Transactions', icon: ArrowDownUp, feature: 'transactions' },
            { to: `/dashboard/companies/${companyId}/creditors`, label: 'Creditors', icon: HandCoins, feature: 'vendors' },
          ],
        },
        {
          kind: 'group',
          key: 'hr',
          label: 'HR Dashboard',
          icon: Briefcase,
          children: [
            { to: `/dashboard/companies/${companyId}/hr`, label: 'Overview', icon: LayoutDashboard, feature: 'hr' },
            { to: `/dashboard/companies/${companyId}/hr-analytics`, label: 'HR Analytics', icon: ChartColumn, feature: 'hr_analytics' },
            { to: `/dashboard/companies/${companyId}/hr-onboarding`, label: 'Onboarding', icon: UserPlus, feature: 'hr_onboarding' },
            { to: `/dashboard/companies/${companyId}/staff`, label: 'Staff & Riders', icon: UserCheck, feature: 'staff' },
            { to: `/dashboard/companies/${companyId}/attendance`, label: 'Attendance', icon: CalendarCheck, feature: 'attendance' },
            { to: `/dashboard/companies/${companyId}/live-locations`, label: 'Live Locations', icon: Navigation, feature: 'live_locations' },
            { to: `/dashboard/companies/${companyId}/attendance/change-requests`, label: 'Attendance Changes', icon: ClipboardEdit, feature: 'attendance' },
            { to: `/dashboard/companies/${companyId}/fingerprint-punches`, label: 'Fingerprint Punches', icon: Fingerprint, feature: 'fingerprint_punches' },
            { to: `/dashboard/companies/${companyId}/leave-requests`, label: 'Leave Requests', icon: UserCheck, feature: 'attendance' },
            { to: `/dashboard/companies/${companyId}/hr-reports`, label: 'HR Reports', icon: ClipboardList, feature: 'attendance' },
            { to: `/dashboard/companies/${companyId}/staff-report`, label: 'Staff Report', icon: UserCheck, feature: 'staff' },
            { to: `/dashboard/companies/${companyId}/salary`, label: 'Salary Payments', icon: Banknote, feature: 'salary' },
            { to: `/dashboard/companies/${companyId}/advances`, label: 'Advances', icon: HandCoins, feature: 'advances' },
            { to: `/dashboard/companies/${companyId}/complaints`, label: 'Complaints', icon: MessageSquareWarning, feature: 'complaints' },
          ],
        },
        {
          kind: 'group',
          key: 'cash_entries',
          label: 'Cash Entries',
          icon: Wallet,
          children: [
            { to: `/dashboard/companies/${companyId}/intercompany`, label: 'Intercompany', icon: ArrowLeftRight, feature: 'intercompany' },
            { to: `/dashboard/companies/${companyId}/daily-cash`, label: 'Daily Cash', icon: Coins, feature: 'daily_cash' },
            { to: `/dashboard/companies/${companyId}/contra`, label: 'Contra Entries', icon: Repeat, feature: 'contra' },
            { to: `/dashboard/companies/${companyId}/bank-recon`, label: 'Bank Reconciliation', icon: Landmark, feature: 'bank_recon' },
            { to: `/dashboard/companies/${companyId}/money-check`, label: 'Money Check', icon: ShieldCheck, feature: 'money_check' },
            { to: `/dashboard/companies/${companyId}/cash-reconciliation`, label: 'Cash Reconciliation', icon: Wallet, feature: 'cash_reconciliation' },
            { to: `/dashboard/companies/${companyId}/reconciliation`, label: 'Legacy Reconciliation', icon: FileSpreadsheet, feature: 'reconciliation' },
          ],
        },
        { kind: 'link', to: `/dashboard/companies/${companyId}/vendors`, label: vendorsLabel, icon: Store, feature: 'vendors' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/cod-cashout`, label: 'COD Cashout', icon: Truck, feature: 'cod_cashout' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/vendor-rebates`, label: 'Vendor Rebates', icon: HandCoins, feature: 'vendor_rebates' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/exchange-orders`, label: 'Exchange Orders', icon: RefreshCcw, feature: 'exchange_orders' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/assets`, label: 'Assets', icon: Box, feature: 'fixed_assets' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/inventory`, label: 'Inventory', icon: Boxes, feature: 'inventory' },
        {
          kind: 'group',
          key: 'reports',
          label: 'Reports',
          icon: FileText,
          children: [
            { to: `/dashboard/companies/${companyId}/reports`, label: 'Reports', icon: FileText, feature: 'reports' },
            { to: `/dashboard/companies/${companyId}/profit-loss`, label: 'Profit & Loss', icon: TrendingUp, feature: 'reports' },
            // Per-vehicle running costs and rider figures — the courier's
            // fleet, which a vendor shop does not have. It shares the `reports`
            // module with Reports and P&L, so it can't be switched off on its
            // own; the side of the trade decides instead.
            ...(isVendorPortal
              ? []
              : [{ to: `/dashboard/companies/${companyId}/logistics-reports`, label: 'Logistics Reports', icon: Truck, feature: 'reports' }]),
            { to: `/dashboard/companies/${companyId}/attachments`, label: 'Attachments', icon: Paperclip, feature: 'reports' },
          ],
        },
        { kind: 'link', to: `/dashboard/companies/${companyId}/expense-vouchers`, label: 'Expense Vouchers', icon: ReceiptText, feature: 'expense_vouchers' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/documents`, label: 'Documents', icon: FileText, feature: 'documents' },
        {
          kind: 'group',
          key: 'books',
          label: 'Books',
          icon: BookMarked,
          children: [
            { to: `/dashboard/companies/${companyId}/journal-entries`, label: 'Journal Entries', icon: BookMarked, feature: 'general_ledger' },
            { to: `/dashboard/companies/${companyId}/trial-balance`, label: 'Trial Balance', icon: Scale, feature: 'general_ledger' },
            { to: `/dashboard/companies/${companyId}/ledger`, label: 'Ledger', icon: BookOpen, feature: 'general_ledger' },
          ],
        },
        {
          kind: 'group',
          key: 'dms',
          label: 'DMS',
          icon: Database,
          // The group shows when any child is granted. Each has a grant of its own.
          children: [
            { to: `/dashboard/companies/${companyId}/dms-sync`, label: 'DMS Sync', icon: Database, feature: 'dms_sync' },
            { to: `/dashboard/companies/${companyId}/busy-days`, label: 'Busy Days', icon: CalendarDays, feature: 'busy_days' },
            { to: `/dashboard/companies/${companyId}/delivery-areas`, label: 'Delivery Areas', icon: MapPin, feature: 'delivery_areas' },
            { to: `/dashboard/companies/${companyId}/parcel-sorting`, label: 'Parcel Sorting', icon: Truck, feature: 'parcel_sorting' },
            { to: `/dashboard/companies/${companyId}/pickups`, label: 'Pickups', icon: PackageCheck, feature: 'pickups' },
            { to: `/dashboard/companies/${companyId}/label-entry`, label: 'WhatsApp Labels', icon: ClipboardList, feature: 'whatsapp_labels' },
            { to: `/dashboard/companies/${companyId}/new-vendors`, label: 'New Vendors', icon: Store, feature: 'new_vendors' },
            { to: `/dashboard/companies/${companyId}/dms-cod-report`, label: 'COD Report', icon: Truck, feature: 'dms_cod_report' },
            { to: `/dashboard/companies/${companyId}/rider-cod-check`, label: 'Rider COD Check', icon: Users, feature: 'rider_cod_check' },
          ],
        },
        { kind: 'link', to: `/dashboard/companies/${companyId}/ncm`, label: 'NCM', icon: Truck, feature: 'ncm' },
        { kind: 'link', to: `/dashboard/companies/${companyId}/integrations`, label: 'Integrations', icon: Plug, feature: 'integrations' },
        {
          kind: 'group',
          key: 'system',
          label: 'System',
          icon: Settings,
          children: [
            { to: `/dashboard/companies/${companyId}/audit-log`, label: 'Audit Log', icon: ClipboardList, feature: 'audit_log' },
            { to: `/dashboard/companies/${companyId}/deleted-entries`, label: 'Deleted Entries', icon: Trash2, feature: 'deleted_entries' },
            { to: `/dashboard/companies/${companyId}/settings`, label: 'Settings', icon: Settings, feature: 'settings' },
          ],
        },
      ]
    : [];

  // Visibility: admin-only entries need the admin role AND the company module
  // switched on; everything else is driven by the feature grant alone. Groups
  // survive if any child is visible.
  const isLinkVisible = (l: SidebarLink) =>
    l.adminOnly ? isAdmin && hasFeature(l.feature) : hasFeature(l.feature);

  const companyItems: SidebarItem[] = allCompanyItems.flatMap<SidebarItem>((item) => {
    if (item.kind === 'link') {
      return isLinkVisible(item) ? [item] : [];
    }
    const visibleChildren = item.children.filter(isLinkVisible);
    return visibleChildren.length > 0
      ? [{ ...item, children: visibleChildren }]
      : [];
  });


  return (
    <aside
      className={cn(
        'fixed left-0 top-0 z-40 h-screen border-r bg-card transition-[width,transform] duration-300',
        collapsed ? 'w-16' : 'w-64',
        // Mobile: off-canvas drawer that slides in. Desktop (lg+): always visible rail.
        mobileOpen ? 'translate-x-0' : '-translate-x-full',
        'lg:translate-x-0'
      )}
    >
      <div className="flex h-full flex-col">
        <div className="flex h-14 items-center justify-between border-b px-3">
          <Link
            to="/dashboard"
            className={cn('flex items-center gap-2', collapsed && 'justify-center w-full')}
          >
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-primary text-primary-foreground text-sm font-bold">
              P
            </div>
            {!collapsed && <span className="text-base font-semibold">Packrs</span>}
          </Link>
          {/* Mobile: close (X). Desktop: collapse rail. */}
          <button
            onClick={onClose}
            className="flex h-11 w-11 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground transition-colors lg:hidden"
            title="Close menu"
            aria-label="Close menu"
          >
            <X className="h-5 w-5" />
          </button>
          {!collapsed && (
            <button
              onClick={toggleSidebar}
              className="tap hidden rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground transition-colors lg:inline-flex"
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
              className="tap rounded-md p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground transition-colors"
              title="Expand sidebar"
            >
              <PanelLeft className="h-4 w-4" />
            </button>
          </div>
        )}

        <nav className="flex-1 space-y-0.5 overflow-y-auto p-2">
          {!collapsed && (
            <p className="mb-2 px-3 text-xs font-medium text-muted-foreground">
              Overview
            </p>
          )}
          {masterLinks.map((link) => (
            <Link
              key={link.to}
              to={link.to}
              title={collapsed ? link.label : undefined}
              className={cn(
                'flex items-center rounded-md py-2.5 text-sm font-medium transition-colors lg:py-2',
                collapsed ? 'justify-center px-2' : 'gap-3 px-3',
                pathname === link.to
                  ? 'bg-primary/10 font-medium text-primary'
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
                <p className="mb-2 px-3 text-xs font-medium text-muted-foreground">
                  {companyName || 'Company'}
                </p>
              )}
              {companyItems.map((item) =>
                item.kind === 'link' ? (
                  <SidebarLinkRow
                    key={item.to}
                    item={item}
                    pathname={pathname}
                    collapsed={collapsed}
                  />
                ) : (
                  <SidebarGroupRow
                    key={item.key}
                    group={item}
                    pathname={pathname}
                    collapsed={collapsed}
                  />
                )
              )}
            </>
          )}
        </nav>

        <div className="border-t p-2">
          <button
            type="button"
            onClick={logout}
            title={collapsed ? 'Sign Out' : undefined}
            className={cn(
              'flex w-full items-center rounded-md py-2.5 text-sm font-medium text-muted-foreground lg:py-2 transition-colors hover:bg-accent hover:text-foreground',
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

function SidebarLinkRow({
  item,
  pathname,
  collapsed,
}: {
  item: SidebarLink;
  pathname: string;
  collapsed: boolean;
}) {
  const Icon = item.icon;
  return (
    <Link
      to={item.to}
      title={collapsed ? item.label : undefined}
      className={cn(
        'flex items-center rounded-md py-2.5 text-sm font-medium transition-colors lg:py-2',
        collapsed ? 'justify-center px-2' : 'gap-3 px-3',
        pathname === item.to
          ? 'bg-primary/10 font-medium text-primary'
          : 'text-muted-foreground hover:bg-accent hover:text-foreground',
      )}
    >
      <Icon className="h-4 w-4 shrink-0" />
      {!collapsed && item.label}
    </Link>
  );
}

const GROUP_STORAGE_PREFIX = 'sidebar-group-';

function SidebarGroupRow({
  group,
  pathname,
  collapsed,
}: {
  group: SidebarGroup;
  pathname: string;
  collapsed: boolean;
}) {
  const containsActive = group.children.some((c) => pathname === c.to || pathname.startsWith(c.to + '/'));

  // Open by default when any child route is active; otherwise honour the
  // user's saved preference (per-group, persisted in localStorage).
  const storageKey = `${GROUP_STORAGE_PREFIX}${group.key}`;
  const [open, setOpen] = useState<boolean>(() => {
    if (typeof window === 'undefined') return containsActive;
    const saved = localStorage.getItem(storageKey);
    if (saved === 'true') return true;
    if (saved === 'false') return false;
    return containsActive;
  });

  // Auto-expand when the user navigates into the group from elsewhere.
  useEffect(() => {
    if (containsActive) setOpen(true);
  }, [containsActive]);

  function handleToggle() {
    setOpen((prev) => {
      const next = !prev;
      try {
        localStorage.setItem(storageKey, String(next));
      } catch {
        // localStorage may be unavailable (private mode); ignore.
      }
      return next;
    });
  }

  // In collapsed/icon-only mode the dropdown UX doesn't fit. Render the
  // group's children as a flat icon list, prefixed by the group icon so
  // the visual hierarchy is still readable.
  if (collapsed) {
    return (
      <>
        <div
          className="flex justify-center py-1 text-muted-foreground/60"
          title={group.label}
        >
          <group.icon className="h-4 w-4" />
        </div>
        {group.children.map((child) => (
          <SidebarLinkRow key={child.to} item={child} pathname={pathname} collapsed />
        ))}
      </>
    );
  }

  const Icon = group.icon;
  const Chevron = open ? ChevronDown : ChevronRight;

  return (
    <div>
      <button
        type="button"
        onClick={handleToggle}
        aria-expanded={open}
        className={cn(
          'flex w-full items-center gap-3 rounded-md px-3 py-2.5 text-sm lg:py-2 font-medium transition-colors',
          containsActive
            ? 'text-foreground'
            : 'text-muted-foreground hover:bg-accent hover:text-foreground',
        )}
      >
        <Icon className="h-4 w-4 shrink-0" />
        <span className="flex-1 text-left">{group.label}</span>
        <Chevron className="h-3.5 w-3.5 shrink-0 transition-transform" />
      </button>
      {open && (
        <div className="ml-5 mt-0.5 space-y-0.5 border-l pl-2">
          {group.children.map((child) => {
            const ChildIcon = child.icon;
            return (
              <Link
                key={child.to}
                to={child.to}
                className={cn(
                  'flex items-center gap-3 rounded-md px-3 py-2.5 text-sm transition-colors lg:py-1.5',
                  pathname === child.to
                    ? 'bg-primary/10 font-medium text-primary'
                    : 'text-muted-foreground hover:bg-accent hover:text-foreground',
                )}
              >
                <ChildIcon className="h-3.5 w-3.5 shrink-0" />
                {child.label}
              </Link>
            );
          })}
        </div>
      )}
    </div>
  );
}
