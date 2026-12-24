import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  ArrowLeftRight,
  Plus,
  Pencil,
  Trash2,
  TrendingUp,
  TrendingDown,
  Wallet,
  Coins,
  CheckCircle2,
} from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import AttachmentManager from '@/components/AttachmentManager';
import EntryLogDialog from '@/components/EntryLogDialog';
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

interface Transfer {
  id: number;
  date: string;
  particulars: string;
  amount: number;
  type: 'income' | 'expense';
  payment_method?: string;
  reference_no?: string;
  status?: 'pending' | 'approved' | 'rejected';
}

interface Company {
  id: string | number;
  name: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  to_company_id: '',
  amount: '',
  date: today(),
  payment_method: 'bank',
  transfer_type: 'loan' as 'loan' | 'repayment',
  reference_no: '',
  description: '',
};

export default function IntercompanyPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [transfers, setTransfers] = useState<Transfer[]>([]);
  const [companies, setCompanies] = useState<Company[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, [companyId]);

  useEffect(() => {
    setPage(1);
  }, [perPage]);

  const pageRows = useMemo(
    () => transfers.slice((page - 1) * perPage, page * perPage),
    [transfers, page, perPage],
  );

  async function load() {
    try {
      setIsLoading(true);
      const [transferRows, companyRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/intercompany`),
        fetchAllPages<Company>('/companies'),
      ]);
      setTransfers(transferRows);
      setCompanies(companyRows.filter((c: Company) => String(c.id) !== String(companyId)));
    } catch {
      toast.error('Failed to load intercompany transfers');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setModalOpen(true);
  }

  function openEdit(t: Transfer) {
    // only amount/date/method/particulars are editable via update
    setEditingId(t.id);
    setForm({
      to_company_id: '',
      amount: String(t.amount),
      date: t.date?.split('T')[0] ?? today(),
      payment_method: t.payment_method || 'bank',
      transfer_type: t.type === 'expense' ? 'loan' : 'repayment',
      reference_no: t.reference_no || '',
      description: t.particulars || '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      if (editingId) {
        await api.put(`/companies/${companyId}/intercompany/${editingId}`, {
          amount: parseFloat(form.amount),
          date: form.date,
          payment_method: form.payment_method,
          reference_no: form.reference_no || null,
          particulars: form.description || null,
        });
        toast.success('Transfer updated');
      } else {
        if (!form.to_company_id) {
          toast.error('Please select a counterparty company');
          return;
        }
        await api.post(`/companies/${companyId}/intercompany`, {
          to_company_id: form.to_company_id,
          amount: parseFloat(form.amount),
          date: form.date,
          payment_method: form.payment_method,
          transfer_type: form.transfer_type,
          reference_no: form.reference_no || null,
          description: form.description || null,
        });
        toast.success('Transfer created');
        setPage(1);
      }
      setModalOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save transfer');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this transfer?')) return;
    try {
      await api.delete(`/companies/${companyId}/intercompany/${id}`);
      toast.success('Deleted');
      await load();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleApprove(id: number) {
    try {
      await api.put(`/companies/${companyId}/intercompany/${id}`, { status: 'approved' });
      toast.success('Approved');
      await load();
    } catch {
      toast.error('Failed to approve');
    }
  }

  const totalSent = transfers
    .filter((t) => t.type === 'expense')
    .reduce((s, t) => s + Number(t.amount), 0);
  const totalReceived = transfers
    .filter((t) => t.type === 'income')
    .reduce((s, t) => s + Number(t.amount), 0);
  const net = totalReceived - totalSent;
  const activeLoans = transfers.filter(
    (t) => t.type === 'expense' && t.status !== 'rejected'
  ).length;

  const { receivables, payables } = useMemo(() => {
    const receivables = transfers.filter((t) => t.type === 'expense'); // loans given → receivable
    const payables = transfers.filter((t) => t.type === 'income'); // money received → payable / repaid
    return { receivables, payables };
  }, [transfers]);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Intercompany Transfers</h1>
          <p className="text-sm text-muted-foreground">
            Manage money transfers between sister companies (loans and repayments)
          </p>
        </div>
        <Button onClick={openCreate} disabled={companies.length === 0}>
          <Plus className="mr-2 h-4 w-4" /> New Transfer
        </Button>
      </div>

      {companies.length === 0 && (
        <div className="rounded-md border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-800">
          Need at least one other company to create intercompany transfers.
        </div>
      )}

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Total Sent" value={formatCurrency(totalSent)} icon={<TrendingDown className="h-4 w-4 text-red-500" />} />
        <StatCard title="Total Received" value={formatCurrency(totalReceived)} icon={<TrendingUp className="h-4 w-4 text-emerald-500" />} />
        <StatCard
          title="Net Position"
          value={formatCurrency(net)}
          icon={<Wallet className={`h-4 w-4 ${net < 0 ? 'text-red-500' : 'text-blue-500'}`} />}
        />
        <StatCard title="Active Loans" value={String(activeLoans)} icon={<Coins className="h-4 w-4 text-purple-500" />} />
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ArrowLeftRight className="h-4 w-4" /> Transfers
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : transfers.length === 0 ? (
            <EmptyState title="No transfers between companies yet">A transfer you record shows here for both companies.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Description</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Amount</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Approval</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((t) => (
                    <tr key={t.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(t.date)}</td>
                      <td className="py-3 px-3 font-medium">{t.particulars}</td>
                      <td
                        className={`py-3 px-3 text-right font-semibold ${
                          t.type === 'income' ? 'text-emerald-600' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(Number(t.amount))}
                      </td>
                      <td className="py-3 px-3">
                        <Badge variant={t.type === 'income' ? 'default' : 'secondary'}>
                          {t.type === 'income' ? 'repayment' : 'loan'}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground capitalize">{t.payment_method ?? '—'}</td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            t.status === 'approved'
                              ? 'default'
                              : t.status === 'rejected'
                              ? 'destructive'
                              : 'secondary'
                          }
                        >
                          {t.status ?? 'pending'}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <div className="flex justify-end items-center gap-1">
                          <AttachmentManager entityType="intercompany" entityId={t.id} compact />
                          <EntryLogDialog module="transactions" entryId={t.id} companyId={companyId} />
                          {t.status !== 'approved' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => handleApprove(t.id)}
                              title="Approve"
                            >
                              <CheckCircle2 className="h-3.5 w-3.5" />
                            </Button>
                          )}
                          <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(t)}>
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(t.id)}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((t) => (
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
                    <span className="flex items-center gap-1">
                      Type:
                      <Badge variant={t.type === 'income' ? 'default' : 'secondary'}>
                        {t.type === 'income' ? 'repayment' : 'loan'}
                      </Badge>
                    </span>
                    <span className="capitalize">Method: {t.payment_method ?? '—'}</span>
                    <span className="flex items-center gap-1">
                      Approval:
                      <Badge
                        variant={
                          t.status === 'approved'
                            ? 'default'
                            : t.status === 'rejected'
                            ? 'destructive'
                            : 'secondary'
                        }
                      >
                        {t.status ?? 'pending'}
                      </Badge>
                    </span>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <AttachmentManager entityType="intercompany" entityId={t.id} compact />
                    <EntryLogDialog module="transactions" entryId={t.id} companyId={companyId} />
                    {t.status !== 'approved' && (
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-emerald-600"
                        onClick={() => handleApprove(t.id)}
                        title="Approve"
                      >
                        <CheckCircle2 className="h-3.5 w-3.5" />
                      </Button>
                    )}
                    <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(t)}>
                      <Pencil className="h-3.5 w-3.5" />
                    </Button>
                    <Button aria-label="Delete"
                      size="sm"
                      variant="ghost"
                      className="text-red-600 hover:text-red-700"
                      onClick={() => handleDelete(t.id)}
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </Button>
                  </div>
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={transfers.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Loan Receivables (money lent out)</CardTitle>
          </CardHeader>
          <CardContent>
            {receivables.length === 0 ? (
              <p className="py-4 text-center text-xs text-muted-foreground">No outstanding loans</p>
            ) : (
              <div className="space-y-2">
                {receivables.map((r) => (
                  <div key={r.id} className="flex items-center justify-between rounded border border-red-100 bg-red-50/30 p-2">
                    <span className="text-sm truncate">{r.particulars}</span>
                    <span className="text-sm font-semibold text-red-600">{formatCurrency(Number(r.amount))}</span>
                  </div>
                ))}
                <div className="flex items-center justify-between border-t pt-2 font-bold">
                  <span>Total</span>
                  <span className="text-red-700">{formatCurrency(totalSent)}</span>
                </div>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base">Loan Payables (money received)</CardTitle>
          </CardHeader>
          <CardContent>
            {payables.length === 0 ? (
              <p className="py-4 text-center text-xs text-muted-foreground">No payables</p>
            ) : (
              <div className="space-y-2">
                {payables.map((p) => (
                  <div key={p.id} className="flex items-center justify-between rounded border border-emerald-100 bg-emerald-50/30 p-2">
                    <span className="text-sm truncate">{p.particulars}</span>
                    <span className="text-sm font-semibold text-emerald-600">{formatCurrency(Number(p.amount))}</span>
                  </div>
                ))}
                <div className="flex items-center justify-between border-t pt-2 font-bold">
                  <span>Total</span>
                  <span className="text-emerald-700">{formatCurrency(totalReceived)}</span>
                </div>
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Transfer' : 'Create New Transfer'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            {!editingId && (
              <>
                <div className="space-y-2">
                  <Label>To Company</Label>
                  <Select
                    value={form.to_company_id}
                    onValueChange={(v) => setForm({ ...form, to_company_id: v })}
                  >
                    <SelectTrigger>
                      <SelectValue placeholder="Select company" />
                    </SelectTrigger>
                    <SelectContent>
                      {companies.map((c) => (
                        <SelectItem key={String(c.id)} value={String(c.id)}>
                          {c.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label>Transfer Type</Label>
                  <Select
                    value={form.transfer_type}
                    onValueChange={(v) => setForm({ ...form, transfer_type: v as 'loan' | 'repayment' })}
                  >
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="loan">Loan</SelectItem>
                      <SelectItem value="repayment">Repayment</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={form.amount}
                  onChange={(e) => setForm({ ...form, amount: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Transfer Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Payment Method</Label>
                <PaymentMethodSelect
                  companyId={companyId}
                  value={form.payment_method}
                  onChange={(v) => setForm({ ...form, payment_method: v })}
                />
              </div>
              <div className="space-y-2">
                <Label>Reference No</Label>
                <Input
                  value={form.reference_no}
                  onChange={(e) => setForm({ ...form, reference_no: e.target.value })}
                  placeholder="Optional"
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                rows={2}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
