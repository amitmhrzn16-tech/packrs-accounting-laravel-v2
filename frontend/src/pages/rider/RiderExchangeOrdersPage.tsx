import { useEffect, useState } from 'react';
import { Plus, RefreshCcw, Copy, Paperclip } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { LoadingRows } from '@/components/ui/loading-rows';

interface ExchangeOrder {
  id: string;
  code: string;
  customer_name: string;
  customer_phone: string;
  customer_address: string;
  vendor_name: string;
  notes?: string | null;
  status: 'pending' | 'verified' | 'rejected';
  review_comment?: string | null;
  verified_at?: string | null;
  photos_deleted_at?: string | null;
  created_at: string;
  attachments?: Array<{ id: number | string; original_name?: string }>;
}

interface VendorOption {
  id: string;
  name: string;
}

/** Picking this reveals a free-text field for a vendor not yet on file. */
const OTHER_VENDOR = '__other__';

const emptyForm = {
  customer_name: '',
  customer_phone: '',
  customer_address: '',
  vendor_id: '',
  vendor_name: '',
  notes: '',
};

function statusBadge(s: ExchangeOrder['status']) {
  if (s === 'verified') return <Badge variant="default">Verified</Badge>;
  if (s === 'rejected') return <Badge variant="destructive">Rejected</Badge>;
  return <Badge variant="secondary">Awaiting check</Badge>;
}

/**
 * Riders log an exchange at the doorstep: who the customer is, which vendor it
 * belongs to, and a photo of the item. The office verifies it afterwards.
 *
 * The code comes back immediately on submit and is shown prominently, because
 * the rider needs to read it to the customer before leaving — it can't wait for
 * verification.
 */
export default function RiderExchangeOrdersPage() {
  const [orders, setOrders] = useState<ExchangeOrder[]>([]);
  const [loading, setLoading] = useState(true);
  const [open, setOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [vendors, setVendors] = useState<VendorOption[]>([]);
  const [lastCode, setLastCode] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
    loadVendors();
  }, []);

  async function loadVendors() {
    try {
      const res = await api.get('/rider/vendors');
      setVendors(res.data?.data ?? []);
    } catch {
      // Not fatal — the vendor can still be typed in.
      setVendors([]);
    }
  }

  async function load() {
    try {
      setLoading(true);
      const res = await api.get('/rider/exchange-orders', { params: { per_page: 100 } });
      setOrders(res.data?.data ?? []);
    } catch {
      toast.error('Could not load your exchange entries');
    } finally {
      setLoading(false);
    }
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();

    const vendorChosen = form.vendor_id && form.vendor_id !== OTHER_VENDOR;
    if (!form.customer_name.trim() || !form.customer_phone.trim()
      || !form.customer_address.trim() || (!vendorChosen && !form.vendor_name.trim())) {
      toast.error('Customer name, phone, address and vendor are all required');
      return;
    }

    try {
      setSaving(true);
      const picked = form.vendor_id && form.vendor_id !== OTHER_VENDOR
        ? vendors.find((v) => v.id === form.vendor_id)
        : null;

      const res = await api.post('/rider/exchange-orders', {
        customer_name: form.customer_name.trim(),
        customer_phone: form.customer_phone.trim(),
        customer_address: form.customer_address.trim(),
        vendor_id: picked ? picked.id : null,
        // The server re-reads the name from the id when one was picked; this is
        // what gets stored when the rider typed a vendor instead.
        vendor_name: picked ? picked.name : form.vendor_name.trim(),
        notes: form.notes.trim() || null,
      });

      const saved = res.data ?? {};

      if (saved.id && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('exchange_orders', saved.id, pendingFiles, '/rider');
        } catch {
          // The entry itself is saved; say so rather than implying it failed.
          toast.error('Entry saved, but the photo failed to upload — add it again from the list');
        }
      }

      // Shown until dismissed: the rider has to read this to the customer.
      setLastCode(saved.code ?? null);
      setForm(emptyForm);
      setPendingFiles([]);
      setOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save the entry');
    } finally {
      setSaving(false);
    }
  }

  const pageRows = orders.slice((page - 1) * perPage, page * perPage);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="flex items-center gap-2 text-xl font-bold">
            <RefreshCcw className="h-5 w-5" /> Exchange Orders
          </h1>
          <p className="text-sm text-muted-foreground">
            Log an exchange you collected. The office checks it afterwards.
          </p>
        </div>
        <Button onClick={() => setOpen(true)}>
          <Plus className="mr-2 h-4 w-4" /> New Exchange
        </Button>
      </div>

      {lastCode && (
        <Card className="border-emerald-400 bg-emerald-50/50">
          <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6">
            <div>
              <p className="text-sm font-medium text-emerald-900">Give this code to the customer</p>
              <p className="mt-1 font-mono text-2xl font-bold tracking-wider text-emerald-900">
                {lastCode}
              </p>
            </div>
            <div className="flex gap-2">
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  navigator.clipboard?.writeText(lastCode);
                  toast.success('Code copied');
                }}
              >
                <Copy className="mr-1.5 h-4 w-4" /> Copy
              </Button>
              <Button variant="ghost" size="sm" onClick={() => setLastCode(null)}>
                Done
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader className="pb-2">
          <CardTitle className="text-base">Your entries</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <LoadingRows />
          ) : orders.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No exchange entries yet. Tap “New Exchange” after collecting one.
            </p>
          ) : (
            <>
              <div className="space-y-3">
                {pageRows.map((o) => (
                  <div key={o.id} className="rounded-lg border p-3">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="font-mono text-sm font-semibold">{o.code}</p>
                        <p className="mt-0.5 text-sm">
                          {o.customer_name} · {o.customer_phone}
                        </p>
                        <p className="text-xs text-muted-foreground">{o.customer_address}</p>
                        <p className="mt-1 text-xs text-muted-foreground">
                          Vendor: {o.vendor_name} · {formatDate(o.created_at)}
                        </p>
                      </div>
                      <div className="flex flex-col items-end gap-1">
                        {statusBadge(o.status)}
                        {(o.attachments?.length ?? 0) > 0 && (
                          <span className="flex items-center gap-1 text-xs text-muted-foreground">
                            <Paperclip className="h-3 w-3" />
                            {o.attachments!.length}
                          </span>
                        )}
                        {(o.attachments?.length ?? 0) === 0 && o.photos_deleted_at && (
                          <span className="text-xs text-muted-foreground">Photo deleted after 7 days</span>
                        )}
                      </div>
                    </div>
                    {o.notes && <p className="mt-2 text-xs text-muted-foreground">{o.notes}</p>}
                    {o.review_comment && (
                      <p className="mt-2 rounded bg-muted px-2 py-1 text-xs">
                        Office: {o.review_comment}
                      </p>
                    )}
                  </div>
                ))}
              </div>
              <Pagination
                page={page}
                perPage={perPage}
                total={orders.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
          <DialogHeader>
            <DialogTitle>New exchange</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="space-y-3">
            <div className="space-y-2">
              <Label htmlFor="exo-customer">Customer name *</Label>
              <Input
                id="exo-customer"
                value={form.customer_name}
                onChange={(e) => setForm({ ...form, customer_name: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="exo-phone">Contact number *</Label>
              <Input
                id="exo-phone"
                type="tel"
                inputMode="tel"
                value={form.customer_phone}
                onChange={(e) => setForm({ ...form, customer_phone: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="exo-address">Address *</Label>
              <Textarea
                id="exo-address"
                rows={2}
                value={form.customer_address}
                onChange={(e) => setForm({ ...form, customer_address: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Vendor *</Label>
              <Combobox
                value={form.vendor_id || (vendors.length === 0 ? OTHER_VENDOR : '')}
                onChange={(v) => setForm({ ...form, vendor_id: v, vendor_name: '' })}
                placeholder="Search vendors…"
                emptyText="No vendor found"
                options={[
                  ...vendors.map((v) => ({ value: v.id, label: v.name })),
                  { value: OTHER_VENDOR, label: '— Vendor not listed —' },
                ]}
              />
              {/* Falls back to typing: a rider may be collecting for a vendor
                  that isn't on file yet, and some companies have no vendor
                  records at all — a picker alone would block them entirely. */}
              {(form.vendor_id === OTHER_VENDOR || vendors.length === 0) && (
                <Input
                  placeholder="Type the vendor name"
                  value={form.vendor_name}
                  onChange={(e) => setForm({ ...form, vendor_name: e.target.value })}
                />
              )}
            </div>
            <div className="space-y-2">
              <Label htmlFor="exo-notes">Notes</Label>
              <Textarea
                id="exo-notes"
                rows={2}
                placeholder="Reason for the exchange, item condition…"
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Photo of the item</Label>
              {/* Uploaded after save, since the attachment needs the entry's id. */}
              <AttachmentsInput
                entityType="exchange_orders"
                entityId={null}
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
                apiBase="/rider"
              />
              <p className="text-xs text-muted-foreground">
                The office verifies against this photo, so make sure the item is visible.
              </p>
            </div>
            <div className="flex justify-end gap-2 pt-1">
              <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving…' : 'Save & get code'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
