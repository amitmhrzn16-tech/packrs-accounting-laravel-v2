import { useEffect, useRef, useState } from 'react';
import {
  Plus,
  Building2,
  TrendingUp,
  TrendingDown,
  Wallet,
  ArrowDownUp,
  Landmark,
  CreditCard,
  Truck,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { StatCard } from '@/components/dashboard/StatCard';
import { CompanyCard } from '@/components/dashboard/CompanyCard';
import { FiscalYearSelect } from '@/components/dashboard/FiscalYearSelect';
import { useFiscalYear } from '@/hooks/use-fiscal-year';
import { fiscalYearFor } from '@/lib/fiscalYear';
import api, { fetchAllPages } from '@/lib/api';
import { toast } from 'sonner';
import { formatCurrency } from '@/lib/utils';

interface Company {
  id: number | string;
  name: string;
  currency: string;
  pan_vat?: string | null;
  /** Module keys this company has switched on (Settings → Modules). */
  enabled_modules?: string[];
}

interface CompanyStats {
  id: number | string;
  name: string;
  currency: string;
  opening_balance: number;
  total_income: number;
  total_expense: number;
  net_balance: number;
  transaction_count: number;
}

interface PaymentMethodEntry {
  payment_method: string;
  income: number;
  expense: number;
}

interface CodSummary {
  company_id: number | string;
  company_name: string;
  total_count: number;
  total_cod_payment: number;
  total_cashout: number;
  total_charges: number;
}

export default function CompanySwitcher() {
  const { fiscalYear, isCurrent, setFiscalYear } = useFiscalYear();
  // Only the newest read's answers may be shown when the year changes twice.
  const asked = useRef(0);
  const [companies, setCompanies] = useState<Company[]>([]);
  const [enriched, setEnriched] = useState<CompanyStats[]>([]);
  const [paymentMethods, setPaymentMethods] = useState<
    Record<string | number, PaymentMethodEntry[]>
  >({});
  const [codSummaries, setCodSummaries] = useState<CodSummary[]>([]);
  const [loading, setLoading] = useState(true);
  const [dialogOpen, setDialogOpen] = useState(false);
  const [creating, setCreating] = useState(false);
  const [currencies, setCurrencies] = useState<{ id: number; code: string; name: string }[]>([]);
  const [coaTemplates, setCoaTemplates] = useState<{ key: string; label: string }[]>([]);
  const emptyNewCompany = {
    name: '',
    pan: '',
    vat_number: '',
    base_currency_id: '',
    template: 'logistics',
  };
  const [newCompany, setNewCompany] = useState(emptyNewCompany);
  // Modules pre-checked per CoA template; the user can still toggle any of them.
  const TEMPLATE_DEFAULT_MODULES: Record<string, string[]> = {
    service: ['banking', 'ar'],
    retail: ['banking', 'inventory', 'ar', 'ap'],
    clothing: ['banking', 'inventory', 'ar', 'ap'],
    manufacturing: ['banking', 'inventory', 'ap', 'payroll'],
    logistics: ['banking', 'payroll'],
    personal: ['banking'],
    blank: [],
  };
  const DEFAULT_MODULES = TEMPLATE_DEFAULT_MODULES[emptyNewCompany.template] ?? [];
  const [selectedModules, setSelectedModules] = useState<string[]>([...DEFAULT_MODULES]);

  useEffect(() => {
    fetchAll();
  }, [fiscalYear.year]);

  useEffect(() => {
    loadFormOptions();
  }, []);

  async function loadFormOptions() {
    try {
      const [curRes, tplRes] = await Promise.all([
        api.get('/currencies'),
        api.get('/coa-templates'),
      ]);
      const curList = curRes.data?.data ?? curRes.data;
      const tplList = tplRes.data?.data ?? tplRes.data;
      setCurrencies(Array.isArray(curList) ? curList : []);
      setCoaTemplates(Array.isArray(tplList) ? tplList : []);
      const nprId = (Array.isArray(curList) ? curList : []).find(
        (c: { code: string }) => c.code === 'NPR'
      )?.id;
      if (nprId) {
        setNewCompany((f) => ({ ...f, base_currency_id: String(nprId) }));
      }
    } catch {
      // options missing — dialog submit will surface the real error
    }
  }

  async function fetchAll() {
    const mine = ++asked.current;
    const range = { start_date: fiscalYear.start, end_date: fiscalYear.end };
    try {
      setLoading(true);
      const list = await fetchAllPages<Company>('/companies');
      if (mine !== asked.current) return;
      setCompanies(list);

      const stats: CompanyStats[] = [];
      const methodMap: Record<string | number, PaymentMethodEntry[]> = {};
      const codList: CodSummary[] = [];

      await Promise.all(
        list.map(async (c) => {
          try {
            const [statsRes, reportRes, codRes] = await Promise.allSettled([
              api.get(`/companies/${c.id}/stats`, { params: { fiscal_year: fiscalYear.year } }),
              api.get(`/companies/${c.id}/reports`, { params: range }),
              // COD Cashout is a toggleable module: requesting it for a company
              // that has it off is a guaranteed 404 the browser logs whether or
              // not we catch it. Skip rather than fire-and-swallow. Companies
              // from an older payload have no enabled_modules — treat that as
              // "try it", matching the previous behaviour.
              c.enabled_modules && !c.enabled_modules.includes('cod_cashout')
                ? Promise.resolve(null)
                : api.get(`/companies/${c.id}/cod-cashouts`, { params: range }).catch(() => null),
            ]);

            if (statsRes.status === 'fulfilled') {
              const s = statsRes.value.data?.data ?? statsRes.value.data;
              stats.push({
                id: c.id,
                name: c.name,
                currency: c.currency,
                opening_balance: Number(s.opening_balance ?? 0),
                total_income: Number(s.total_income ?? 0),
                total_expense: Number(s.total_expense ?? 0),
                net_balance: Number(s.net_balance ?? 0),
                transaction_count: Number(s.transaction_count ?? 0),
              });
            }
            if (reportRes.status === 'fulfilled') {
              const r = reportRes.value.data ?? {};
              methodMap[c.id] = Array.isArray(r.payment_method_breakdown)
                ? r.payment_method_breakdown
                : [];
            }
            if (codRes && codRes.status === 'fulfilled' && codRes.value) {
              const p = codRes.value.data?.data ?? codRes.value.data;
              const items = Array.isArray(p) ? p : [];
              if (items.length > 0) {
                codList.push({
                  company_id: c.id,
                  company_name: c.name,
                  total_count: items.length,
                  total_cod_payment: items.reduce(
                    (s: number, x: any) => s + Number(x.collection ?? x.total_cod_payment ?? 0),
                    0
                  ),
                  total_cashout: items.reduce(
                    (s: number, x: any) => s + Number(x.net_cashout ?? 0),
                    0
                  ),
                  total_charges: items.reduce(
                    (s: number, x: any) =>
                      s +
                      Number(x.shipping_charges ?? 0) +
                      Number(x.commission ?? 0) +
                      Number(x.processing_fee ?? 0),
                    0
                  ),
                });
              }
            }
          } catch {
            // silently drop per-company errors
          }
        })
      );

      if (mine !== asked.current) return;
      setEnriched(stats);
      setPaymentMethods(methodMap);
      setCodSummaries(codList);
    } catch {
      if (mine === asked.current) toast.error('Failed to load companies');
    } finally {
      if (mine === asked.current) setLoading(false);
    }
  }

  async function handleCreate(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    if (!newCompany.name.trim()) {
      toast.error('Company name is required');
      return;
    }
    if (!newCompany.base_currency_id) {
      toast.error('Please choose a base currency');
      return;
    }
    if (!newCompany.template) {
      toast.error('Please choose a chart-of-accounts template');
      return;
    }
    setCreating(true);
    try {
      await api.post('/companies', {
        name: newCompany.name.trim(),
        pan: newCompany.pan.trim() || null,
        vat_number: newCompany.vat_number.trim() || null,
        base_currency_id: Number(newCompany.base_currency_id),
        template: newCompany.template,
        modules: selectedModules,
      });
      toast.success('Company created successfully');
      setDialogOpen(false);
      setNewCompany((f) => ({ ...emptyNewCompany, base_currency_id: f.base_currency_id }));
      setSelectedModules([...DEFAULT_MODULES]);
      fetchAll();
    } catch (err: any) {
      const resp = err?.response?.data;
      const firstFieldError = resp?.errors
        ? (Object.values(resp.errors)[0] as string[] | undefined)?.[0]
        : null;
      toast.error(firstFieldError || resp?.message || 'Failed to create company');
    } finally {
      setCreating(false);
    }
  }

  const totals = enriched.reduce(
    (acc, c) => ({
      opening: acc.opening + c.opening_balance,
      income: acc.income + c.total_income,
      expense: acc.expense + c.total_expense,
      net: acc.net + c.net_balance,
      transactions: acc.transactions + c.transaction_count,
    }),
    { opening: 0, income: 0, expense: 0, net: 0, transactions: 0 }
  );

  const aggMethods = (type: 'income' | 'expense') => {
    const map = new Map<string, { amount: number }>();
    Object.values(paymentMethods).forEach((list) => {
      list.forEach((pm) => {
        const amt = Number((pm as any)[type] ?? 0);
        if (amt <= 0) return;
        const existing = map.get(pm.payment_method) || { amount: 0 };
        map.set(pm.payment_method, { amount: existing.amount + amt });
      });
    });
    return Array.from(map.entries())
      .map(([method, { amount }]) => ({ method, amount }))
      .sort((a, b) => b.amount - a.amount);
  };

  const incomeByChannel = aggMethods('income');
  const expenseByChannel = aggMethods('expense');

  const codTotals = codSummaries.reduce(
    (acc, c) => ({
      count: acc.count + c.total_count,
      cod: acc.cod + c.total_cod_payment,
      charges: acc.charges + c.total_charges,
      cashout: acc.cashout + c.total_cashout,
    }),
    { count: 0, cod: 0, charges: 0, cashout: 0 }
  );

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-3">
        <div className="mr-auto">
          <h1 className="text-2xl font-bold">Master Dashboard</h1>
          <p className="text-sm text-muted-foreground">All companies, FY {fiscalYear.label}</p>
        </div>
        <FiscalYearSelect
          required
          startDate={fiscalYear.start}
          endDate={fiscalYear.end}
          onSelect={(start) => setFiscalYear(fiscalYearFor(new Date(`${start}T00:00:00Z`)))}
        />
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button>
              <Plus className="mr-2 h-4 w-4" /> New Company
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Create New Company</DialogTitle>
            </DialogHeader>
            <form onSubmit={handleCreate} className="space-y-4">
              <div className="space-y-2">
                <Label htmlFor="name">Company Name</Label>
                <Input
                  id="name"
                  placeholder="e.g. Packrs Courier"
                  required
                  value={newCompany.name}
                  onChange={(e) => setNewCompany({ ...newCompany, name: e.target.value })}
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label htmlFor="pan">PAN Number</Label>
                  <Input
                    id="pan"
                    placeholder="Optional"
                    value={newCompany.pan}
                    onChange={(e) => setNewCompany({ ...newCompany, pan: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="vat_number">VAT Number</Label>
                  <Input
                    id="vat_number"
                    placeholder="Optional"
                    value={newCompany.vat_number}
                    onChange={(e) => setNewCompany({ ...newCompany, vat_number: e.target.value })}
                  />
                </div>
              </div>
              <div className="space-y-2">
                <Label>Base Currency</Label>
                <Select
                  value={newCompany.base_currency_id}
                  onValueChange={(v) => setNewCompany({ ...newCompany, base_currency_id: v })}
                >
                  <SelectTrigger>
                    <SelectValue placeholder="Choose currency" />
                  </SelectTrigger>
                  <SelectContent>
                    {currencies.map((c) => (
                      <SelectItem key={c.id} value={String(c.id)}>
                        {c.code} — {c.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Chart of Accounts Template</Label>
                <Select
                  value={newCompany.template}
                  onValueChange={(v) => {
                    setNewCompany({ ...newCompany, template: v });
                    setSelectedModules([...(TEMPLATE_DEFAULT_MODULES[v] ?? [])]);
                  }}
                >
                  <SelectTrigger>
                    <SelectValue placeholder="Choose template" />
                  </SelectTrigger>
                  <SelectContent>
                    {coaTemplates.map((t) => (
                      <SelectItem key={t.key} value={t.key}>
                        {t.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">
                  Seeds the company's default ledger accounts. Pick the closest fit — you
                  can add or rename accounts later.
                </p>
              </div>
              <div className="space-y-2">
                <Label>Modules to enable</Label>
                <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                  {[
                    { key: 'banking', label: 'Banking', hint: 'Bank accounts & reconciliation' },
                    { key: 'payroll', label: 'Payroll', hint: 'Staff, salary & daily cash' },
                    { key: 'ar', label: 'Accounts Receivable', hint: 'Customers & invoices' },
                    { key: 'ap', label: 'Accounts Payable', hint: 'Vendors & bills' },
                    { key: 'inventory', label: 'Inventory', hint: 'Items, warehouses, stock' },
                    { key: 'fixed_assets', label: 'Assets', hint: 'Fixed assets & depreciation' },
                    { key: 'rbac', label: 'RBAC', hint: 'Custom roles & permissions' },
                  ].map((m) => {
                    const checked = selectedModules.includes(m.key);
                    return (
                      <label
                        key={m.key}
                        className={`flex cursor-pointer items-start gap-2 rounded-md border p-2 text-sm transition-colors ${
                          checked ? 'border-primary bg-primary/5' : 'hover:bg-muted/40'
                        }`}
                      >
                        <input
                          type="checkbox"
                          className="mt-0.5 h-4 w-4 cursor-pointer accent-primary"
                          checked={checked}
                          onChange={(e) => {
                            setSelectedModules((prev) =>
                              e.target.checked
                                ? [...prev, m.key]
                                : prev.filter((k) => k !== m.key),
                            );
                          }}
                        />
                        <span>
                          <span className="block font-medium">{m.label}</span>
                          <span className="block text-xs text-muted-foreground">{m.hint}</span>
                        </span>
                      </label>
                    );
                  })}
                </div>
                <p className="text-xs text-muted-foreground">
                  Core modules (GL, Tax, Financial Statements) are always on. You can toggle
                  any of these later in company Settings.
                </p>
              </div>
              <Button type="submit" className="w-full" disabled={creating}>
                {creating ? 'Creating...' : 'Create Company'}
              </Button>
            </form>
          </DialogContent>
        </Dialog>
      </div>

      {/* Companies first: opening one is what this page is mostly for. */}
      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {[1, 2].map((i) => (
            <div key={i} className="h-40 rounded-lg border bg-card animate-pulse" />
          ))}
        </div>
      ) : companies.length === 0 ? (
        <Card>
          <EmptyState
            title="No companies yet"
            action={
              <Button onClick={() => setDialogOpen(true)}>
                <Plus className="mr-2 h-4 w-4" /> Create Company
              </Button>
            }
          >
            Create your first company to get started
          </EmptyState>
        </Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {(enriched.length > 0 ? enriched : companies).map((c: any) => (
            <CompanyCard
              key={c.id}
              id={c.id}
              name={c.name}
              currency={c.currency}
              totalIncome={Number(c.total_income ?? 0)}
              totalExpense={Number(c.total_expense ?? 0)}
              netBalance={Number(c.net_balance ?? 0)}
              transactionCount={Number(c.transaction_count ?? 0)}
              search={isCurrent ? '' : `?fy=${fiscalYear.year}`}
            />
          ))}
        </div>
      )}

      {/* Summary stats */}
      <div className="grid grid-cols-2 md:grid-cols-3 gap-4">
        <StatCard
          title="Opening Balance"
          value={formatCurrency(totals.opening)}
          icon={<Landmark className="h-4 w-4 text-indigo-500" />}
        />
        <StatCard
          title="Total Income"
          value={formatCurrency(totals.income)}
          icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Total Expenses"
          value={formatCurrency(totals.expense)}
          subtitle={
            codTotals.cashout > 0
              ? `Expense: ${formatCurrency(totals.expense - codTotals.cashout)} | COD Cashout: ${formatCurrency(codTotals.cashout)}`
              : undefined
          }
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
        <StatCard
          title="Net Balance"
          value={formatCurrency(totals.net)}
          icon={<Wallet className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title="Total Transactions"
          value={String(totals.transactions)}
          icon={<ArrowDownUp className="h-4 w-4 text-orange-500" />}
        />
        <StatCard
          title="Companies"
          value={String(companies.length)}
          icon={<Building2 className="h-4 w-4 text-purple-500" />}
        />
      </div>

      {/* Payment Channel Breakdown */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <CreditCard className="h-4 w-4 text-gray-400" />
              Income by Payment Channel
            </CardTitle>
          </CardHeader>
          <CardContent>
            {incomeByChannel.length === 0 ? (
              <p className="py-4 text-center text-muted-foreground">No income data</p>
            ) : (
              <div className="space-y-3">
                {incomeByChannel.map((pm) => (
                  <div key={pm.method} className="flex items-center justify-between py-2 border-b last:border-0">
                    <span className="text-sm capitalize">{pm.method}</span>
                    <span className="font-medium tabular-nums">{formatCurrency(pm.amount)}</span>
                  </div>
                ))}
                <div className="flex items-center justify-between pt-1">
                  <span className="font-semibold">Total</span>
                  <span className="font-semibold tabular-nums">{formatCurrency(totals.income)}</span>
                </div>
              </div>
            )}
            {enriched.filter((c) => c.total_income > 0).length > 0 && (
              <div className="mt-4 pt-4 border-t">
                <p className="mb-3 text-xs font-medium text-muted-foreground">
                  By company
                </p>
                <div className="space-y-3">
                  {enriched
                    .filter((c) => c.total_income > 0)
                    .sort((a, b) => b.total_income - a.total_income)
                    .map((c) => {
                      const methods = (paymentMethods[c.id] ?? []).filter(
                        (m) => Number(m.income) > 0
                      );
                      return (
                        <div
                          key={String(c.id)}
                          className="border-t pt-3 first:border-t-0 first:pt-0"
                        >
                          <div className="mb-2 flex items-center justify-between">
                            <span className="min-w-0 truncate pr-3 text-sm font-medium">
                              {c.name}
                            </span>
                            <span className="shrink-0 text-sm font-medium tabular-nums">
                              {formatCurrency(c.total_income, c.currency)}
                            </span>
                          </div>
                          {methods.length > 0 && (
                            <div className="space-y-1">
                              {methods.map((pm) => (
                                <div
                                  key={pm.payment_method}
                                  className="flex items-center justify-between text-xs"
                                >
                                  <span className="capitalize text-muted-foreground">
                                    {pm.payment_method}
                                  </span>
                                  <span className="tabular-nums text-muted-foreground">
                                    {formatCurrency(Number(pm.income), c.currency)}
                                  </span>
                                </div>
                              ))}
                            </div>
                          )}
                        </div>
                      );
                    })}
                </div>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <CreditCard className="h-4 w-4 text-gray-400" />
              Expenses by Payment Channel
            </CardTitle>
          </CardHeader>
          <CardContent>
            {expenseByChannel.length === 0 ? (
              <p className="py-4 text-center text-muted-foreground">No expense data</p>
            ) : (
              <div className="space-y-3">
                {expenseByChannel.map((pm) => (
                  <div key={pm.method} className="flex items-center justify-between py-2 border-b last:border-0">
                    <span className="text-sm capitalize">{pm.method}</span>
                    <span className="font-medium tabular-nums">{formatCurrency(pm.amount)}</span>
                  </div>
                ))}
                <div className="flex items-center justify-between pt-1">
                  <span className="font-semibold">Total</span>
                  <span className="font-semibold tabular-nums">{formatCurrency(totals.expense)}</span>
                </div>
              </div>
            )}
            {enriched.filter((c) => c.total_expense > 0).length > 0 && (
              <div className="mt-4 pt-4 border-t">
                <p className="mb-3 text-xs font-medium text-muted-foreground">
                  By company
                </p>
                <div className="space-y-3">
                  {enriched
                    .filter((c) => c.total_expense > 0)
                    .sort((a, b) => b.total_expense - a.total_expense)
                    .map((c) => {
                      const methods = (paymentMethods[c.id] ?? []).filter(
                        (m) => Number(m.expense) > 0
                      );
                      return (
                        <div
                          key={String(c.id)}
                          className="border-t pt-3 first:border-t-0 first:pt-0"
                        >
                          <div className="mb-2 flex items-center justify-between">
                            <span className="min-w-0 truncate pr-3 text-sm font-medium">
                              {c.name}
                            </span>
                            <span className="shrink-0 text-sm font-medium tabular-nums">
                              {formatCurrency(c.total_expense, c.currency)}
                            </span>
                          </div>
                          {methods.length > 0 && (
                            <div className="space-y-1">
                              {methods.map((pm) => (
                                <div
                                  key={pm.payment_method}
                                  className="flex items-center justify-between text-xs"
                                >
                                  <span className="capitalize text-muted-foreground">
                                    {pm.payment_method}
                                  </span>
                                  <span className="tabular-nums text-muted-foreground">
                                    {formatCurrency(Number(pm.expense), c.currency)}
                                  </span>
                                </div>
                              ))}
                            </div>
                          )}
                        </div>
                      );
                    })}
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      {/* COD Cashout by Company */}
      {codSummaries.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Truck className="h-4 w-4 text-gray-400" />
              COD Cashout by Company
            </CardTitle>
          </CardHeader>
          <CardContent>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Company</th>
                    <th className="py-2 px-3 text-center font-semibold text-muted-foreground">Entries</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD Payment</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Charges</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cashout</th>
                  </tr>
                </thead>
                <tbody>
                  {codSummaries
                    .sort((a, b) => b.total_cashout - a.total_cashout)
                    .map((c) => (
                      <tr key={String(c.company_id)} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-2 px-3 font-medium">{c.company_name}</td>
                        <td className="py-2 px-3 text-center">{c.total_count}</td>
                        <td className="py-2 px-3 text-right">{formatCurrency(c.total_cod_payment)}</td>
                        <td className="py-2 px-3 text-right">{formatCurrency(c.total_charges)}</td>
                        <td className="py-2 px-3 text-right font-semibold">
                          {formatCurrency(c.total_cashout)}
                        </td>
                      </tr>
                    ))}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 font-bold">
                    <td className="py-2 px-3">Total</td>
                    <td className="py-2 px-3 text-center">{codTotals.count}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(codTotals.cod)}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(codTotals.charges)}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(codTotals.cashout)}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {codSummaries
                .sort((a, b) => b.total_cashout - a.total_cashout)
                .map((c) => (
                  <div key={String(c.company_id)} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{c.company_name}</p>
                        <p className="text-xs text-muted-foreground tabular-nums">Entries: {c.total_count}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(c.total_cashout)}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground tabular-nums">
                      <span>COD Payment: {formatCurrency(c.total_cod_payment)}</span>
                      <span>Charges: {formatCurrency(c.total_charges)}</span>
                      <span>Cashout: {formatCurrency(c.total_cashout)}</span>
                    </div>
                  </div>
                ))}
              <div className="rounded-lg border bg-muted/40 p-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="break-words font-bold">Total</p>
                    <p className="text-xs text-muted-foreground tabular-nums">Entries: {codTotals.count}</p>
                  </div>
                  <p className="shrink-0 text-right font-bold tabular-nums">
                    {formatCurrency(codTotals.cashout)}
                  </p>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground tabular-nums">
                  <span>COD Payment: {formatCurrency(codTotals.cod)}</span>
                  <span>Charges: {formatCurrency(codTotals.charges)}</span>
                  <span>Cashout: {formatCurrency(codTotals.cashout)}</span>
                </div>
              </div>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
