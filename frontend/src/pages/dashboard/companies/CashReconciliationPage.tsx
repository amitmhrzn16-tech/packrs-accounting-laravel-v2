import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Wallet,
  FileUp,
  Upload,
  Loader2,
  TrendingUp,
  TrendingDown,
  Scale,
  Plus,
  Pencil,
  Trash2,
  Coins,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { StatCard } from '@/components/dashboard/StatCard';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Reconciliation {
  id: string;
  date: string;
  physical_count: number;
  book_balance: number;
  difference: number;
  notes?: string;
}

interface Transaction {
  id: number;
  date: string;
  particulars: string;
  category?: { id: string | number; name: string } | string | null;
  amount: number;
  type: 'income' | 'expense';
  payment_method?: string;
}

function categoryName(c: Transaction['category']): string {
  if (!c) return '';
  if (typeof c === 'string') return c;
  return c.name ?? '';
}

const today = () => new Date().toISOString().split('T')[0];
const firstOfMonth = () => {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`;
};

const emptyCountForm = {
  date: today(),
  physical_count: '',
  book_balance: '',
  notes: '',
};

export default function CashReconciliationPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [recons, setRecons] = useState<Reconciliation[]>([]);
  const [cashTransactions, setCashTransactions] = useState<Transaction[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyCountForm);

  const [range, setRange] = useState({ start: firstOfMonth(), end: today() });
  const [quickCount, setQuickCount] = useState('');
  const [quickCheck, setQuickCheck] = useState<
    { diff: number; verdict: 'balanced' | 'surplus' | 'shortage' } | null
  >(null);

  const [uploadFile, setUploadFile] = useState<File | null>(null);
  const [dragOver, setDragOver] = useState(false);
  const [reconPage, setReconPage] = useState(1);
  const [reconPerPage, setReconPerPage] = useState(20);
  const [txPage, setTxPage] = useState(1);
  const [txPerPage, setTxPerPage] = useState(20);

  useEffect(() => {
    load();
  }, [companyId, range.start, range.end]);

  useEffect(() => {
    setReconPage(1);
  }, [reconPerPage]);

  useEffect(() => {
    setTxPage(1);
  }, [range.start, range.end, txPerPage]);

  const reconPageRows = useMemo(
    () => recons.slice((reconPage - 1) * reconPerPage, reconPage * reconPerPage),
    [recons, reconPage, reconPerPage],
  );
  const txPageRows = useMemo(
    () => cashTransactions.slice((txPage - 1) * txPerPage, txPage * txPerPage),
    [cashTransactions, txPage, txPerPage],
  );

  async function load() {
    try {
      setIsLoading(true);
      const [reconRows, txRows, dailyCashRows, codRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/cash-reconciliations`),
        fetchAllPages<any>(`/companies/${companyId}/transactions`, {
          payment_method: 'cash',
          start_date: range.start,
          end_date: range.end,
        }),
        // Daily cash entries are COD collection, not income transactions —
        // we pull them separately and surface their cash legs here so the
        // cash balance reflects what riders/staff have handed in.
        fetchAllPages<any>(`/companies/${companyId}/daily-cash`).catch(() => [] as any[]),
        // COD cashouts created before the Transaction-creation patch
        // landed have no transaction row. Pull /cod-cashouts directly so
        // historical entries still flow into cash reconciliation.
        fetchAllPages<any>(`/companies/${companyId}/cod-cashouts`).catch(() => [] as any[]),
      ]);

      // Drop transaction rows sourced from cod_cashouts so we don't
      // double-count them with the /cod-cashouts merge below.
      const filteredTxRows = (txRows ?? []).filter((t: any) => t.source !== 'cod_cashout');

      const dailyCashAsTx = (dailyCashRows ?? []).flatMap((dc: any) => {
        // dc.date can come back as full ISO ("2026-04-20T00:00:00.000Z")
        // — compare only the YYYY-MM-DD portion so same-day entries pass.
        const day = String(dc.date ?? '').slice(0, 10);
        const inRange =
          (!range.start || day >= range.start) &&
          (!range.end || day <= range.end);
        if (!inRange) return [];
        const lines: any[] = Array.isArray(dc.lines) && dc.lines.length > 0
          ? dc.lines
          : [{ payment_method: dc.payment_method, amount: dc.amount, description: dc.description }];
        return lines
          .filter((l) => (l.payment_method ?? '').toLowerCase() === 'cash' && Number(l.amount ?? 0) > 0)
          .map((l, idx) => ({
            id: `dc:${dc.id}:${idx}`,
            date: dc.date,
            particulars: `COD collection${(dc.staff_name || dc.staff?.name) ? ` — ${dc.staff_name || dc.staff.name}` : ''}${l.description ? ` (${l.description})` : ''}`,
            category: 'COD collection',
            amount: Number(l.amount ?? 0),
            type: 'income' as const,
            payment_method: 'cash',
            __source: 'daily_cash',
          }));
      });

      const codAsTx = (codRows ?? []).flatMap((c: any) => {
        const day = String(c.date ?? '').slice(0, 10);
        const inRange =
          (!range.start || day >= range.start) &&
          (!range.end || day <= range.end);
        const method = String(c.payment_method ?? '').toLowerCase();
        if (!inRange || method !== 'cash' || Number(c.cashout_amount ?? 0) <= 0) return [];
        return [{
          id: `cod:${c.id}`,
          date: c.date,
          particulars: `COD cashout — ${c.vendor_name ?? ''}`,
          category: 'COD cashout',
          amount: Number(c.cashout_amount ?? 0),
          type: 'expense' as const,
          payment_method: 'cash',
          __source: 'cod_cashout',
        }];
      });

      setRecons(reconRows);
      setCashTransactions([...filteredTxRows, ...dailyCashAsTx, ...codAsTx]);
    } catch {
      toast.error('Failed to load cash reconciliation data');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyCountForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(r: Reconciliation) {
    setEditingId(r.id);
    setForm({
      date: r.date?.split('T')[0] ?? today(),
      physical_count: String(r.physical_count),
      book_balance: String(r.book_balance),
      notes: r.notes || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.physical_count || !form.book_balance) {
      toast.error('Physical count and book balance are required');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        date: form.date,
        physical_count: parseFloat(form.physical_count),
        book_balance: parseFloat(form.book_balance),
        notes: form.notes || null,
      };
      if (editingId) {
        await api.put(`/companies/${companyId}/cash-reconciliations/${editingId}`, payload);
        toast.success('Reconciliation updated');
      } else {
        await api.post(`/companies/${companyId}/cash-reconciliations`, payload);
        toast.success('Reconciliation created');
      }
      setModalOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this reconciliation?')) return;
    try {
      await api.delete(`/companies/${companyId}/cash-reconciliations/${id}`);
      toast.success('Deleted');
      await load();
    } catch {
      toast.error('Failed to delete');
    }
  }

  function handleQuickCheck() {
    const val = parseFloat(quickCount);
    if (Number.isNaN(val)) {
      toast.error('Enter a valid number');
      return;
    }
    const diff = val - systemBalance;
    const verdict = diff === 0 ? 'balanced' : diff > 0 ? 'surplus' : 'shortage';
    setQuickCheck({ diff, verdict });
  }

  function onDrop(e: React.DragEvent<HTMLDivElement>) {
    e.preventDefault();
    setDragOver(false);
    const f = e.dataTransfer.files?.[0];
    if (f) setUploadFile(f);
  }

  const cashIncome = cashTransactions
    .filter((t) => t.type === 'income')
    .reduce((s, t) => s + Number(t.amount), 0);
  // COD cashouts reduce cash but they are NOT expenses — they're
  // settlements paying back held cash to vendors. Track them separately
  // so the Cash Expenses stat reflects only real spend.
  const codSettlements = cashTransactions
    .filter((t) => t.type === 'expense' && (t as any).__source === 'cod_cashout')
    .reduce((s, t) => s + Number(t.amount), 0);
  const cashExpense = cashTransactions
    .filter((t) => t.type === 'expense' && (t as any).__source !== 'cod_cashout')
    .reduce((s, t) => s + Number(t.amount), 0);
  const systemBalance = cashIncome - cashExpense - codSettlements;
  const incomeCount = cashTransactions.filter((t) => t.type === 'income').length;
  const expenseCount = cashTransactions.filter((t) => t.type === 'expense').length;

  const monthly = useMemo(() => {
    const map = new Map<string, { inflow: number; outflow: number }>();
    for (const t of cashTransactions) {
      const month = (t.date ?? '').slice(0, 7);
      if (!month) continue;
      const cur = map.get(month) ?? { inflow: 0, outflow: 0 };
      if (t.type === 'income') cur.inflow += Number(t.amount);
      else cur.outflow += Number(t.amount);
      map.set(month, cur);
    }
    return Array.from(map.entries())
      .map(([month, v]) => ({ month, ...v, net: v.inflow - v.outflow }))
      .sort((a, b) => a.month.localeCompare(b.month));
  }, [cashTransactions]);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold">
            <Wallet className="h-6 w-6 text-orange-500" />
            Cash Reconciliation
          </h1>
          <p className="text-sm text-muted-foreground">
            Compare physical cash with system records
          </p>
        </div>
        <Button onClick={openCreate}>
          <Plus className="mr-2 h-4 w-4" /> New Reconciliation
        </Button>
      </div>

      <Tabs defaultValue="overview">
        <TabsList>
          <TabsTrigger value="overview">Overview</TabsTrigger>
          <TabsTrigger value="import">Import Statement</TabsTrigger>
          <TabsTrigger value="count">Cash Count</TabsTrigger>
          <TabsTrigger value="transactions">Cash Transactions</TabsTrigger>
          <TabsTrigger value="monthly">Monthly Summary</TabsTrigger>
        </TabsList>

        {/* Overview */}
        <TabsContent value="overview" className="space-y-4">
          <Card>
            <CardContent className="pt-6">
              <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div className="space-y-2">
                  <Label>From</Label>
                  <Input type="date" value={range.start} onChange={(e) => setRange({ ...range, start: e.target.value })} />
                </div>
                <div className="space-y-2">
                  <Label>To</Label>
                  <Input type="date" value={range.end} onChange={(e) => setRange({ ...range, end: e.target.value })} />
                </div>
                <div className="flex items-end">
                  <Button variant="outline" onClick={load} className="w-full">Apply</Button>
                </div>
              </div>
            </CardContent>
          </Card>

          <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
            <StatCard
              title="System Cash Balance"
              value={formatCurrency(systemBalance)}
              icon={<Scale className={`h-4 w-4 ${systemBalance >= 0 ? 'text-blue-500' : 'text-red-500'}`} />}
            />
            <StatCard
              title="Cash Income"
              value={formatCurrency(cashIncome)}
              subtitle={`${incomeCount} entries`}
              icon={<TrendingUp className="h-4 w-4 text-emerald-500" />}
            />
            <StatCard
              title="Cash Expenses"
              value={formatCurrency(cashExpense)}
              subtitle={`${expenseCount} entries`}
              icon={<TrendingDown className="h-4 w-4 text-red-500" />}
            />
            <StatCard
              title="Total Cash Txns"
              value={String(cashTransactions.length)}
              icon={<Coins className="h-4 w-4 text-orange-500" />}
            />
          </div>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">Quick Cash Count</CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
              <p className="text-sm text-muted-foreground">
                Enter your physical cash on hand to check against the system balance.
              </p>
              <div className="flex gap-2 items-end max-w-md">
                <div className="flex-1 space-y-2">
                  <Label>Physical Cash Amount</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={quickCount}
                    onChange={(e) => setQuickCount(e.target.value)}
                  />
                </div>
                <Button onClick={handleQuickCheck}>Check Balance</Button>
              </div>
              {quickCheck && (
                <div
                  className={`rounded-md border px-3 py-2 text-sm ${
                    quickCheck.verdict === 'balanced'
                      ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                      : quickCheck.verdict === 'surplus'
                      ? 'border-blue-200 bg-blue-50 text-blue-800'
                      : 'border-red-200 bg-red-50 text-red-800'
                  }`}
                >
                  {quickCheck.verdict === 'balanced' && <>Balanced — your physical count matches the system.</>}
                  {quickCheck.verdict === 'surplus' && (
                    <>
                      Surplus of <strong>{formatCurrency(quickCheck.diff)}</strong> — physical count is higher.
                    </>
                  )}
                  {quickCheck.verdict === 'shortage' && (
                    <>
                      Shortage of <strong>{formatCurrency(Math.abs(quickCheck.diff))}</strong> — physical count is lower.
                    </>
                  )}
                </div>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">Recent Cash Transactions</CardTitle>
            </CardHeader>
            <CardContent>
              {cashTransactions.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">No cash transactions in range</p>
              ) : (
                <>
                  <div className="overflow-x-auto hidden sm:block">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                        </tr>
                      </thead>
                      <tbody>
                        {cashTransactions.slice(0, 25).map((t) => (
                          <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="py-3 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                            <td className="py-3 px-3 font-medium">{t.particulars}</td>
                            <td className="py-3 px-3 text-muted-foreground">{categoryName(t.category)}</td>
                            <td className="py-3 px-3">
                              <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                            </td>
                            <td
                              className={`py-3 px-3 text-right font-semibold ${
                                t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                              }`}
                            >
                              {formatCurrency(Number(t.amount))}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="space-y-3 sm:hidden">
                    {cashTransactions.slice(0, 25).map((t) => (
                      <div key={t.id} className="rounded-lg border bg-card p-3">
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0">
                            <p className="break-words font-medium">{t.particulars}</p>
                            <p className="text-xs text-muted-foreground">{formatDate(t.date)}</p>
                          </div>
                          <p
                            className={`shrink-0 text-right font-semibold tabular-nums ${
                              t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                            }`}
                          >
                            {formatCurrency(Number(t.amount))}
                          </p>
                        </div>
                        <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                          {categoryName(t.category) && <span>Category: {categoryName(t.category)}</span>}
                          <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                        </div>
                      </div>
                    ))}
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* Import Statement */}
        <TabsContent value="import">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Upload Cash Statement</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div
                onDragOver={(e) => {
                  e.preventDefault();
                  setDragOver(true);
                }}
                onDragLeave={() => setDragOver(false)}
                onDrop={onDrop}
                className={`flex flex-col items-center justify-center rounded-lg border-2 border-dashed p-10 transition-colors ${
                  dragOver ? 'border-primary bg-primary/5' : 'border-border bg-muted/20'
                }`}
              >
                <FileUp className="h-10 w-10 text-muted-foreground mb-3" />
                <p className="text-sm font-medium">Drop your file here or click to browse</p>
                <p className="mt-1 text-xs text-muted-foreground">
                  Supported formats: .xlsx, .xls, .csv, .pdf
                </p>
                <Input
                  type="file"
                  accept=".csv,.xlsx,.xls,.pdf"
                  onChange={(e) => setUploadFile(e.target.files?.[0] ?? null)}
                  className="mt-4 max-w-sm"
                />
                {uploadFile && (
                  <p className="mt-3 text-sm text-emerald-600">
                    Selected: <strong>{uploadFile.name}</strong>
                  </p>
                )}
                <Button className="mt-4" disabled>
                  <Upload className="mr-2 h-4 w-4" /> Import (backend endpoint coming)
                </Button>
              </div>
              <Card className="bg-muted/30">
                <CardHeader>
                  <CardTitle className="text-sm">How it works</CardTitle>
                </CardHeader>
                <CardContent>
                  <ol className="list-decimal list-inside space-y-1 text-sm text-muted-foreground">
                    <li>Upload your bank / cash statement as CSV, Excel, or PDF.</li>
                    <li>Map the columns — Date, Description, Amount, Balance.</li>
                    <li>Review parsed rows and confirm the import.</li>
                    <li>Cross-check imported rows against system cash transactions.</li>
                  </ol>
                </CardContent>
              </Card>
            </CardContent>
          </Card>
        </TabsContent>

        {/* Cash Count */}
        <TabsContent value="count">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Physical Cash Count</CardTitle>
            </CardHeader>
            <CardContent>
              {isLoading ? (
                <div className="space-y-2">
                  {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
                </div>
              ) : recons.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">No reconciliations yet</p>
              ) : (
                <>
                  <div className="overflow-x-auto hidden sm:block">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Physical</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Book</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Difference</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                        </tr>
                      </thead>
                      <tbody>
                        {reconPageRows.map((r) => {
                          const d = Number(r.difference);
                          return (
                            <tr key={r.id} className="border-b last:border-0 hover:bg-muted/40">
                              <td className="py-3 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                              <td className="py-3 px-3 text-right">{formatCurrency(Number(r.physical_count))}</td>
                              <td className="py-3 px-3 text-right">{formatCurrency(Number(r.book_balance))}</td>
                              <td
                                className={`py-3 px-3 text-right font-semibold ${
                                  d === 0 ? 'text-muted-foreground' : d > 0 ? 'text-emerald-600' : 'text-red-600'
                                }`}
                              >
                                {d > 0 ? '+' : ''}{formatCurrency(d)}
                              </td>
                              <td className="py-3 px-3">
                                {d === 0 ? (
                                  <Badge variant="default">Balanced</Badge>
                                ) : d > 0 ? (
                                  <Badge variant="secondary">Surplus</Badge>
                                ) : (
                                  <Badge variant="destructive">Shortage</Badge>
                                )}
                              </td>
                              <td className="py-3 px-3 text-right">
                                <div className="flex justify-end gap-1">
                                  <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(r)}>
                                    <Pencil className="h-3.5 w-3.5" />
                                  </Button>
                                  <Button aria-label="Delete"
                                    size="sm"
                                    variant="ghost"
                                    className="text-red-600 hover:text-red-700"
                                    onClick={() => handleDelete(r.id)}
                                  >
                                    <Trash2 className="h-3.5 w-3.5" />
                                  </Button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                  <div className="space-y-3 sm:hidden">
                    {reconPageRows.map((r) => {
                      const d = Number(r.difference);
                      return (
                        <div key={r.id} className="rounded-lg border bg-card p-3">
                          <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                              <p className="break-words font-medium">{formatDate(r.date)}</p>
                            </div>
                            <p
                              className={`shrink-0 text-right font-semibold tabular-nums ${
                                d === 0 ? 'text-muted-foreground' : d > 0 ? 'text-emerald-600' : 'text-red-600'
                              }`}
                            >
                              {d > 0 ? '+' : ''}{formatCurrency(d)}
                            </p>
                          </div>
                          <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                            <span className="tabular-nums">Physical: {formatCurrency(Number(r.physical_count))}</span>
                            <span className="tabular-nums">Book: {formatCurrency(Number(r.book_balance))}</span>
                            {d === 0 ? (
                              <Badge variant="default">Balanced</Badge>
                            ) : d > 0 ? (
                              <Badge variant="secondary">Surplus</Badge>
                            ) : (
                              <Badge variant="destructive">Shortage</Badge>
                            )}
                          </div>
                          <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                            <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(r)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button aria-label="Delete"
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(r.id)}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        </div>
                      );
                    })}
                  </div>
                  <Pagination
                    page={reconPage}
                    perPage={reconPerPage}
                    total={recons.length}
                    onPageChange={setReconPage}
                    onPerPageChange={setReconPerPage}
                  />
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* Cash Transactions */}
        <TabsContent value="transactions">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Cash Transactions</CardTitle>
            </CardHeader>
            <CardContent>
              {cashTransactions.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">No cash transactions in range</p>
              ) : (
                <>
                  <div className="overflow-x-auto hidden sm:block">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Particulars</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                        </tr>
                      </thead>
                      <tbody>
                        {txPageRows.map((t) => (
                          <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="py-3 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                            <td className="py-3 px-3 font-medium">{t.particulars}</td>
                            <td className="py-3 px-3 text-muted-foreground">{categoryName(t.category)}</td>
                            <td className="py-3 px-3">
                              <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                            </td>
                            <td
                              className={`py-3 px-3 text-right font-semibold ${
                                t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                              }`}
                            >
                              {formatCurrency(Number(t.amount))}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="space-y-3 sm:hidden">
                    {txPageRows.map((t) => (
                      <div key={t.id} className="rounded-lg border bg-card p-3">
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0">
                            <p className="break-words font-medium">{t.particulars}</p>
                            <p className="text-xs text-muted-foreground">{formatDate(t.date)}</p>
                          </div>
                          <p
                            className={`shrink-0 text-right font-semibold tabular-nums ${
                              t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                            }`}
                          >
                            {formatCurrency(Number(t.amount))}
                          </p>
                        </div>
                        <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                          {categoryName(t.category) && <span>Category: {categoryName(t.category)}</span>}
                          <Badge variant={t.type === 'income' ? 'default' : 'destructive'}>{t.type}</Badge>
                        </div>
                      </div>
                    ))}
                  </div>
                  <Pagination
                    page={txPage}
                    perPage={txPerPage}
                    total={cashTransactions.length}
                    onPageChange={setTxPage}
                    onPerPageChange={setTxPerPage}
                  />
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* Monthly Summary */}
        <TabsContent value="monthly">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Monthly Cash Summary</CardTitle>
            </CardHeader>
            <CardContent>
              {monthly.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">No data in selected range</p>
              ) : (
                <>
                  <div className="overflow-x-auto hidden sm:block">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Month</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash In</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash Out</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net</th>
                        </tr>
                      </thead>
                      <tbody>
                        {monthly.map((m) => (
                          <tr key={m.month} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="py-3 px-3 font-medium">{m.month}</td>
                            <td className="py-3 px-3 text-right text-emerald-600">{formatCurrency(m.inflow)}</td>
                            <td className="py-3 px-3 text-right text-red-600">{formatCurrency(m.outflow)}</td>
                            <td
                              className={`py-3 px-3 text-right font-semibold ${
                                m.net >= 0 ? 'text-emerald-600' : 'text-red-600'
                              }`}
                            >
                              {formatCurrency(m.net)}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                      <tfoot>
                        <tr className="border-t-2 font-bold">
                          <td className="py-3 px-3">Total</td>
                          <td className="py-3 px-3 text-right text-emerald-700">{formatCurrency(cashIncome)}</td>
                          <td className="py-3 px-3 text-right text-red-700">{formatCurrency(cashExpense)}</td>
                          <td className={`py-3 px-3 text-right ${systemBalance >= 0 ? 'text-emerald-700' : 'text-red-700'}`}>
                            {formatCurrency(systemBalance)}
                          </td>
                        </tr>
                      </tfoot>
                    </table>
                  </div>
                  <div className="space-y-3 sm:hidden">
                    {monthly.map((m) => (
                      <div key={m.month} className="rounded-lg border bg-card p-3">
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0">
                            <p className="break-words font-medium">{m.month}</p>
                          </div>
                          <p
                            className={`shrink-0 text-right font-semibold tabular-nums ${
                              m.net >= 0 ? 'text-emerald-600' : 'text-red-600'
                            }`}
                          >
                            {formatCurrency(m.net)}
                          </p>
                        </div>
                        <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                          <span className="tabular-nums">Cash In: <span className="text-emerald-600">{formatCurrency(m.inflow)}</span></span>
                          <span className="tabular-nums">Cash Out: <span className="text-red-600">{formatCurrency(m.outflow)}</span></span>
                        </div>
                      </div>
                    ))}
                    <div className="rounded-lg border bg-card p-3 font-bold">
                      <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                          <p className="break-words font-medium">Total</p>
                        </div>
                        <p className={`shrink-0 text-right tabular-nums ${systemBalance >= 0 ? 'text-emerald-700' : 'text-red-700'}`}>
                          {formatCurrency(systemBalance)}
                        </p>
                      </div>
                      <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                        <span className="tabular-nums">Cash In: <span className="text-emerald-700">{formatCurrency(cashIncome)}</span></span>
                        <span className="tabular-nums">Cash Out: <span className="text-red-700">{formatCurrency(cashExpense)}</span></span>
                      </div>
                    </div>
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Reconciliation' : 'New Reconciliation'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Count Date</Label>
              <Input
                type="date"
                value={form.date}
                onChange={(e) => setForm({ ...form, date: e.target.value })}
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Physical Cash Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.physical_count}
                  onChange={(e) => setForm({ ...form, physical_count: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Book Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  value={form.book_balance}
                  onChange={(e) => setForm({ ...form, book_balance: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Notes</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                rows={2}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Submit Cash Count'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
