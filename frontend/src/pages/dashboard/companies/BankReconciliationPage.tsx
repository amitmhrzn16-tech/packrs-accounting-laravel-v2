import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Landmark,
  Upload,
  Loader2,
  CheckCircle2,
  CircleDashed,
  FileUp,
  Plus,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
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
} from '@/components/ui/dialog';

interface BankAccount {
  id: string | number;
  bank_name?: string;
  account_name?: string;
  account_number?: string;
}

interface BankTransaction {
  id: number | string;
  date: string;
  description?: string;
  debit: number;
  credit: number;
  balance: number;
  is_matched: boolean;
}

export default function BankReconciliationPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canView = can('bank_recon', 'view');
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [transactions, setTransactions] = useState<BankTransaction[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [filters, setFilters] = useState({
    bank_account_id: 'all',
    is_matched: 'all',
    start_date: '',
    end_date: '',
    payment_method: 'all',
  });

  const [file, setFile] = useState<File | null>(null);
  const [uploadAccountId, setUploadAccountId] = useState('');
  const [uploading, setUploading] = useState(false);
  const [dragOver, setDragOver] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [bankModalOpen, setBankModalOpen] = useState(false);
  const [bankSaving, setBankSaving] = useState(false);
  const [bankForm, setBankForm] = useState({
    account_name: '',
    bank_name: '',
    account_number: '',
    branch: '',
    account_type: 'savings',
    opening_balance: '0',
  });

  useEffect(() => {
    if (featuresLoading) return;
    if (!canView) {
      setIsLoading(false);
      return;
    }
    loadAccounts();
  }, [companyId, featuresLoading, canView]);

  useEffect(() => {
    setPage(1);
  }, [filters, perPage]);

  const pageRows = useMemo(
    () => transactions.slice((page - 1) * perPage, page * perPage),
    [transactions, page, perPage],
  );

  useEffect(() => {
    if (featuresLoading) return;
    if (!canView) return;
    loadTransactions();
  }, [companyId, filters, featuresLoading, canView]);

  async function loadAccounts() {
    try {
      setAccounts(await fetchAllPages<any>(`/companies/${companyId}/bank-accounts`));
    } catch {
      // optional
    }
  }

  async function loadTransactions() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (filters.bank_account_id !== 'all') params.bank_account_id = filters.bank_account_id;
      if (filters.is_matched !== 'all') params.is_matched = filters.is_matched;
      if (filters.start_date) params.start_date = filters.start_date;
      if (filters.end_date) params.end_date = filters.end_date;
      setTransactions(await fetchAllPages<any>(`/companies/${companyId}/bank-reconciliation`, params));
    } catch {
      toast.error('Failed to load bank transactions');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleUpload() {
    if (!file) {
      toast.error('Please choose a CSV or Excel file');
      return;
    }
    if (!uploadAccountId) {
      toast.error('Please select a bank account');
      return;
    }
    try {
      setUploading(true);
      const formData = new FormData();
      formData.append('file', file);
      formData.append('bank_account_id', uploadAccountId);
      const res = await api.post(
        `/companies/${companyId}/bank-reconciliation/import`,
        formData,
        { headers: { 'Content-Type': 'multipart/form-data' } }
      );
      const count = res.data?.transaction_count ?? 0;
      toast.success(`Imported ${count} transactions`);
      setFile(null);
      setUploadAccountId('');
      await loadTransactions();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Import failed');
    } finally {
      setUploading(false);
    }
  }

  function openCreateBank() {
    setBankForm({
      account_name: '',
      bank_name: '',
      account_number: '',
      branch: '',
      account_type: 'savings',
      opening_balance: '0',
    });
    setBankModalOpen(true);
  }

  async function handleCreateBank(e: React.FormEvent) {
    e.preventDefault();
    if (!bankForm.account_name || !bankForm.bank_name || !bankForm.account_number) {
      toast.error('Account name, bank name, and account number are required');
      return;
    }
    try {
      setBankSaving(true);
      const payload = {
        account_name: bankForm.account_name,
        bank_name: bankForm.bank_name,
        account_number: bankForm.account_number,
        branch: bankForm.branch || null,
        account_type: bankForm.account_type,
        opening_balance: parseFloat(bankForm.opening_balance) || 0,
      };
      const res = await api.post(`/companies/${companyId}/bank-accounts`, payload);
      const created: BankAccount = res.data?.data ?? res.data;
      setAccounts((prev) => [created, ...prev]);
      setUploadAccountId(String(created.id));
      toast.success('Bank account created');
      setBankModalOpen(false);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to create bank account');
    } finally {
      setBankSaving(false);
    }
  }

  function onDrop(e: React.DragEvent<HTMLDivElement>) {
    e.preventDefault();
    setDragOver(false);
    const f = e.dataTransfer.files?.[0];
    if (f) setFile(f);
  }

  const matched = transactions.filter((t) => t.is_matched).length;
  const unmatched = transactions.length - matched;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Bank Reconciliation</h1>
        <p className="text-sm text-muted-foreground">
          Import and reconcile your bank statements
        </p>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard title="Total Entries" value={String(transactions.length)} icon={<Landmark className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Matched" value={String(matched)} icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Unmatched" value={String(unmatched)} icon={<CircleDashed className="h-4 w-4 text-orange-500" />} />
      </div>

      <Tabs defaultValue="import">
        <TabsList>
          <TabsTrigger value="import">Import Statement</TabsTrigger>
          <TabsTrigger value="reconciliation">Reconciliation</TabsTrigger>
        </TabsList>

        <TabsContent value="import">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Step 1: Upload Bank Statement</CardTitle>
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
                  onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                  className="mt-4 max-w-sm"
                />
                {file && (
                  <p className="mt-3 text-sm text-emerald-600">
                    Selected: <strong>{file.name}</strong>
                  </p>
                )}
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <Label>Bank Account</Label>
                    <button
                      type="button"
                      onClick={openCreateBank}
                      className="text-xs font-medium text-primary hover:underline"
                    >
                      + New
                    </button>
                  </div>
                  {accounts.length === 0 ? (
                    <Button
                      type="button"
                      variant="outline"
                      className="w-full justify-start"
                      onClick={openCreateBank}
                    >
                      <Plus className="mr-2 h-4 w-4" /> Add a bank account to import to
                    </Button>
                  ) : (
                    <Select value={uploadAccountId} onValueChange={setUploadAccountId}>
                      <SelectTrigger>
                        <SelectValue placeholder="Select bank account" />
                      </SelectTrigger>
                      <SelectContent>
                        {accounts.map((a) => (
                          <SelectItem key={String(a.id)} value={String(a.id)}>
                            {a.bank_name || a.account_name || a.account_number || `Account ${a.id}`}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  )}
                </div>
                <div className="flex items-end">
                  <Button onClick={handleUpload} disabled={!file || !uploadAccountId || uploading} className="w-full">
                    {uploading ? (
                      <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                    ) : (
                      <Upload className="mr-2 h-4 w-4" />
                    )}
                    {uploading ? 'Importing...' : 'Import Statement'}
                  </Button>
                </div>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="reconciliation">
          <Card>
            <CardContent className="pt-6">
              <div className="mb-4 space-y-2">
                <Label>Payment Method</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={filters.payment_method}
                  onChange={(v) => setFilters({ ...filters, payment_method: v })}
                  includeAll
                  className="max-w-xs"
                />
                <p className="text-xs text-muted-foreground">
                  Filter which payment method transactions to include in reconciliation
                </p>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-4 gap-3 pb-4">
                <div className="space-y-2">
                  <Label>Bank Account</Label>
                  <Select
                    value={filters.bank_account_id}
                    onValueChange={(v) => setFilters({ ...filters, bank_account_id: v })}
                  >
                    <SelectTrigger><SelectValue /></SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all">All accounts</SelectItem>
                      {accounts.map((a) => (
                        <SelectItem key={String(a.id)} value={String(a.id)}>
                          {a.bank_name || a.account_name || a.account_number || `Account ${a.id}`}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label>Match Status</Label>
                  <Select
                    value={filters.is_matched}
                    onValueChange={(v) => setFilters({ ...filters, is_matched: v })}
                  >
                    <SelectTrigger><SelectValue /></SelectTrigger>
                    <SelectContent>
                      <SelectItem value="all">All</SelectItem>
                      <SelectItem value="true">Matched only</SelectItem>
                      <SelectItem value="false">Unmatched only</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label>Start Date</Label>
                  <Input
                    type="date"
                    value={filters.start_date}
                    onChange={(e) => setFilters({ ...filters, start_date: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>End Date</Label>
                  <Input
                    type="date"
                    value={filters.end_date}
                    onChange={(e) => setFilters({ ...filters, end_date: e.target.value })}
                  />
                </div>
              </div>

              {isLoading ? (
                <div className="space-y-2">
                  {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
                </div>
              ) : transactions.length === 0 ? (
                <div className="flex flex-col items-center py-10 text-center">
                  <Landmark className="h-10 w-10 text-muted-foreground/40 mb-2" />
                  <p className="text-sm text-muted-foreground">No bank transactions yet</p>
                  <p className="text-xs text-muted-foreground mt-1">
                    Import a bank statement in the Import tab to get started
                  </p>
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                        <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Description</th>
                        <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Debit</th>
                        <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Credit</th>
                        <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Balance</th>
                        <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Match</th>
                      </tr>
                    </thead>
                    <tbody>
                      {pageRows.map((t) => (
                        <tr key={String(t.id)} className="border-b last:border-0 hover:bg-muted/40">
                          <td className="py-3 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                          <td className="py-3 px-3">{t.description || '—'}</td>
                          <td className="py-3 px-3 text-right text-red-600">
                            {Number(t.debit) ? formatCurrency(Number(t.debit)) : '—'}
                          </td>
                          <td className="py-3 px-3 text-right text-emerald-600">
                            {Number(t.credit) ? formatCurrency(Number(t.credit)) : '—'}
                          </td>
                          <td className="py-3 px-3 text-right font-medium">{formatCurrency(Number(t.balance))}</td>
                          <td className="py-3 px-3">
                            {t.is_matched ? (
                              <Badge variant="default">
                                <CheckCircle2 className="mr-1 h-3 w-3" /> Matched
                              </Badge>
                            ) : (
                              <Badge variant="secondary">
                                <CircleDashed className="mr-1 h-3 w-3" /> Pending
                              </Badge>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  <Pagination
                    page={page}
                    perPage={perPage}
                    total={transactions.length}
                    onPageChange={setPage}
                    onPerPageChange={setPerPage}
                  />
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={bankModalOpen} onOpenChange={setBankModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Bank Account</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleCreateBank} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Bank Name</Label>
                <Input
                  value={bankForm.bank_name}
                  onChange={(e) => setBankForm({ ...bankForm, bank_name: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Account Name</Label>
                <Input
                  value={bankForm.account_name}
                  onChange={(e) => setBankForm({ ...bankForm, account_name: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Number</Label>
                <Input
                  value={bankForm.account_number}
                  onChange={(e) => setBankForm({ ...bankForm, account_number: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Branch (optional)</Label>
                <Input
                  value={bankForm.branch}
                  onChange={(e) => setBankForm({ ...bankForm, branch: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Account Type</Label>
                <Select
                  value={bankForm.account_type}
                  onValueChange={(v) => setBankForm({ ...bankForm, account_type: v })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="savings">Savings</SelectItem>
                    <SelectItem value="current">Current</SelectItem>
                    <SelectItem value="fixed">Fixed deposit</SelectItem>
                    <SelectItem value="other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Opening Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={bankForm.opening_balance}
                  onChange={(e) => setBankForm({ ...bankForm, opening_balance: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setBankModalOpen(false)} disabled={bankSaving}>
                Cancel
              </Button>
              <Button type="submit" disabled={bankSaving}>
                {bankSaving ? 'Saving...' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
