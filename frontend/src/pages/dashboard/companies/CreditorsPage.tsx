import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Wallet, CheckCircle2, XCircle, Coins } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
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
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';

interface Vendor {
  id: string;
  name: string;
}

interface CreditorEntry {
  id: string;
  company_id: string;
  vendor_id: string;
  vendor?: { id: string; name: string };
  date: string;
  total_cod_amount: number;
  inside_valley_charges: number;
  outside_valley_charges: number;
  out_of_country_charges: number;
  cancellation_charges: number;
  additional_charges: number;
  additional_charges_label?: string | null;
  description?: string | null;
  status: 'outstanding' | 'collected' | 'cancelled';
  collected_date?: string | null;
  collected_amount?: number | null;
  collected_payment_method?: string | null;
  collected_description?: string | null;
  created_at: string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  vendor_id: '',
  date: today(),
  total_cod_amount: '',
  inside_valley_charges: '',
  outside_valley_charges: '',
  out_of_country_charges: '',
  cancellation_charges: '',
  additional_charges: '',
  additional_charges_label: '',
  description: '',
};

const emptyCollectForm = {
  collected_date: today(),
  collected_amount: '',
  collected_payment_method: '',
  collected_description: '',
};

/**
 * Net amount the vendor still owes us. Sum of every charge bucket
 * minus any COD amount we're holding on their behalf — that COD is
 * our obligation back to them, so when they settle their charges
 * they offset against the COD we owe. Negative result means we still
 * owe the vendor on net.
 */
function totalToCollect(e: Pick<CreditorEntry, 'inside_valley_charges' | 'outside_valley_charges' | 'out_of_country_charges' | 'cancellation_charges' | 'additional_charges' | 'total_cod_amount'>): number {
  const charges =
    Number(e.inside_valley_charges ?? 0) +
    Number(e.outside_valley_charges ?? 0) +
    Number(e.out_of_country_charges ?? 0) +
    Number(e.cancellation_charges ?? 0) +
    Number(e.additional_charges ?? 0);
  return charges - Number(e.total_cod_amount ?? 0);
}

function statusBadge(status: string) {
  if (status === 'collected') {
    return (
      <Badge className="bg-emerald-100 text-emerald-700 hover:bg-emerald-100">collected</Badge>
    );
  }
  if (status === 'cancelled') {
    return <Badge variant="destructive">cancelled</Badge>;
  }
  return <Badge variant="secondary">outstanding</Badge>;
}

export default function CreditorsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [entries, setEntries] = useState<CreditorEntry[]>([]);
  const [vendors, setVendors] = useState<Vendor[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [statusFilter, setStatusFilter] = useState<'all' | 'outstanding' | 'collected' | 'cancelled'>('all');
  const [vendorFilter, setVendorFilter] = useState<string>('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);

  const [collectOpen, setCollectOpen] = useState(false);
  const [collectingId, setCollectingId] = useState<string | null>(null);
  const [collectForm, setCollectForm] = useState(emptyCollectForm);

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    if (!companyId) return;
    await api.delete(`/companies/${companyId}/creditors/${id}`, { data: { reason } });
    toast.success('Deleted');
    await loadData();
  });

  useEffect(() => {
    if (!companyId) return;
    loadData();
  }, [companyId, statusFilter, vendorFilter]);

  async function loadData() {
    if (!companyId) return;
    try {
      setLoading(true);
      const params: Record<string, string> = { per_page: '100' };
      if (statusFilter !== 'all') params.status = statusFilter;
      if (vendorFilter !== 'all') params.vendor_id = vendorFilter;
      const [entryRows, vendorRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/creditors`, params),
        fetchAllPages<any>(`/companies/${companyId}/vendors`).catch(() => [] as any[]),
      ]);
      setEntries(Array.isArray(entryRows) ? entryRows : []);
      setVendors(Array.isArray(vendorRows) ? vendorRows.map((v: any) => ({ id: String(v.id), name: String(v.name) })) : []);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to load creditors');
    } finally {
      setLoading(false);
    }
  }

  function openNew() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(e: CreditorEntry) {
    setEditingId(e.id);
    setForm({
      vendor_id: e.vendor_id,
      date: e.date?.split('T')[0] ?? today(),
      total_cod_amount: String(e.total_cod_amount ?? ''),
      inside_valley_charges: String(e.inside_valley_charges ?? ''),
      outside_valley_charges: String(e.outside_valley_charges ?? ''),
      out_of_country_charges: String(e.out_of_country_charges ?? ''),
      cancellation_charges: String(e.cancellation_charges ?? ''),
      additional_charges: String(e.additional_charges ?? ''),
      additional_charges_label: e.additional_charges_label ?? '',
      description: e.description ?? '',
    });
    setPendingFiles([]);
    setModalOpen(true);
  }

  async function handleSave(ev: React.FormEvent) {
    ev.preventDefault();
    if (!companyId) return;
    if (!form.vendor_id) {
      toast.error('Pick a vendor');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        vendor_id: form.vendor_id,
        date: form.date,
        total_cod_amount: parseFloat(form.total_cod_amount) || 0,
        inside_valley_charges: parseFloat(form.inside_valley_charges) || 0,
        outside_valley_charges: parseFloat(form.outside_valley_charges) || 0,
        out_of_country_charges: parseFloat(form.out_of_country_charges) || 0,
        cancellation_charges: parseFloat(form.cancellation_charges) || 0,
        additional_charges: parseFloat(form.additional_charges) || 0,
        additional_charges_label: form.additional_charges_label || null,
        description: form.description || null,
      };
      const res = editingId
        ? await api.put(`/companies/${companyId}/creditors/${editingId}`, payload)
        : await api.post(`/companies/${companyId}/creditors`, payload);
      const savedId = res.data?.id ?? editingId;
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('creditor_entries', savedId, pendingFiles);
        } catch {
          toast.error('Saved but some attachments failed to upload');
        }
      }
      toast.success(editingId ? 'Updated' : 'Created');
      setModalOpen(false);
      if (!editingId) setPage(1);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  function openCollect(e: CreditorEntry) {
    setCollectingId(e.id);
    setCollectForm({
      collected_date: today(),
      collected_amount: String(totalToCollect(e)),
      collected_payment_method: '',
      collected_description: '',
    });
    setCollectOpen(true);
  }

  async function handleCollect(ev: React.FormEvent) {
    ev.preventDefault();
    if (!companyId || !collectingId) return;
    if (!collectForm.collected_payment_method) {
      toast.error('Pick a payment method');
      return;
    }
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/creditors/${collectingId}/collect`, {
        collected_date: collectForm.collected_date,
        collected_amount: parseFloat(collectForm.collected_amount) || 0,
        collected_payment_method: collectForm.collected_payment_method,
        collected_description: collectForm.collected_description || null,
      });
      toast.success('Marked collected — income recorded');
      setCollectOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to record collection');
    } finally {
      setSaving(false);
    }
  }

  async function handleCancel(id: string) {
    if (!companyId) return;
    try {
      await api.post(`/companies/${companyId}/creditors/${id}/cancel`);
      toast.success('Cancelled');
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to cancel');
    }
  }

  function handleDelete(e: CreditorEntry) {
    confirmDelete({ id: e.id, label: e.vendor?.name ?? 'creditor entry' });
  }

  const stats = useMemo(() => {
    const out = entries.filter((e) => e.status === 'outstanding');
    const col = entries.filter((e) => e.status === 'collected');
    return {
      outstandingCount: out.length,
      outstandingTotal: out.reduce((s, e) => s + totalToCollect(e), 0),
      collectedCount: col.length,
      collectedTotal: col.reduce((s, e) => s + Number(e.collected_amount ?? 0), 0),
    };
  }, [entries]);

  const pageRows = useMemo(
    () => entries.slice((page - 1) * perPage, page * perPage),
    [entries, page, perPage],
  );

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Creditors</h1>
          <p className="text-sm text-muted-foreground">
            Receivables from vendors — delivery charges and other amounts to be collected.
          </p>
        </div>
        <Button onClick={openNew}>
          <Plus className="mr-2 h-4 w-4" /> New Entry
        </Button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
        <Card>
          <CardContent className="py-4">
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
              <Wallet className="h-4 w-4" /> Outstanding
            </div>
            <p className="mt-1 text-2xl font-bold tabular-nums text-amber-600">
              {formatCurrency(stats.outstandingTotal)}
            </p>
            <p className="text-xs text-muted-foreground">{stats.outstandingCount} entries</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="py-4">
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
              <CheckCircle2 className="h-4 w-4" /> Collected
            </div>
            <p className="mt-1 text-2xl font-bold tabular-nums text-emerald-600">
              {formatCurrency(stats.collectedTotal)}
            </p>
            <p className="text-xs text-muted-foreground">{stats.collectedCount} entries</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent className="py-4">
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
              <Coins className="h-4 w-4" /> Total receivables
            </div>
            <p className="mt-1 text-2xl font-bold tabular-nums">
              {formatCurrency(stats.outstandingTotal + stats.collectedTotal)}
            </p>
            <p className="text-xs text-muted-foreground">all-time</p>
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex flex-wrap items-center justify-between gap-3 text-base">
            <span>Entries</span>
            <div className="flex gap-2">
              <Select value={statusFilter} onValueChange={(v: any) => setStatusFilter(v)}>
                <SelectTrigger className="h-10 sm:h-8 w-[160px]">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All statuses</SelectItem>
                  <SelectItem value="outstanding">Outstanding</SelectItem>
                  <SelectItem value="collected">Collected</SelectItem>
                  <SelectItem value="cancelled">Cancelled</SelectItem>
                </SelectContent>
              </Select>
              <Select value={vendorFilter} onValueChange={setVendorFilter}>
                <SelectTrigger className="h-10 sm:h-8 w-[200px]">
                  <SelectValue placeholder="Vendor" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All vendors</SelectItem>
                  {vendors.map((v) => (
                    <SelectItem key={v.id} value={v.id}>{v.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : entries.length === 0 ? (
            <EmptyState title="No creditor entries yet">Money you owe shows here once it is entered.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Vendor</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD amount</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Inside</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Outside</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Out of country</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cancel</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Other</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net to collect</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((e) => (
                    <tr key={e.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(e.date)}</td>
                      <td className="py-2 px-3 font-medium">{e.vendor?.name ?? '—'}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.total_cod_amount ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.inside_valley_charges ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.outside_valley_charges ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.out_of_country_charges ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.cancellation_charges ?? 0))}</td>
                      <td className="py-2 px-3 text-right tabular-nums">{formatCurrency(Number(e.additional_charges ?? 0))}</td>
                      <td
                        className={`py-2 px-3 text-right tabular-nums font-semibold ${
                          totalToCollect(e) < 0 ? 'text-amber-600' : ''
                        }`}
                        title={
                          Number(e.total_cod_amount ?? 0) > 0
                            ? `Charges − COD held (${formatCurrency(Number(e.total_cod_amount))})`
                            : undefined
                        }
                      >
                        {formatCurrency(totalToCollect(e))}
                      </td>
                      <td className="py-2 px-3">{statusBadge(e.status)}</td>
                      <td className="py-2 px-3">
                        <div className="flex items-center justify-end gap-1">
                          {e.status === 'outstanding' && (
                            <>
                              <Button size="sm" variant="ghost" onClick={() => openCollect(e)} title="Mark collected">
                                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                              </Button>
                              <Button size="sm" variant="ghost" onClick={() => openEdit(e)} title="Edit">
                                <Pencil className="h-4 w-4" />
                              </Button>
                              <Button size="sm" variant="ghost" onClick={() => handleCancel(e.id)} title="Cancel">
                                <XCircle className="h-4 w-4 text-amber-600" />
                              </Button>
                            </>
                          )}
                          <Button size="sm" variant="ghost" onClick={() => handleDelete(e)} title="Delete">
                            <Trash2 className="h-4 w-4 text-red-600" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((e) => (
                <div key={e.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{e.vendor?.name ?? '—'}</p>
                      <p className="text-xs text-muted-foreground">{formatDate(e.date)}</p>
                    </div>
                    <p
                      className={`shrink-0 text-right font-semibold tabular-nums ${
                        totalToCollect(e) < 0 ? 'text-amber-600' : ''
                      }`}
                      title={
                        Number(e.total_cod_amount ?? 0) > 0
                          ? `Charges − COD held (${formatCurrency(Number(e.total_cod_amount))})`
                          : undefined
                      }
                    >
                      {formatCurrency(totalToCollect(e))}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>COD amount: {formatCurrency(Number(e.total_cod_amount ?? 0))}</span>
                    <span>Inside: {formatCurrency(Number(e.inside_valley_charges ?? 0))}</span>
                    <span>Outside: {formatCurrency(Number(e.outside_valley_charges ?? 0))}</span>
                    <span>Out of country: {formatCurrency(Number(e.out_of_country_charges ?? 0))}</span>
                    <span>Cancel: {formatCurrency(Number(e.cancellation_charges ?? 0))}</span>
                    <span>Other: {formatCurrency(Number(e.additional_charges ?? 0))}</span>
                    {statusBadge(e.status)}
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    {e.status === 'outstanding' && (
                      <>
                        <Button size="sm" variant="ghost" onClick={() => openCollect(e)} title="Mark collected">
                          <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => openEdit(e)} title="Edit">
                          <Pencil className="h-4 w-4" />
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => handleCancel(e.id)} title="Cancel">
                          <XCircle className="h-4 w-4 text-amber-600" />
                        </Button>
                      </>
                    )}
                    <Button size="sm" variant="ghost" onClick={() => handleDelete(e)} title="Delete">
                      <Trash2 className="h-4 w-4 text-red-600" />
                    </Button>
                  </div>
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={entries.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      {/* Create / edit dialog */}
      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="flex max-h-[90svh] max-w-2xl flex-col gap-0 p-0">
          <DialogHeader className="border-b px-6 py-4">
            <DialogTitle>{editingId ? 'Edit Creditor Entry' : 'New Creditor Entry'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="flex flex-1 min-h-0 flex-col">
            <div className="flex-1 overflow-y-auto space-y-4 px-6 py-4">
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Vendor <span className="text-red-500">*</span></Label>
                  <Select value={form.vendor_id} onValueChange={(v) => setForm({ ...form, vendor_id: v })}>
                    <SelectTrigger><SelectValue placeholder="Select vendor" /></SelectTrigger>
                    <SelectContent>
                      {vendors.map((v) => (
                        <SelectItem key={v.id} value={v.id}>{v.name}</SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label>Date <span className="text-red-500">*</span></Label>
                  <Input
                    type="date"
                    value={form.date}
                    onChange={(e) => setForm({ ...form, date: e.target.value })}
                    required
                  />
                </div>
              </div>

              <div className="space-y-2">
                <Label>Total COD amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.total_cod_amount}
                  onChange={(e) => setForm({ ...form, total_cod_amount: e.target.value })}
                  placeholder="What we collected on the vendor's behalf (informational)"
                />
              </div>

              <div className="rounded-md border bg-muted/20 p-3 space-y-3">
                <p className="text-xs font-medium text-muted-foreground">Charges to collect from vendor</p>
                <div className="grid grid-cols-2 gap-3">
                  <div className="space-y-1">
                    <Label className="text-xs">Inside valley</Label>
                    <Input
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.inside_valley_charges}
                      onChange={(e) => setForm({ ...form, inside_valley_charges: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Outside valley</Label>
                    <Input
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.outside_valley_charges}
                      onChange={(e) => setForm({ ...form, outside_valley_charges: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Out of country</Label>
                    <Input
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.out_of_country_charges}
                      onChange={(e) => setForm({ ...form, out_of_country_charges: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Cancellation</Label>
                    <Input
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.cancellation_charges}
                      onChange={(e) => setForm({ ...form, cancellation_charges: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Additional</Label>
                    <Input
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.additional_charges}
                      onChange={(e) => setForm({ ...form, additional_charges: e.target.value })}
                    />
                  </div>
                  <div className="col-span-2 space-y-1">
                    <Label className="text-xs">Additional label (e.g. "Returned parcels")</Label>
                    <Input
                      value={form.additional_charges_label}
                      onChange={(e) => setForm({ ...form, additional_charges_label: e.target.value })}
                      placeholder="Optional"
                    />
                  </div>
                </div>
                {(() => {
                  const charges =
                    (parseFloat(form.inside_valley_charges) || 0) +
                    (parseFloat(form.outside_valley_charges) || 0) +
                    (parseFloat(form.out_of_country_charges) || 0) +
                    (parseFloat(form.cancellation_charges) || 0) +
                    (parseFloat(form.additional_charges) || 0);
                  const cod = parseFloat(form.total_cod_amount) || 0;
                  const net = charges - cod;
                  return (
                    <div className="border-t pt-2 space-y-1 text-sm">
                      <div className="flex items-center justify-between text-xs text-muted-foreground">
                        <span>Sum of charges</span>
                        <span className="tabular-nums">{formatCurrency(charges)}</span>
                      </div>
                      {cod > 0 && (
                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                          <span>Less COD held for vendor</span>
                          <span className="tabular-nums">−{formatCurrency(cod)}</span>
                        </div>
                      )}
                      <div className="flex items-center justify-between border-t pt-1 font-semibold">
                        <span className="text-muted-foreground">Net to collect</span>
                        <span className={`tabular-nums ${net < 0 ? 'text-amber-600' : ''}`}>
                          {formatCurrency(net)}
                        </span>
                      </div>
                      {net < 0 && (
                        <p className="text-[11px] text-amber-600">
                          Negative — we owe the vendor more in COD than they owe us in charges.
                        </p>
                      )}
                    </div>
                  );
                })()}
              </div>

              <div className="space-y-2">
                <Label>Description</Label>
                <Textarea
                  value={form.description}
                  onChange={(e) => setForm({ ...form, description: e.target.value })}
                  rows={2}
                />
              </div>

              <div className="space-y-2">
                <Label>Attachments</Label>
                <AttachmentsInput
                  entityType="creditor_entries"
                  entityId={editingId}
                  pendingFiles={pendingFiles}
                  onPendingChange={setPendingFiles}
                />
              </div>
            </div>
            <div className="mt-auto flex shrink-0 items-center justify-end gap-2 border-t bg-background px-6 py-3">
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

      {/* Mark collected dialog */}
      <Dialog open={collectOpen} onOpenChange={setCollectOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Mark Collected</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleCollect} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Collected date <span className="text-red-500">*</span></Label>
                <Input
                  type="date"
                  value={collectForm.collected_date}
                  onChange={(e) => setCollectForm({ ...collectForm, collected_date: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Amount <span className="text-red-500">*</span></Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={collectForm.collected_amount}
                  onChange={(e) => setCollectForm({ ...collectForm, collected_amount: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Payment method <span className="text-red-500">*</span></Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={collectForm.collected_payment_method}
                onChange={(v) => setCollectForm({ ...collectForm, collected_payment_method: v })}
              />
            </div>
            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                rows={2}
                value={collectForm.collected_description}
                onChange={(e) => setCollectForm({ ...collectForm, collected_description: e.target.value })}
                placeholder="Bank slip ref, etc."
              />
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <Button type="button" variant="outline" onClick={() => setCollectOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : 'Record Collection'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}
