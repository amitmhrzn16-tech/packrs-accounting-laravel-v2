import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Landmark, Upload, Loader2, CheckCircle2, CircleDashed } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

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
  match_confidence?: number;
  import_batch?: { id: number; file_name: string };
  matched_transaction?: { id: number; particulars: string };
}

export default function BankReconciliationPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [accounts, setAccounts] = useState<BankAccount[]>([]);
  const [transactions, setTransactions] = useState<BankTransaction[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [filters, setFilters] = useState({
    bank_account_id: 'all',
    is_matched: 'all',
    start_date: '',
    end_date: '',
  });

  const [uploadOpen, setUploadOpen] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [uploadAccountId, setUploadAccountId] = useState('');
  const [uploading, setUploading] = useState(false);

  useEffect(() => {
    loadAccounts();
  }, [companyId]);

  useEffect(() => {
    loadTransactions();
  }, [companyId, filters]);

  async function loadAccounts() {
    try {
      const res = await api.get(`/companies/${companyId}/bank-accounts`);
      const payload = res.data?.data ?? res.data;
      setAccounts(Array.isArray(payload) ? payload : []);
    } catch {
      // silently ignore — accounts list is optional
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

      const res = await api.get(`/companies/${companyId}/bank-reconciliation`, { params });
      const payload = res.data?.data ?? res.data;
      setTransactions(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load bank transactions');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleUpload(e: React.FormEvent) {
    e.preventDefault();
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
      const res = await api.post(`/companies/${companyId}/bank-reconciliation/import`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      const count = res.data?.transaction_count ?? 0;
      toast.success(`Imported ${count} transactions`);
      setUploadOpen(false);
      setFile(null);
      setUploadAccountId('');
      await loadTransactions();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Import failed');
    } finally {
      setUploading(false);
    }
  }

  const matched = transactions.filter((t) => t.is_matched).length;
  const unmatched = transactions.length - matched;
  const total = transactions.length;

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Bank Reconciliation</h1>
          <p className="text-sm text-muted-foreground">Import bank statements and reconcile them against your books</p>
        </div>
        <Button onClick={() => setUploadOpen(true)}>
          <Upload className="mr-2 h-4 w-4" /> Import Statement
        </Button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard title="Total Entries" value={String(total)} icon={<Landmark className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Matched" value={String(matched)} icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Unmatched" value={String(unmatched)} icon={<CircleDashed className="h-4 w-4 text-orange-500" />} />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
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
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Landmark className="h-4 w-4" /> Bank Transactions
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : transactions.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <Landmark className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No bank transactions yet</p>
              <p className="text-xs text-muted-foreground mt-1">
                Import a bank statement to get started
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
                  {transactions.map((t) => (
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
            </div>
          )}
        </CardContent>
      </Card>

      <Dialog open={uploadOpen} onOpenChange={setUploadOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Import Bank Statement</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleUpload} className="space-y-4">
            <div className="space-y-2">
              <Label>Bank Account</Label>
              <Select value={uploadAccountId} onValueChange={setUploadAccountId}>
                <SelectTrigger><SelectValue placeholder="Select account" /></SelectTrigger>
                <SelectContent>
                  {accounts.map((a) => (
                    <SelectItem key={String(a.id)} value={String(a.id)}>
                      {a.bank_name || a.account_name || a.account_number || `Account ${a.id}`}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {accounts.length === 0 && (
                <p className="text-xs text-orange-600">
                  No bank accounts found. Add one first via Banking settings.
                </p>
              )}
            </div>
            <div className="space-y-2">
              <Label>Statement File</Label>
              <Input
                type="file"
                accept=".csv,.xlsx,.xls"
                onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                disabled={uploading}
                required
              />
              <p className="text-xs text-muted-foreground">
                CSV with columns: date, description, debit, credit, balance
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setUploadOpen(false)} disabled={uploading}>
                Cancel
              </Button>
              <Button type="submit" disabled={uploading}>
                {uploading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Upload className="mr-2 h-4 w-4" />}
                {uploading ? 'Importing...' : 'Import'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
