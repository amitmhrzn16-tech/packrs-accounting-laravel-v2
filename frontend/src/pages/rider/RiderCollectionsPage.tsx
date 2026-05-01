import { useEffect, useMemo, useState } from 'react';
import { Plus, Coins } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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

interface Collection {
  id: string;
  date: string;
  total_parcels: number;
  parcel_amount: number;
  delivery_count: number;
  return_count: number;
  cash_in: number;
  fonepay_in: number;
  notes?: string | null;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  date: today(),
  total_parcels: '',
  parcel_amount: '',
  delivery_count: '',
  return_count: '',
  cash_in: '',
  fonepay_in: '',
  notes: '',
};

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function RiderCollectionsPage() {
  const [rows, setRows] = useState<Collection[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, []);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get('/rider/daily-collections', { params: { per_page: 100 } });
      setRows(res.data?.data ?? []);
    } catch {
      toast.error('Failed to load collections');
    } finally {
      setLoading(false);
    }
  }

  function openNew() {
    setForm({ ...emptyForm, date: today() });
    setPendingFiles([]);
    setOpen(true);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      const payload = {
        date: form.date,
        total_parcels: Number(form.total_parcels) || 0,
        parcel_amount: parseFloat(form.parcel_amount) || 0,
        delivery_count: Number(form.delivery_count) || 0,
        return_count: Number(form.return_count) || 0,
        cash_in: parseFloat(form.cash_in) || 0,
        fonepay_in: parseFloat(form.fonepay_in) || 0,
        notes: form.notes || null,
      };
      const res = await api.post('/rider/daily-collections', payload);
      const savedId = res.data?.id;
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('daily_collections', savedId, pendingFiles);
        } catch {
          toast.error('Submitted but some attachments failed to upload');
        }
      }
      toast.success('Submitted for approval');
      setOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to submit');
    } finally {
      setSaving(false);
    }
  }

  const pageRows = useMemo(
    () => rows.slice((page - 1) * perPage, page * perPage),
    [rows, page, perPage],
  );

  const liveTotal =
    (parseFloat(form.cash_in) || 0) + (parseFloat(form.fonepay_in) || 0);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Daily Collection</h1>
          <p className="text-sm text-muted-foreground">
            Submit your end-of-day numbers. Admin will review and approve.
          </p>
        </div>
        <Button onClick={openNew}>
          <Plus className="mr-2 h-4 w-4" /> New Submission
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Coins className="h-4 w-4" /> Submissions
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : rows.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No submissions yet.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Delivered</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay QR</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Comment</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                      <td className="py-2 px-3 text-right">{r.total_parcels}</td>
                      <td className="py-2 px-3 text-right">{r.delivery_count}</td>
                      <td className="py-2 px-3 text-right">{r.return_count}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(r.cash_in ?? 0))}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(r.fonepay_in ?? 0))}</td>
                      <td className="py-2 px-3 text-right font-semibold">
                        {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                      </td>
                      <td className="py-2 px-3">{statusBadge(r.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{r.review_comment || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <Pagination
                page={page}
                perPage={perPage}
                total={rows.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </div>
          )}
        </CardContent>
      </Card>

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="flex max-h-[90svh] max-w-lg flex-col gap-0 p-0">
          <DialogHeader className="border-b px-6 py-4">
            <DialogTitle>New Daily Collection</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="flex flex-1 min-h-0 flex-col">
            <div className="flex-1 overflow-y-auto space-y-4 px-6 py-4">
            <div className="space-y-2">
              <Label>Date</Label>
              <Input
                type="date"
                value={form.date}
                onChange={(e) => setForm({ ...form, date: e.target.value })}
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Total Parcels</Label>
                <Input
                  type="number"
                  min="0"
                  value={form.total_parcels}
                  onChange={(e) => setForm({ ...form, total_parcels: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Parcel Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.parcel_amount}
                  onChange={(e) => setForm({ ...form, parcel_amount: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Delivered</Label>
                <Input
                  type="number"
                  min="0"
                  value={form.delivery_count}
                  onChange={(e) => setForm({ ...form, delivery_count: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Returned</Label>
                <Input
                  type="number"
                  min="0"
                  value={form.return_count}
                  onChange={(e) => setForm({ ...form, return_count: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Cash In</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.cash_in}
                  onChange={(e) => setForm({ ...form, cash_in: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Fonepay QR In</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.fonepay_in}
                  onChange={(e) => setForm({ ...form, fonepay_in: e.target.value })}
                />
              </div>
            </div>
            <div className="rounded-md border bg-muted/40 px-3 py-2 text-sm">
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Total handed in</span>
                <span className="font-semibold">{formatCurrency(liveTotal)}</span>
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
            <div className="space-y-2">
              <Label>Attachments</Label>
              <AttachmentsInput
                entityType="daily_collections"
                entityId={null}
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
              />
            </div>
            </div>
            <div className="sticky bottom-0 flex justify-end gap-2 border-t bg-background px-6 py-3">
              <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Submitting...' : 'Submit for Approval'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
