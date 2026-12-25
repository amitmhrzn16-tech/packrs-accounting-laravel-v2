import { useEffect, useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import {
  TrendingUp,
  TrendingDown,
  Wallet,
  ArrowDownUp,
  Landmark,
  Users as UsersIcon,
  Banknote,
  HandCoins,
  Coins,
  ChevronRight,
  AlertTriangle,
} from 'lucide-react';
import {
  BarChart,
  Bar,
  LineChart,
  Line,
  PieChart,
  Pie,
  Cell,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  Legend,
  LabelList,
  ResponsiveContainer,
} from 'recharts';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import AccountBalancesCard from '@/components/dashboard/AccountBalancesCard';
import api from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { formatCurrency, formatDate } from '@/lib/utils';

interface Stats {
  opening_balance: number;
  total_income: number;
  total_expense: number;
  net_balance: number;
  transaction_count?: number;
  currency?: string;
  income_by_method?: Record<string, number>;
  expense_by_method?: Record<string, number>;
  net_by_method?: Record<string, number>;
  opening_balance_by_method?: Record<string, number>;
  transaction_count_by_method?: Record<string, number>;
}

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  amount: number;
  type: 'income' | 'expense';
}

interface ChartEntry {
  month: string;
  income: number;
  expense: number;
}

interface PayrollSummary {
  month: string;
  employee_count: number;
  total_base_salary: number;
  total_net_amount: number;
  paid_count: number;
  pending_count: number;
}

interface StaffMember {
  id: string | number;
  name: string;
  role?: string;
  salary?: number;
}

interface Advance {
  id: number;
  staff_name?: string;
  amount: number;
  date: string;
  remaining?: number;
  status?: string;
}

interface DailyCashEntry {
  id: number;
  staff_name?: string;
  date: string;
  category?: string;
  amount: number;
}

interface ReportCategory {
  category_name: string;
  income: number;
  expense: number;
}

interface PaymentMethodEntry {
  payment_method: string;
  income: number;
  expense: number;
}

interface CodFlowRow {
  payment_method: string;
  label: string;
  collected: number;
  cashed_out: number;
  pending_out: number;
  gap: number;
}

interface CashFlowForecast {
  as_of: string;
  horizon_days: number;
  current_available: number;
  expected_inflow: number;
  expected_outflow: number;
  projected_balance: number;
  components: {
    rider_collections_last_7d: number;
    pending_cashouts: number;
    pending_salaries: number;
  };
}

const COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#06b6d4', '#f97316'];

/**
 * Categorical series hues, assigned in fixed order and never cycled — a hue
 * belongs to an entity, not to its position, so a filter that drops a series
 * must not repaint the survivors. Validated for colour-vision separation
 * (worst adjacent pair ΔE 9.1 protan, 19.6 normal) against a light surface.
 */
const SERIES = ['#463ed0', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300'];

/** Thin, quiet axes: the marks carry the chart. */
const AXIS = {
  tick: { fontSize: 11, fill: 'hsl(var(--muted-foreground))' },
  axisLine: { stroke: 'hsl(var(--border))' },
  tickLine: false,
};
const TOOLTIP = {
  cursor: { fill: 'hsl(var(--muted))' },
  contentStyle: { borderRadius: 8, borderColor: 'hsl(var(--border))', fontSize: 12 },
};

/** Axis and bar-end labels. */
function exactAmount(v: number): string {
  // Grouped and unrounded, without the currency symbol: an axis tick or a
  // bar-end label repeats dozens of times, and the symbol is already on every
  // figure the chart sits beside.
  //
  // This used to shorten to "58.4L". On a chart that is a readable scale; on
  // this one it was also the number people read off the bar, and 58.4L is any
  // value across a 50,000 range — so two bars differing by more than most
  // entries in the ledger drew the same label.
  return Math.round(v).toLocaleString('en-IN');
}

function categoryName(c: Transaction['category']): string {
  if (!c) return '';
  if (typeof c === 'string') return c;
  return c.name ?? '';
}

function currentMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function yearStart() {
  const d = new Date();
  return `${d.getFullYear()}-01-01`;
}

function today() {
  return new Date().toISOString().split('T')[0];
}

/**
 * Which panels this company's dashboard should show, and the chart-of-accounts
 * figures behind the accounting ones. Resolved server-side from the company's
 * profile intersected with its enabled modules.
 */
interface DashboardShape {
  profile: string;
  profile_label: string;
  is_courier: boolean;
  sections: string[];
  period: { from: string; to: string };
  ledger: 'journal' | 'transactions';
  financials: {
    profit_loss?: { source: string; revenue: number; expenses: number; net: number; by_account: AccountLine[] };
    balance_sheet?: {
      available: boolean; reason?: string;
      assets?: number; liabilities?: number; equity?: number; retained_result?: number;
      by_account?: AccountLine[];
    };
    receivables?: { available: boolean; balance: number };
    payables?: { available: boolean; balance: number };
    expense_categories?: { source: string; items: { label: string; amount: number }[] };
  };
}

interface AccountLine {
  code: string;
  name: string;
  type: string;
  subtype?: string | null;
  amount: number;
}

export default function CompanyDashboard() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, modules } = useCompanyFeatures(companyId);
  const [shape, setShape] = useState<DashboardShape | null>(null);
  const [stats, setStats] = useState<Stats | null>(null);
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [chartData, setChartData] = useState<ChartEntry[]>([]);
  const [payroll, setPayroll] = useState<PayrollSummary | null>(null);
  const [staffCount, setStaffCount] = useState(0);
  const [riderCount, setRiderCount] = useState(0);
  const [advances, setAdvances] = useState<Advance[]>([]);
  const [dailyCash, setDailyCash] = useState<DailyCashEntry[]>([]);
  const [categoryBreakdown, setCategoryBreakdown] = useState<ReportCategory[]>([]);
  const [methodBreakdown, setMethodBreakdown] = useState<PaymentMethodEntry[]>([]);
  const [codFlow, setCodFlow] = useState<CodFlowRow[]>([]);
  const [forecast, setForecast] = useState<CashFlowForecast | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  // Wait for /my-features before loading. Half the fetches below are gated on
  // can(), which answers false until the grants land — firing this on mount
  // skipped them permanently and left those cards stuck on their empty state.
  useEffect(() => {
    if (!modules) return;
    loadAll();
  }, [companyId, modules]);

  async function loadAll() {
    setIsLoading(true);
    try {
      const thisMonth = currentMonth();
      // Skip endpoints the current user has no permission to view — keeps the
      // array indices stable for the handlers below and avoids noisy 403s.
      const skip = Promise.resolve({ data: null });
      const results = await Promise.allSettled([
        api.get(`/companies/${companyId}/stats`),
        can('transactions', 'view') ? api.get(`/companies/${companyId}/transactions?per_page=8`) : skip,
        api.get(`/companies/${companyId}/chart-data`),
        can('salary', 'view') ? api.get(`/companies/${companyId}/payroll-summary?start_month=${thisMonth}&end_month=${thisMonth}`) : skip,
        can('staff', 'view') ? api.get(`/companies/${companyId}/staff`) : skip,
        can('advances', 'view') ? api.get(`/companies/${companyId}/advance-payments?per_page=100`) : skip,
        can('daily_cash', 'view') ? api.get(`/companies/${companyId}/daily-cash?per_page=5`) : skip,
        can('reports', 'view') ? api.get(`/companies/${companyId}/reports`, {
          params: { start_date: yearStart(), end_date: today() },
        }) : skip,
        can('cod_cashout', 'view') ? api.get(`/companies/${companyId}/cod-flow`) : skip,
        api.get(`/companies/${companyId}/cash-flow-forecast`).catch(() => ({ data: null })),
        api.get(`/companies/${companyId}/dashboard`),
      ]);

      if (results[0].status === 'fulfilled') {
        setStats(results[0].value.data?.data ?? results[0].value.data);
      }
      if (results[1].status === 'fulfilled') {
        const p = results[1].value.data?.data ?? results[1].value.data;
        setTransactions(Array.isArray(p) ? p : []);
      }
      if (results[2].status === 'fulfilled') {
        const p = results[2].value.data?.data ?? results[2].value.data;
        setChartData(Array.isArray(p) ? p : []);
      }
      if (results[3].status === 'fulfilled') {
        const p = results[3].value.data?.data ?? results[3].value.data;
        const arr = Array.isArray(p) ? p : [];
        setPayroll(arr[0] ?? null);
      }
      if (results[4].status === 'fulfilled') {
        const p = results[4].value.data?.data ?? results[4].value.data;
        const staff: StaffMember[] = Array.isArray(p) ? p : [];
        setStaffCount(staff.length);
        setRiderCount(staff.filter((s) => (s.role ?? '').toLowerCase().includes('rider')).length);
      }
      if (results[5].status === 'fulfilled') {
        const p = results[5].value.data?.data ?? results[5].value.data;
        setAdvances(Array.isArray(p) ? p : []);
      }
      if (results[6].status === 'fulfilled') {
        const p = results[6].value.data?.data ?? results[6].value.data;
        setDailyCash(Array.isArray(p) ? p : []);
      }
      if (results[7].status === 'fulfilled') {
        const r = results[7].value.data ?? {};
        setCategoryBreakdown(Array.isArray(r.category_breakdown) ? r.category_breakdown : []);
        setMethodBreakdown(Array.isArray(r.payment_method_breakdown) ? r.payment_method_breakdown : []);
      }
      if (results[8].status === 'fulfilled') {
        const p = results[8].value.data?.data ?? results[8].value.data;
        setCodFlow(Array.isArray(p) ? p : []);
      }
      if (results[9].status === 'fulfilled') {
        const p = results[9].value.data?.data ?? results[9].value.data;
        setForecast(p && typeof p === 'object' && 'projected_balance' in p ? (p as CashFlowForecast) : null);
      }
      if (results[10].status === 'fulfilled') {
        setShape(results[10].value.data ?? null);
      }
    } finally {
      setIsLoading(false);
    }
  }

  /**
   * Whether a panel belongs on this company's dashboard.
   *
   * Defaults to true until the shape lands, so the first paint is the full
   * dashboard rather than an empty page that fills in — and so a failed
   * request degrades to showing everything rather than nothing.
   */
  const show = (section: string) => !shape || shape.sections.includes(section);

  const currency = stats?.currency ?? 'NPR';
  const financials = shape?.financials;

  // Balance trend — running cumulative
  const balanceTrend = useMemo(() => {
    let running = Number(stats?.opening_balance ?? 0);
    return chartData.map((c) => {
      running += Number(c.income) - Number(c.expense);
      return { month: c.month, balance: running };
    });
  }, [chartData, stats?.opening_balance]);

  // Top 5 expense categories
  const topExpenseCategories = useMemo(() => {
    return categoryBreakdown
      .filter((c) => Number(c.expense) > 0)
      .map((c) => ({ name: c.category_name, value: Number(c.expense) }))
      .sort((a, b) => b.value - a.value)
      .slice(0, 6);
  }, [categoryBreakdown]);

  const outstandingAdvances = advances.reduce((s, a) => s + Number(a.remaining ?? 0), 0);
  const todayCash = dailyCash
    .filter((d) => d.date?.split('T')[0] === today())
    .reduce((s, d) => s + Number(d.amount), 0);

  const incomeMethods = methodBreakdown.filter((m) => Number(m.income) > 0);
  const expenseMethods = methodBreakdown.filter((m) => Number(m.expense) > 0);

  function toBreakdown(source?: Record<string, number>, tone?: 'positive' | 'negative' | 'neutral') {
    if (!source) return undefined;
    const entries = Object.entries(source)
      .filter(([, v]) => Number(v) !== 0)
      .sort((a, b) => Math.abs(Number(b[1])) - Math.abs(Number(a[1])))
      .slice(0, 4);
    if (entries.length === 0) return undefined;
    return entries.map(([label, v]) => ({
      label,
      value: formatCurrency(Number(v), currency),
      tone: tone ?? (Number(v) >= 0 ? 'positive' : 'negative'),
    }));
  }

  const incomeBreakdown = toBreakdown(stats?.income_by_method, 'positive');
  const expenseBreakdown = toBreakdown(stats?.expense_by_method, 'negative');
  const netBreakdown = toBreakdown(stats?.net_by_method);
  const openingBreakdown = toBreakdown(stats?.opening_balance_by_method);

  const txnCountBreakdown = useMemo(() => {
    const src = stats?.transaction_count_by_method;
    if (!src) return undefined;
    const entries = Object.entries(src)
      .filter(([, v]) => Number(v) > 0)
      .sort((a, b) => Number(b[1]) - Number(a[1]))
      .slice(0, 4);
    if (entries.length === 0) return undefined;
    return entries.map(([label, v]) => ({
      label,
      value: `${v}`,
      tone: 'neutral' as const,
    }));
  }, [stats?.transaction_count_by_method]);

  if (isLoading) {
    return (
      <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
        {[1, 2, 3, 4, 5].map((i) => (
          <div key={i} className="h-32 rounded-lg border bg-card animate-pulse" />
        ))}
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Dashboard Overview</h1>
          <p className="text-sm text-muted-foreground">
            {shape ? `${shape.profile_label} · ${shape.period.from} to ${shape.period.to}` : 'Loading…'}
          </p>
        </div>
        {/* Which ledger the accounting figures came from. Shown so a zero can
            be read as "nothing happened" rather than "nothing was posted". */}
        {shape && (
          <Badge variant={shape.ledger === 'journal' ? 'default' : 'secondary'}>
            {shape.ledger === 'journal' ? 'Double-entry ledger' : 'Transactions ledger'}
          </Badge>
        )}
      </div>

      {shape?.profile === 'personal' && companyId && can('contra', 'view') && (
        <AccountBalancesCard companyId={companyId} showTransfers />
      )}

      {/* ── Accounting panels: profit & loss, receivables, payables ───────── */}
      {show('profit_loss') && financials?.profit_loss && (
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
          <Card className="lg:col-span-2">
            <CardHeader>
              <CardTitle className="text-base">Profit &amp; Loss</CardTitle>
            </CardHeader>
            <CardContent>
              {/* A line each on a phone: three lakh figures side by side ran into each other. */}
              <div className="divide-y sm:grid sm:grid-cols-3 sm:gap-4 sm:divide-y-0 [&>div]:flex [&>div]:items-baseline [&>div]:justify-between [&>div]:py-2.5 sm:[&>div]:block sm:[&>div]:py-0">
                <div>
                  <p className="text-[13px] text-muted-foreground">Revenue</p>
                  <p className="text-xl font-semibold tabular-nums">
                    {formatCurrency(financials.profit_loss.revenue, currency)}
                  </p>
                </div>
                <div>
                  <p className="text-[13px] text-muted-foreground">Expenses</p>
                  <p className="text-xl font-semibold tabular-nums">
                    {formatCurrency(financials.profit_loss.expenses, currency)}
                  </p>
                </div>
                <div>
                  <p className="text-[13px] text-muted-foreground">Net</p>
                  <p
                    className={`text-xl font-semibold ${
                      financials.profit_loss.net >= 0 ? 'text-emerald-600' : 'text-red-600'
                    }`}
                  >
                    {formatCurrency(financials.profit_loss.net, currency)}
                  </p>
                </div>
              </div>

              {financials.profit_loss.by_account.length > 0 && (
                <div className="mt-4 divide-y border-t pt-2">
                  {financials.profit_loss.by_account.slice(0, 8).map((a) => (
                    <div key={a.code} className="flex items-center justify-between py-1.5 text-sm">
                      <span className="text-muted-foreground">
                        <span className="font-mono text-xs">{a.code}</span> {a.name}
                      </span>
                      <span className={a.type === 'income' ? 'text-emerald-600' : ''}>
                        {formatCurrency(a.amount, currency)}
                      </span>
                    </div>
                  ))}
                </div>
              )}
            </CardContent>
          </Card>

          <div className="grid grid-cols-2 gap-4 lg:grid-cols-1">
            {show('receivables') && financials.receivables?.available && (
              <Card>
                <CardHeader>
                  <CardTitle className="text-base">Owed to you</CardTitle>
                </CardHeader>
                <CardContent>
                  <p className="text-lg font-semibold tracking-tight tabular-nums sm:text-2xl">
                    {formatCurrency(financials.receivables.balance, currency)}
                  </p>
                  <p className="text-xs text-muted-foreground">Accounts receivable</p>
                </CardContent>
              </Card>
            )}
            {show('payables') && financials.payables?.available && (
              <Card>
                <CardHeader>
                  <CardTitle className="text-base">You owe</CardTitle>
                </CardHeader>
                <CardContent>
                  <p className="text-lg font-semibold tracking-tight tabular-nums sm:text-2xl">
                    {formatCurrency(financials.payables.balance, currency)}
                  </p>
                  <p className="text-xs text-muted-foreground">Accounts payable</p>
                </CardContent>
              </Card>
            )}
          </div>
        </div>
      )}

      {show('balance_sheet') && financials?.balance_sheet && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Balance Sheet</CardTitle>
          </CardHeader>
          <CardContent>
            {!financials.balance_sheet.available ? (
              // Deliberately not a row of zeros: "we can't answer that" and
              // "everything is zero" are different statements.
              <p className="py-4 text-sm text-muted-foreground">{financials.balance_sheet.reason}</p>
            ) : (
              <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                <div>
                  <p className="text-xs text-muted-foreground">Assets</p>
                  <p className="text-xl font-semibold">
                    {formatCurrency(financials.balance_sheet.assets ?? 0, currency)}
                  </p>
                </div>
                <div>
                  <p className="text-xs text-muted-foreground">Liabilities</p>
                  <p className="text-xl font-semibold">
                    {formatCurrency(financials.balance_sheet.liabilities ?? 0, currency)}
                  </p>
                </div>
                <div>
                  <p className="text-xs text-muted-foreground">Equity</p>
                  <p className="text-xl font-semibold">
                    {formatCurrency(financials.balance_sheet.equity ?? 0, currency)}
                  </p>
                </div>
                <div>
                  <p className="text-xs text-muted-foreground">Result this period</p>
                  <p className="text-xl font-semibold">
                    {formatCurrency(financials.balance_sheet.retained_result ?? 0, currency)}
                  </p>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {/* Primary stat cards */}
      <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4">
        <StatCard
          title="Opening Balance"
          value={formatCurrency(Number(stats?.opening_balance ?? 0), currency)}
          icon={<Landmark className="h-4 w-4 text-indigo-500" />}
          breakdown={openingBreakdown}
        />
        <StatCard
          title="Total Income"
          value={formatCurrency(Number(stats?.total_income ?? 0), currency)}
          icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
          breakdown={incomeBreakdown}
        />
        <StatCard
          title="Total Expenses"
          value={formatCurrency(Number(stats?.total_expense ?? 0), currency)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
          breakdown={expenseBreakdown}
        />
        <StatCard
          title="Net Balance"
          value={formatCurrency(Number(stats?.net_balance ?? 0), currency)}
          icon={<Wallet className="h-4 w-4 text-blue-500" />}
          breakdown={netBreakdown}
        />
        <StatCard
          title="Transactions"
          value={String(stats?.transaction_count ?? transactions.length)}
          icon={<ArrowDownUp className="h-4 w-4 text-orange-500" />}
          breakdown={txnCountBreakdown}
        />
      </div>

      {/* 7-day Cash Flow Forecast */}
      {forecast && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Wallet className="h-4 w-4" /> 7-Day Cash Flow Forecast
            </CardTitle>
          </CardHeader>
          <CardContent>
            <div className="-mx-4 grid grid-cols-2 border-y sm:-mx-5 md:grid-cols-4 [&>div:nth-child(-n+2)]:border-b md:[&>div]:!border-b-0 [&>div:nth-child(even)]:border-l md:[&>div+div]:border-l">
              <div className="p-3 sm:px-5">
                <p className="text-xs text-muted-foreground">Current available</p>
                <p
                  className={`mt-1 text-[17px] font-semibold tracking-tight tabular-nums sm:text-lg ${
                    forecast.current_available < 0 ? 'text-red-600' : 'text-emerald-600'
                  }`}
                >
                  {formatCurrency(forecast.current_available, currency)}
                </p>
                <p className="text-[11px] text-muted-foreground">across all methods</p>
              </div>
              <div className="p-3 sm:px-5">
                <p className="text-xs text-muted-foreground">Expected inflow</p>
                <p className="mt-1 text-[17px] font-semibold tracking-tight tabular-nums sm:text-lg text-emerald-600">
                  +{formatCurrency(forecast.expected_inflow, currency)}
                </p>
                <p className="text-[11px] text-muted-foreground">last 7d rider collections</p>
              </div>
              <div className="p-3 sm:px-5">
                <p className="text-xs text-muted-foreground">Expected outflow</p>
                <p className="mt-1 text-[17px] font-semibold tracking-tight tabular-nums sm:text-lg text-red-600">
                  −{formatCurrency(forecast.expected_outflow, currency)}
                </p>
                <p className="text-[11px] text-muted-foreground">
                  pending cashouts + salaries
                </p>
              </div>
              <div className="bg-muted/50 p-3 sm:px-5">
                <p className="text-xs text-muted-foreground">Projected balance</p>
                <p
                  className={`mt-1 text-[17px] font-semibold tracking-tight tabular-nums sm:text-lg ${
                    forecast.projected_balance < 0 ? 'text-red-600' : 'text-emerald-600'
                  }`}
                >
                  {formatCurrency(forecast.projected_balance, currency)}
                </p>
                <p className="text-[11px] text-muted-foreground">in {forecast.horizon_days} days</p>
              </div>
            </div>
            <div className="mt-3 grid grid-cols-1 md:grid-cols-3 gap-x-8 gap-y-2 text-xs text-muted-foreground">
              <div className="flex justify-between">
                <span>Rider collections (last 7d)</span>
                <span className="tabular-nums">
                  {formatCurrency(forecast.components.rider_collections_last_7d, currency)}
                </span>
              </div>
              <div className="flex justify-between">
                <span>Pending COD cashouts</span>
                <span className="tabular-nums">
                  {formatCurrency(forecast.components.pending_cashouts, currency)}
                </span>
              </div>
              <div className="flex justify-between">
                <span>Pending salaries</span>
                <span className="tabular-nums">
                  {formatCurrency(forecast.components.pending_salaries, currency)}
                </span>
              </div>
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              Conservative projection. Inflow is the actual last 7 days of approved rider
              collections (no extrapolation). Outflow includes every pending cashout and salary
              even if disbursement is further out — those are real obligations.
            </p>
          </CardContent>
        </Card>
      )}

      {/* COD Flow — collected vs cashed out vs pending, per method */}
      {show('cod_flow') && codFlow.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center justify-between text-base">
              <span className="flex items-center gap-2">
                <HandCoins className="h-4 w-4" /> COD Flow — Collected vs. Cashed Out
              </span>
              <Link
                to={`/dashboard/companies/${companyId}/cod-cashout`}
                className="flex items-center gap-1 text-[13px] font-medium text-primary hover:underline"
              >
                Manage Cashouts <ChevronRight className="h-3 w-3" />
              </Link>
            </CardTitle>
          </CardHeader>
          <CardContent>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Collected</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cashed out</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Pending out</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Gap</th>
                  </tr>
                </thead>
                <tbody>
                  {codFlow.map((r) => {
                    const undeposited = r.gap > 0;
                    return (
                      <tr key={r.payment_method} className="border-b last:border-0">
                        <td className="py-2 px-3 font-medium">{r.label}</td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          {formatCurrency(r.collected, currency)}
                        </td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          {formatCurrency(r.cashed_out, currency)}
                        </td>
                        <td className="py-2 px-3 text-right tabular-nums">
                          {r.pending_out > 0 ? (
                            <span className="inline-flex items-center gap-1 text-amber-600">
                              <AlertTriangle className="h-3 w-3" />
                              {formatCurrency(r.pending_out, currency)}
                            </span>
                          ) : (
                            formatCurrency(0, currency)
                          )}
                        </td>
                        <td
                          className={`py-2 px-3 text-right tabular-nums font-semibold ${
                            Math.abs(r.gap) < 1
                              ? 'text-muted-foreground'
                              : undeposited
                                ? 'text-amber-600'
                                : 'text-red-600'
                          }`}
                        >
                          {r.gap >= 0 ? '+' : ''}
                          {formatCurrency(r.gap, currency)}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {codFlow.map((r) => {
                const undeposited = r.gap > 0;
                return (
                  <div key={r.payment_method} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{r.label}</p>
                        <p className="text-xs text-muted-foreground">Collected</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(r.collected, currency)}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="tabular-nums">Cashed out: {formatCurrency(r.cashed_out, currency)}</span>
                      <span className="tabular-nums">
                        Pending out:{' '}
                        {r.pending_out > 0 ? (
                          <span className="inline-flex items-center gap-1 text-amber-600">
                            <AlertTriangle className="h-3 w-3" />
                            {formatCurrency(r.pending_out, currency)}
                          </span>
                        ) : (
                          formatCurrency(0, currency)
                        )}
                      </span>
                      <span
                        className={`tabular-nums font-semibold ${
                          Math.abs(r.gap) < 1
                            ? 'text-muted-foreground'
                            : undeposited
                              ? 'text-amber-600'
                              : 'text-red-600'
                        }`}
                      >
                        Gap: {r.gap >= 0 ? '+' : ''}
                        {formatCurrency(r.gap, currency)}
                      </span>
                    </div>
                  </div>
                );
              })}
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              Gap = collected − cashed out − pending out. Positive (amber) means COD has been collected
              but not yet paid to vendors. Negative (red) means more was cashed out than the rider
              collections account for — usually means cashouts haven't been matched to their source
              collections yet, or a balance carried over from an earlier period.
            </p>
          </CardContent>
        </Card>
      )}

      {/* Payroll & Staff overview */}
      {show('payroll') && (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center justify-between text-base">
            <span className="flex items-center gap-2">
              <UsersIcon className="h-4 w-4" /> Payroll &amp; Staff Overview
            </span>
            <Link
              to={`/dashboard/companies/${companyId}/staff`}
              className="flex items-center gap-1 text-[13px] font-medium text-primary hover:underline"
            >
              Manage Staff <ChevronRight className="h-3 w-3" />
            </Link>
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
            <div>
              <p className="text-xs text-muted-foreground">Total Staff</p>
              <p className="mt-1 text-lg font-semibold tabular-nums">{staffCount}</p>
              <p className="text-[11px] text-muted-foreground">{riderCount} riders</p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Monthly Payroll</p>
              <p className="mt-1 text-lg font-semibold tabular-nums">
                {formatCurrency(Number(payroll?.total_net_amount ?? 0), currency)}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Paid This Month</p>
              <p className="mt-1 text-lg font-semibold tabular-nums">{payroll?.paid_count ?? 0}</p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Advances Due</p>
              <p
                className={`mt-1 text-lg font-semibold tabular-nums ${
                  outstandingAdvances > 0 ? 'text-red-600' : ''
                }`}
              >
                {formatCurrency(outstandingAdvances, currency)}
              </p>
            </div>
            <div>
              <p className="text-xs text-muted-foreground">Today&apos;s Cash</p>
              <p className="mt-1 text-lg font-semibold tabular-nums">{formatCurrency(todayCash, currency)}</p>
            </div>
          </div>
        </CardContent>
      </Card>
      )}

      {/* Income vs Expense bar chart + Balance Trend line chart */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Income vs Expenses</CardTitle>
          </CardHeader>
          <CardContent>
            {chartData.length === 0 ? (
              <p className="py-12 text-center text-sm text-muted-foreground">No data yet</p>
            ) : (
              <ResponsiveContainer width="100%" height={280}>
                <BarChart data={chartData}>
                  <CartesianGrid vertical={false} stroke="hsl(var(--border))" />
                  <XAxis dataKey="month" {...AXIS} />
                  <YAxis width={64} tickFormatter={(v) => exactAmount(Number(v))} {...AXIS} />
                  <Tooltip {...TOOLTIP} formatter={(v) => formatCurrency(Number(v), currency)} />
                  <Legend iconType="circle" iconSize={8} wrapperStyle={{ fontSize: 12 }} />
                  <Bar dataKey="income" name="Income" fill="#178561" radius={[3, 3, 0, 0]} maxBarSize={22} />
                  <Bar dataKey="expense" name="Expenses" fill="#e08a5f" radius={[3, 3, 0, 0]} maxBarSize={22} />
                </BarChart>
              </ResponsiveContainer>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base">Balance Trend</CardTitle>
          </CardHeader>
          <CardContent>
            {balanceTrend.length === 0 ? (
              <p className="py-12 text-center text-sm text-muted-foreground">No data yet</p>
            ) : (
              <ResponsiveContainer width="100%" height={280}>
                <LineChart data={balanceTrend}>
                  <CartesianGrid vertical={false} stroke="hsl(var(--border))" />
                  <XAxis dataKey="month" {...AXIS} />
                  <YAxis width={64} tickFormatter={(v) => exactAmount(Number(v))} {...AXIS} />
                  <Tooltip {...TOOLTIP} formatter={(v) => formatCurrency(Number(v), currency)} />
                  <Line
                    type="monotone"
                    dataKey="balance"
                    name="Balance"
                    stroke="hsl(var(--primary))"
                    strokeWidth={2}
                    dot={{ r: 2.5, fill: 'hsl(var(--card))' }}
                  />
                </LineChart>
              </ResponsiveContainer>
            )}
          </CardContent>
        </Card>
      </div>

      {/* Top Expense Categories + Payment Method */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Top Expense Categories</CardTitle>
          </CardHeader>
          <CardContent>
            {topExpenseCategories.length === 0 ? (
              <p className="py-12 text-center text-sm text-muted-foreground">No expense data</p>
            ) : (
              // A pie labelled every slice inline, so the four small categories
              // stacked their labels and leader lines into one unreadable smear.
              // Ranked magnitude across categories is a bar's job: names sit on
              // the axis, so they can't collide, and lengths compare far better
              // than angles. One series, so no legend — the title names it.
              <ResponsiveContainer width="100%" height={Math.max(200, topExpenseCategories.length * 44)}>
                <BarChart
                  data={topExpenseCategories}
                  layout="vertical"
                  margin={{ top: 4, right: 104, bottom: 4, left: 8 }}
                  barCategoryGap={6}
                >
                  <CartesianGrid horizontal={false} stroke="currentColor" className="text-muted-foreground/15" />
                  <XAxis
                    type="number"
                    tickFormatter={(v) => exactAmount(Number(v))}
                    tick={{ fontSize: 11 }}
                    stroke="currentColor"
                    className="text-muted-foreground"
                  />
                  <YAxis
                    type="category"
                    dataKey="name"
                    width={150}
                    tick={{ fontSize: 11 }}
                    stroke="currentColor"
                    className="text-muted-foreground"
                  />
                  <Tooltip
                    cursor={{ fill: 'currentColor', className: 'text-muted-foreground/10' }}
                    formatter={(v) => formatCurrency(Number(v), currency)}
                  />
                  {/* LabelList, not <Bar label={{formatter}}> — the latter
                      silently renders nothing, which a build check won't catch. */}
                  <Bar dataKey="value" fill={SERIES[0]} radius={[0, 4, 4, 0]} maxBarSize={22}>
                    <LabelList
                      dataKey="value"
                      position="right"
                      fontSize={11}
                      className="fill-muted-foreground"
                      formatter={(v: any) => exactAmount(Number(v))}
                    />
                  </Bar>
                </BarChart>
              </ResponsiveContainer>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base">Income / Expense by Payment Method</CardTitle>
          </CardHeader>
          <CardContent>
            {methodBreakdown.length === 0 ? (
              <p className="py-12 text-center text-sm text-muted-foreground">No data</p>
            ) : (
              <div className="space-y-4">
                <div>
                  <p className="text-xs font-medium text-muted-foreground mb-2">Income</p>
                  {incomeMethods.length === 0 ? (
                    <p className="text-xs text-muted-foreground">No income yet</p>
                  ) : (
                    <div className="space-y-1">
                      {incomeMethods.map((m) => (
                        <div key={m.payment_method} className="flex items-center justify-between text-sm">
                          <span className="capitalize">{m.payment_method}</span>
                          <span className="font-medium text-emerald-600">
                            {formatCurrency(Number(m.income), currency)}
                          </span>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
                <div className="border-t pt-4">
                  <p className="text-xs font-medium text-muted-foreground mb-2">Expenses</p>
                  {expenseMethods.length === 0 ? (
                    <p className="text-xs text-muted-foreground">No expenses yet</p>
                  ) : (
                    <div className="space-y-1">
                      {expenseMethods.map((m) => (
                        <div key={m.payment_method} className="flex items-center justify-between text-sm">
                          <span className="capitalize">{m.payment_method}</span>
                          <span className="font-medium text-red-600">
                            {formatCurrency(Number(m.expense), currency)}
                          </span>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      {/* Recent activity: Transactions + Advances + Daily Cash */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <Card className="lg:col-span-1">
          <CardHeader>
            <CardTitle className="flex items-center justify-between text-base">
              Recent Transactions
              <Link
                to={`/dashboard/companies/${companyId}/transactions`}
                className="text-[13px] font-medium text-primary hover:underline"
              >
                View all
              </Link>
            </CardTitle>
          </CardHeader>
          <CardContent>
            {transactions.length === 0 ? (
              <p className="py-6 text-center text-sm text-muted-foreground">No transactions yet</p>
            ) : (
              <div className="divide-y">
                {transactions.map((t) => (
                  <div key={t.id} className="flex items-center justify-between py-2.5">
                    <div className="min-w-0">
                      <p className="text-sm font-medium truncate">{t.particulars}</p>
                      <p className="text-xs text-muted-foreground">
                        {formatDate(t.date)}
                        {categoryName(t.category) && ` · ${categoryName(t.category)}`}
                      </p>
                    </div>
                    <div className="flex items-center gap-2 shrink-0">
                      <span className="sr-only">{t.type}</span>
                      <span
                        className={`text-sm font-semibold ${
                          t.type === 'income' ? 'text-emerald-600' : ''
                        }`}
                      >
                        {t.type === 'income' ? '+' : '−'}
                        {formatCurrency(Number(t.amount), currency)}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </CardContent>
        </Card>

        {show('advances') && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center justify-between text-base">
              <span className="flex items-center gap-2">
                <HandCoins className={`h-4 w-4 ${outstandingAdvances > 0 ? 'text-amber-500' : ''}`} />
                Advances Outstanding
              </span>
              <Link
                to={`/dashboard/companies/${companyId}/advances`}
                className="text-[13px] font-medium text-primary hover:underline"
              >
                View all
              </Link>
            </CardTitle>
          </CardHeader>
          <CardContent>
            {advances.length === 0 ? (
              <p className="py-6 text-center text-sm text-muted-foreground">
                No advance payments yet
              </p>
            ) : (() => {
              const byStaff = new Map<string, { name: string; given: number; recovered: number; remaining: number; count: number }>();
              for (const a of advances) {
                const key = String((a as any).staff_id ?? a.staff_name ?? '?');
                const slot = byStaff.get(key) ?? {
                  name: a.staff_name ?? 'Unknown',
                  given: 0,
                  recovered: 0,
                  remaining: 0,
                  count: 0,
                };
                slot.given += Number(a.amount ?? 0);
                slot.recovered += Number((a as any).recovered ?? 0);
                slot.remaining += Number((a as any).remaining ?? 0);
                slot.count += 1;
                byStaff.set(key, slot);
              }
              const rows = Array.from(byStaff.values())
                .filter((r) => r.remaining > 0)
                .sort((a, b) => b.remaining - a.remaining)
                .slice(0, 6);
              if (rows.length === 0) {
                return (
                  <p className="py-6 text-center text-sm text-emerald-700">
                    All advances fully recovered
                  </p>
                );
              }
              return (
                <div className="divide-y">
                  {rows.map((r) => (
                    <div key={r.name} className="py-2.5">
                      <div className="flex items-center justify-between">
                        <p className="text-sm font-medium truncate">{r.name}</p>
                        <span className="text-sm font-semibold text-amber-700">
                          {formatCurrency(r.remaining, currency)}
                        </span>
                      </div>
                      <p className="text-xs text-muted-foreground">
                        {r.count} advance{r.count === 1 ? '' : 's'} · given{' '}
                        {formatCurrency(r.given, currency)} · recovered{' '}
                        {formatCurrency(r.recovered, currency)}
                      </p>
                    </div>
                  ))}
                </div>
              );
            })()}
          </CardContent>
        </Card>
        )}

        {show('daily_cash') && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center justify-between text-base">
              <span className="flex items-center gap-2">
                <Coins className="h-4 w-4" /> Recent Daily Cash
              </span>
              <Link
                to={`/dashboard/companies/${companyId}/daily-cash`}
                className="text-[13px] font-medium text-primary hover:underline"
              >
                View all
              </Link>
            </CardTitle>
          </CardHeader>
          <CardContent>
            {dailyCash.length === 0 ? (
              <p className="py-6 text-center text-sm text-muted-foreground">
                No daily cash entries yet
              </p>
            ) : (
              <div className="divide-y">
                {dailyCash.slice(0, 5).map((d) => (
                  <div key={d.id} className="flex items-center justify-between py-2.5">
                    <div className="min-w-0">
                      <p className="text-sm font-medium truncate">
                        {d.staff_name ?? 'General'}
                      </p>
                      <p className="text-xs text-muted-foreground">
                        {formatDate(d.date)}
                        {d.category && ` · ${d.category}`}
                      </p>
                    </div>
                    <span className="text-sm font-semibold">
                      {formatCurrency(Number(d.amount), currency)}
                    </span>
                  </div>
                ))}
              </div>
            )}
          </CardContent>
        </Card>
        )}
      </div>
    </div>
  );
}
