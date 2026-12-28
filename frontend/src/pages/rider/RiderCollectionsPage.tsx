import { useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Plus, Coins } from 'lucide-react';
import { toast } from 'sonner';
import { isoDay } from '@/lib/riderParcels';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useCollectionFigures } from '@/hooks/use-collection-figures';
import { CollectionFigures } from '@/components/rider/CollectionFigures';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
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

interface Collection {
  id: string;
  date: string;
  total_parcels: number;
  parcel_amount: number;
  delivery_count: number;
  return_count: number;
  cash_in: number;
  fonepay_in: number;
  return_amount: number;
  notes?: string | null;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
}

const today = () => isoDay(new Date());

const emptyForm = {
  date: today(),
  total_parcels: '',
  parcel_amount: '',
  delivery_count: '',
  return_count: '',
  cash_in: '',
  fonepay_in: '',
  return_amount: '',
  notes: '',
};

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function RiderCollectionsPage() {
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  /** A day picked from the dashboard's list. The DMS fills it in and it is sent as that day. */
  const asked = params.get('day') ?? '';
  const missedDay = /^\d{4}-\d{2}-\d{2}$/.test(asked) ? asked : null;
  const [rows, setRows] = useState<Collection[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [also, setAlso] = useState<string[]>([]);
  const [reason, setReason] = useState('');
  const { figures, failed, checkAgain } = useCollectionFigures(open ? form.date : null, also);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, []);

  useEffect(() => {
    if (missedDay) start(missedDay);
  }, [missedDay]);

  // The DMS knows the day's parcels, so the rider only enters the money.
  useEffect(() => {
    if (!figures || (figures.total_parcels === 0 && !figures.must_match)) return;
    setForm((f) => ({
      ...f,
      total_parcels: String(figures.total_parcels),
      parcel_amount: String(figures.parcel_amount),
      delivery_count: String(figures.delivery_count),
      return_count: String(figures.return_count),
      return_amount: String(figures.return_amount),
    }));
  }, [figures]);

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
    start(today());
  }

  function close() {
    setOpen(false);
    // So that the same day can be opened again, and a reload does not reopen it.
    if (missedDay) setParams({}, { replace: true });
  }

  function start(date: string) {
    setForm({ ...emptyForm, date });
    setPendingFiles([]);
    setAlso([]);
    setReason('');
    setOpen(true);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (missedDay && !figures) {
      toast.error('Wait until your parcels are loaded.');
      return;
    }
    if (mustMatch && !dmsMatches && !reason.trim()) {
      toast.error(missedDay ? 'Correct the amount, or write what the mistake was.' : 'Correct the amount, or write why it is different.');
      return;
    }
    if (!mustMatch && totalParcels > 0 && !parcelsMatch) {
      toast.error(
        `Total parcels must equal delivered + returned (${accountedParcels} ≠ ${totalParcels}).`,
      );
      return;
    }
    if (!mustMatch && parcelAmount > 0 && !amountMatches) {
      toast.error(
        `Parcel amount must equal cash + fonepay + returned (${formatCurrency(accountedAmount)} ≠ ${formatCurrency(parcelAmount)}).`,
      );
      return;
    }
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
        return_amount: parseFloat(form.return_amount) || 0,
        notes: form.notes || null,
        parcels: also,
        missed_day: missedDay ? true : undefined,
        mismatch_reason: mustMatch && !dmsMatches ? reason.trim() : null,
      };
      const res = await api.post('/rider/daily-collections', payload);
      const savedId = res.data?.id;
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('daily_collections', savedId, pendingFiles, '/rider');
        } catch {
          toast.error('Submitted but some attachments failed to upload');
        }
      }
      toast.success(
        res.data?.mismatch_reason ? 'Sent. An admin has to approve it.' : 'Submitted for approval',
      );
      if (missedDay) {
        // Back to the list, where the next day waits.
        navigate('/r');
        return;
      }
      setOpen(false);
      setPage(1);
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

  const cashIn = parseFloat(form.cash_in) || 0;
  const fonepayIn = parseFloat(form.fonepay_in) || 0;
  const returnAmount = parseFloat(form.return_amount) || 0;
  const parcelAmount = parseFloat(form.parcel_amount) || 0;
  const totalParcels = Number(form.total_parcels) || 0;
  const deliveryCount = Number(form.delivery_count) || 0;
  const returnCount = Number(form.return_count) || 0;

  const liveTotal = cashIn + fonepayIn;
  const mustMatch = missedDay !== null || (figures?.must_match ?? false);
  const dmsMatches = figures !== null && Math.abs(liveTotal - figures.cod_amount) < 0.01;
  const accountedAmount = cashIn + fonepayIn + returnAmount;
  const accountedParcels = deliveryCount + returnCount;
  const amountDelta = +(parcelAmount - accountedAmount).toFixed(2);
  const parcelDelta = totalParcels - accountedParcels;
  const amountMatches = Math.abs(amountDelta) < 0.005;
  const parcelsMatch = parcelDelta === 0;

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
            <EmptyState title="No collections yet">At the end of the day, tap New Submission and enter what you collected.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Delivered</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay QR</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned ₹</th>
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
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(r.return_amount ?? 0))}</td>
                      <td className="py-2 px-3 text-right font-semibold">
                        {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                      </td>
                      <td className="py-2 px-3">{statusBadge(r.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{r.review_comment || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((r) => (
                <div key={r.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{formatDate(r.date)}</p>
                      <p className="text-xs text-muted-foreground">{r.total_parcels} parcels</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">
                      {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground tabular-nums">
                    <span>Delivered: {r.delivery_count}</span>
                    <span>Returned: {r.return_count}</span>
                    <span>Cash: {formatCurrency(Number(r.cash_in ?? 0))}</span>
                    <span>Fonepay QR: {formatCurrency(Number(r.fonepay_in ?? 0))}</span>
                    <span>Returned ₹: {formatCurrency(Number(r.return_amount ?? 0))}</span>
                    {statusBadge(r.status)}
                  </div>
                  {r.review_comment && (
                    <div className="mt-2 border-t pt-2 text-xs text-muted-foreground">
                      Comment: {r.review_comment}
                    </div>
                  )}
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={rows.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={open} onOpenChange={(next) => (next ? setOpen(true) : close())}>
        <DialogContent className="flex max-h-[90svh] max-w-lg flex-col gap-0 p-0">
          <DialogHeader className="border-b px-6 py-4">
            <DialogTitle>{missedDay ? `Hand in ${formatDate(missedDay)}` : 'New Daily Collection'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="flex flex-1 min-h-0 flex-col">
            <div className="flex-1 overflow-y-auto space-y-4 px-6 py-4">
            {!missedDay && (
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => {
                    setAlso([]);
                    setForm({ ...form, date: e.target.value });
                  }}
                  required
                />
              </div>
            )}
            <CollectionFigures
              figures={figures}
              failed={failed}
              handedIn={liveTotal}
              also={also}
              onAlso={setAlso}
              onCheckAgain={checkAgain}
              reason={reason}
              onReason={setReason}
              missedDay={missedDay !== null}
            />
            {!missedDay && (
              <>
                <div className="grid grid-cols-2 gap-3">
                  <div className="space-y-2">
                    <Label>Total Parcels</Label>
                    <Input
                      type="number"
                      min="0"
                      value={form.total_parcels}
                      readOnly={mustMatch}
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
                      readOnly={mustMatch}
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
                      readOnly={mustMatch}
                      onChange={(e) => setForm({ ...form, delivery_count: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Returned</Label>
                    <Input
                      type="number"
                      min="0"
                      value={form.return_count}
                      readOnly={mustMatch}
                      onChange={(e) => setForm({ ...form, return_count: e.target.value })}
                    />
                  </div>
                </div>
              </>
            )}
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
              {!missedDay && (
                <div className="space-y-2 col-span-2">
                  <Label>Returned Amount</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.return_amount}
                    readOnly={mustMatch}
                    onChange={(e) => setForm({ ...form, return_amount: e.target.value })}
                  />
                  <p className="text-xs text-muted-foreground">
                    COD value of parcels that came back undelivered.
                  </p>
                </div>
              )}
            </div>
            {missedDay && (
              <div className="space-y-2">
                <Label htmlFor="mistake">Mistake or shortage</Label>
                <Textarea
                  id="mistake"
                  rows={2}
                  maxLength={500}
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                  placeholder="Only if the amount is not the same as the DMS"
                />
                {figures && liveTotal > 0 && !dmsMatches && (
                  <p className="text-xs font-medium text-red-700">
                    {formatCurrency(Math.abs(liveTotal - figures.cod_amount))}{' '}
                    {liveTotal < figures.cod_amount ? 'less' : 'more'} than the DMS. Write what happened. An admin has to
                    approve it.
                  </p>
                )}
              </div>
            )}
            <div className="rounded-md border bg-muted/40 px-3 py-2 text-sm space-y-2">
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Cash + Fonepay handed in</span>
                <span className="font-semibold">{formatCurrency(liveTotal)}</span>
              </div>
              {!missedDay && (
                <div className="border-t pt-2 space-y-1">
                  <div className="flex items-center justify-between text-xs">
                    <span className="text-muted-foreground">
                      Total parcels: delivered + returned
                    </span>
                    <span
                      className={`font-semibold ${
                        totalParcels === 0 && accountedParcels === 0
                          ? 'text-muted-foreground'
                          : parcelsMatch
                            ? 'text-emerald-600'
                            : 'text-red-600'
                      }`}
                    >
                      {accountedParcels} / {totalParcels}
                      {!parcelsMatch && totalParcels > 0 && (
                        <span className="ml-1">
                          ({parcelDelta > 0 ? '+' : ''}
                          {parcelDelta} unaccounted)
                        </span>
                      )}
                    </span>
                  </div>
                  <div className="flex items-center justify-between text-xs">
                    <span className="text-muted-foreground">
                      Parcel amount: cash + fonepay + returned
                    </span>
                    <span
                      className={`font-semibold ${
                        parcelAmount === 0 && accountedAmount === 0
                          ? 'text-muted-foreground'
                          : amountMatches
                            ? 'text-emerald-600'
                            : 'text-red-600'
                      }`}
                    >
                      {formatCurrency(accountedAmount)} / {formatCurrency(parcelAmount)}
                      {!amountMatches && parcelAmount > 0 && (
                        <span className="ml-1">
                          ({amountDelta > 0 ? '+' : ''}
                          {formatCurrency(amountDelta)} unaccounted)
                        </span>
                      )}
                    </span>
                  </div>
                </div>
              )}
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
                apiBase="/rider"
                entityId={null}
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
              />
            </div>
            </div>
            <div className="mt-auto flex shrink-0 items-center justify-end gap-2 border-t bg-background px-6 py-3 shadow-[0_-4px_8px_-4px_rgb(0_0_0_/_0.08)]">
              <Button type="button" variant="outline" onClick={close} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving || (missedDay !== null && figures?.read_whole !== true)}>
                {saving ? 'Submitting...' : 'Submit for Approval'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
