import { useEffect, useState } from 'react';
import { CheckCircle2, XCircle, Coins, Bike, Eye, Pencil } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import type { DailyCashLink } from '@/lib/dailyCashLink';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import AttachmentsList from '@/components/AttachmentsList';
import { useCompanyFeatures } from '@/hooks/use-company-features';

interface Collection {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string };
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
  /** What the DMS showed for it, and why it was sent although it differs. */
  dms_amount?: number | string | null;
  mismatch_reason?: string | null;
}

/** A submission that does not come to what the DMS shows. Only an admin can approve it. */
function DmsMismatch({ row }: { row: Collection }) {
  if (!row.mismatch_reason) return null;
  const handedIn = Number(row.cash_in ?? 0) + Number(row.fonepay_in ?? 0);
  const dms = Number(row.dms_amount ?? 0);
  if (Math.abs(handedIn - dms) < 0.01) return null;
  return (
    <div className="mt-2 rounded-md border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900">
      <p>
        The DMS shows {formatCurrency(dms)}, so this is {formatCurrency(Math.abs(handedIn - dms))}{' '}
        {handedIn < dms ? 'short' : 'over'}. An admin has to approve it.
      </p>
      <p className="break-words">Reason: {row.mismatch_reason}</p>
    </div>
  );
}

interface Props {
  companyId?: string;
  /** Only this rider's submissions of these days. */
  only?: DailyCashLink | null;
  onChanged?: () => void | Promise<void>;
}

type EditForm = {
  date: string;
  total_parcels: string;
  parcel_amount: string;
  delivery_count: string;
  return_count: string;
  cash_in: string;
  fonepay_in: string;
  return_amount: string;
  notes: string;
};

function toEditForm(c: Collection): EditForm {
  return {
    date: (c.date ?? '').slice(0, 10),
    total_parcels: String(c.total_parcels ?? ''),
    parcel_amount: String(c.parcel_amount ?? ''),
    delivery_count: String(c.delivery_count ?? ''),
    return_count: String(c.return_count ?? ''),
    cash_in: String(c.cash_in ?? ''),
    fonepay_in: String(c.fonepay_in ?? ''),
    return_amount: String(c.return_amount ?? ''),
    notes: c.notes ?? '',
  };
}

function reconcile(f: EditForm) {
  const cashIn = parseFloat(f.cash_in) || 0;
  const fonepayIn = parseFloat(f.fonepay_in) || 0;
  const returnAmount = parseFloat(f.return_amount) || 0;
  const parcelAmount = parseFloat(f.parcel_amount) || 0;
  const totalParcels = Number(f.total_parcels) || 0;
  const deliveryCount = Number(f.delivery_count) || 0;
  const returnCount = Number(f.return_count) || 0;

  const accountedAmount = cashIn + fonepayIn + returnAmount;
  const accountedParcels = deliveryCount + returnCount;
  const amountDelta = +(parcelAmount - accountedAmount).toFixed(2);
  const parcelDelta = totalParcels - accountedParcels;

  return {
    parcelAmount,
    totalParcels,
    accountedAmount,
    accountedParcels,
    amountDelta,
    parcelDelta,
    amountMatches: Math.abs(amountDelta) < 0.005,
    parcelsMatch: parcelDelta === 0,
  };
}

export function RiderCollectionsBanner({ companyId, only, onChanged }: Props) {
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  // Same rule as everywhere else: approval is a question about this company.
  const { canApproveHere } = useCompanyFeatures(companyId);
  const roleCanApprove = canApproveHere();
  const canView = can('daily_cash', 'view');
  const canEdit = can('daily_cash', 'edit');
  const canApprove = roleCanApprove && can('daily_cash', 'approve');

  const [rows, setRows] = useState<Collection[]>([]);
  const [loading, setLoading] = useState(false);
  const [reviewing, setReviewing] = useState<{ row: Collection; status: 'approved' | 'rejected' } | null>(null);
  const [reviewComment, setReviewComment] = useState('');
  const [viewing, setViewing] = useState<Collection | null>(null);
  const [editing, setEditing] = useState<Collection | null>(null);
  const [editForm, setEditForm] = useState<EditForm | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!companyId) return;
    if (featuresLoading) return;
    if (!canView) return;
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading, canView, only?.staff_id, only?.from, only?.to]);

  async function load() {
    if (!companyId) return;
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/daily-collections`, {
        params: {
          status: 'pending', per_page: 100,
          ...(only && { start_date: only.from, end_date: only.to, ...(only.staff_id !== 'all' && { staff_id: only.staff_id }) }),
        },
      });
      setRows(res.data?.data ?? []);
    } catch {
      // banner is non-critical — silent failure
    } finally {
      setLoading(false);
    }
  }

  function openReview(row: Collection, status: 'approved' | 'rejected') {
    setReviewing({ row, status });
    setReviewComment('');
  }

  function openView(row: Collection) {
    setViewing(row);
  }

  function openEdit(row: Collection) {
    setEditing(row);
    setEditForm(toEditForm(row));
  }

  async function submitReview() {
    if (!reviewing || !companyId) return;
    try {
      setSaving(true);
      const path = reviewing.status === 'approved' ? 'approve' : 'reject';
      await api.post(
        `/companies/${companyId}/daily-collections/${reviewing.row.id}/${path}`,
        { review_comment: reviewComment || null },
      );
      toast.success(
        reviewing.status === 'approved'
          ? 'Approved — moved to Daily Cash'
          : 'Rejected',
      );
      setReviewing(null);
      await load();
      if (onChanged) await onChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    } finally {
      setSaving(false);
    }
  }

  async function submitEdit() {
    if (!editing || !editForm || !companyId) return;
    const r = reconcile(editForm);
    if (r.totalParcels > 0 && !r.parcelsMatch) {
      toast.error(
        `Total parcels must equal delivered + returned (${r.accountedParcels} ≠ ${r.totalParcels}).`,
      );
      return;
    }
    if (r.parcelAmount > 0 && !r.amountMatches) {
      toast.error(
        `Parcel amount must equal cash + fonepay + returned (${formatCurrency(r.accountedAmount)} ≠ ${formatCurrency(r.parcelAmount)}).`,
      );
      return;
    }
    try {
      setSaving(true);
      const payload = {
        date: editForm.date,
        total_parcels: Number(editForm.total_parcels) || 0,
        parcel_amount: parseFloat(editForm.parcel_amount) || 0,
        delivery_count: Number(editForm.delivery_count) || 0,
        return_count: Number(editForm.return_count) || 0,
        cash_in: parseFloat(editForm.cash_in) || 0,
        fonepay_in: parseFloat(editForm.fonepay_in) || 0,
        return_amount: parseFloat(editForm.return_amount) || 0,
        notes: editForm.notes || null,
      };
      await api.put(
        `/companies/${companyId}/daily-collections/${editing.id}`,
        payload,
      );
      toast.success('Submission updated');
      setEditing(null);
      setEditForm(null);
      await load();
      if (onChanged) await onChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    } finally {
      setSaving(false);
    }
  }

  if (!canView) return null;
  if (loading && rows.length === 0) return null;
  if (!loading && rows.length === 0) return null;

  return (
    <>
      <Card className="border-amber-300 bg-amber-50/50">
        <CardContent className="pt-6 space-y-3">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2 text-sm font-semibold text-amber-900">
              <Bike className="h-4 w-4" />
              Data updated from rider — needs approval
              <Badge variant="secondary">{rows.length}</Badge>
            </div>
          </div>

          <div className="overflow-x-auto rounded-md border border-amber-200 bg-background hidden sm:block">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b">
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Rider</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Delivered</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay QR</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Returned ₹</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Notes</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id} className="border-b last:border-0 align-top hover:bg-muted/40">
                    <td className="py-2 px-3 font-medium">{r.staff?.name ?? '—'}</td>
                    <td className="py-2 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                    <td className="py-2 px-3 text-right">{r.total_parcels}</td>
                    <td className="py-2 px-3 text-right">{r.delivery_count}</td>
                    <td className="py-2 px-3 text-right">{r.return_count}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(Number(r.cash_in ?? 0))}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(Number(r.fonepay_in ?? 0))}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(Number(r.return_amount ?? 0))}</td>
                    <td className="py-2 px-3 text-right font-semibold">
                      <Coins className="mr-1 inline h-3 w-3 text-amber-600" />
                      {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                    </td>
                    <td className="py-2 px-3 text-xs text-muted-foreground whitespace-pre-wrap break-words min-w-[160px] max-w-[280px]">
                      {r.notes || '—'}
                    </td>
                    <td className="py-2 px-3 text-right">
                      <div className="flex justify-end gap-1">
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openView(r)}
                          title="View full details"
                        >
                          <Eye className="h-4 w-4" />
                        </Button>
                        {canEdit && (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => openEdit(r)}
                            title="Edit submission"
                          >
                            <Pencil className="h-4 w-4" />
                          </Button>
                        )}
                        {canApprove && (
                          <>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => openReview(r, 'approved')}
                              title="Approve & post to Daily Cash"
                            >
                              <CheckCircle2 className="h-4 w-4" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600"
                              onClick={() => openReview(r, 'rejected')}
                              title="Reject"
                            >
                              <XCircle className="h-4 w-4" />
                            </Button>
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="space-y-3 sm:hidden">
            {rows.map((r) => (
              <div key={r.id} className="rounded-lg border bg-card p-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="break-words font-medium">{r.staff?.name ?? '—'}</p>
                    <p className="text-xs text-muted-foreground">{formatDate(r.date)}</p>
                  </div>
                  <p className="shrink-0 text-right font-semibold tabular-nums">
                    <Coins className="mr-1 inline h-3 w-3 text-amber-600" />
                    {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                  </p>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                  <span>Parcels: {r.total_parcels}</span>
                  <span>Delivered: {r.delivery_count}</span>
                  <span>Returned: {r.return_count}</span>
                  <span>Cash: {formatCurrency(Number(r.cash_in ?? 0))}</span>
                  <span>Fonepay QR: {formatCurrency(Number(r.fonepay_in ?? 0))}</span>
                  <span>Returned ₹: {formatCurrency(Number(r.return_amount ?? 0))}</span>
                </div>
                <DmsMismatch row={r} />
                <div className="mt-2 text-xs text-muted-foreground whitespace-pre-wrap break-words">
                  Notes: {r.notes || '—'}
                </div>
                <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => openView(r)}
                    title="View full details"
                  >
                    <Eye className="h-4 w-4" />
                  </Button>
                  {canEdit && (
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => openEdit(r)}
                      title="Edit submission"
                    >
                      <Pencil className="h-4 w-4" />
                    </Button>
                  )}
                  {canApprove && (
                    <>
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-emerald-600"
                        onClick={() => openReview(r, 'approved')}
                        title="Approve & post to Daily Cash"
                      >
                        <CheckCircle2 className="h-4 w-4" />
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-red-600"
                        onClick={() => openReview(r, 'rejected')}
                        title="Reject"
                      >
                        <XCircle className="h-4 w-4" />
                      </Button>
                    </>
                  )}
                </div>
              </div>
            ))}
          </div>
        </CardContent>
      </Card>

      {/* View dialog — read-only full details + attachments */}
      <Dialog open={viewing !== null} onOpenChange={(v) => !v && setViewing(null)}>
        <DialogContent className="max-w-lg max-h-[90svh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Rider submission</DialogTitle>
          </DialogHeader>
          {viewing && (
            <div className="space-y-4">
              <div className="rounded-md border bg-muted/40 p-3 text-sm">
                <div className="flex items-center justify-between">
                  <span className="font-medium">{viewing.staff?.name ?? 'Rider'}</span>
                  <span className="text-muted-foreground">{formatDate(viewing.date)}</span>
                </div>
                <div className="mt-2 grid grid-cols-2 gap-2 text-xs text-muted-foreground">
                  <div>Cash: <strong>{formatCurrency(Number(viewing.cash_in ?? 0))}</strong></div>
                  <div>Fonepay QR: <strong>{formatCurrency(Number(viewing.fonepay_in ?? 0))}</strong></div>
                  <div>Returned ₹: <strong>{formatCurrency(Number(viewing.return_amount ?? 0))}</strong></div>
                  <div>Parcel amount: <strong>{formatCurrency(Number(viewing.parcel_amount ?? 0))}</strong></div>
                  <div>Parcels: <strong>{viewing.total_parcels}</strong></div>
                  <div>Delivered / Returned: <strong>{viewing.delivery_count} / {viewing.return_count}</strong></div>
                </div>
              </div>
              <DmsMismatch row={viewing} />
              <div className="space-y-1">
                <Label className="text-xs text-muted-foreground">Notes</Label>
                <div className="rounded-md border bg-muted/20 p-3 text-sm whitespace-pre-wrap break-words min-h-[60px]">
                  {viewing.notes || <span className="text-muted-foreground">No notes provided.</span>}
                </div>
              </div>
              <AttachmentsList
                entityType="daily_collections"
                entityId={viewing.id}
                emptyText="No attachments uploaded with this submission."
              />
              <div className="flex justify-end">
                <Button variant="outline" onClick={() => setViewing(null)}>
                  Close
                </Button>
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>

      {/* Edit dialog */}
      <Dialog
        open={editing !== null}
        onOpenChange={(v) => {
          if (!v) {
            setEditing(null);
            setEditForm(null);
          }
        }}
      >
        <DialogContent className="max-w-lg max-h-[90svh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Edit rider submission</DialogTitle>
          </DialogHeader>
          {editing && editForm && (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                submitEdit();
              }}
              className="space-y-3"
            >
              <div className="rounded-md border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
                Editing submission from <strong>{editing.staff?.name ?? 'Rider'}</strong>. Saving here
                does not approve — use the approve button afterwards.
              </div>
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={editForm.date}
                  onChange={(e) => setEditForm({ ...editForm, date: e.target.value })}
                  required
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Total Parcels</Label>
                  <Input
                    type="number"
                    min="0"
                    value={editForm.total_parcels}
                    onChange={(e) => setEditForm({ ...editForm, total_parcels: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Parcel Amount</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={editForm.parcel_amount}
                    onChange={(e) => setEditForm({ ...editForm, parcel_amount: e.target.value })}
                  />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Delivered</Label>
                  <Input
                    type="number"
                    min="0"
                    value={editForm.delivery_count}
                    onChange={(e) => setEditForm({ ...editForm, delivery_count: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Returned</Label>
                  <Input
                    type="number"
                    min="0"
                    value={editForm.return_count}
                    onChange={(e) => setEditForm({ ...editForm, return_count: e.target.value })}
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
                    value={editForm.cash_in}
                    onChange={(e) => setEditForm({ ...editForm, cash_in: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Fonepay QR In</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={editForm.fonepay_in}
                    onChange={(e) => setEditForm({ ...editForm, fonepay_in: e.target.value })}
                  />
                </div>
                <div className="space-y-2 col-span-2">
                  <Label>Returned Amount</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={editForm.return_amount}
                    onChange={(e) => setEditForm({ ...editForm, return_amount: e.target.value })}
                  />
                  <p className="text-xs text-muted-foreground">
                    COD value of parcels that came back undelivered.
                  </p>
                </div>
              </div>
              {(() => {
                const r = reconcile(editForm);
                return (
                  <div className="rounded-md border bg-muted/40 px-3 py-2 text-xs space-y-1">
                    <div className="flex items-center justify-between">
                      <span className="text-muted-foreground">
                        Total parcels: delivered + returned
                      </span>
                      <span
                        className={`font-semibold ${
                          r.totalParcels === 0 && r.accountedParcels === 0
                            ? 'text-muted-foreground'
                            : r.parcelsMatch
                              ? 'text-emerald-600'
                              : 'text-red-600'
                        }`}
                      >
                        {r.accountedParcels} / {r.totalParcels}
                        {!r.parcelsMatch && r.totalParcels > 0 && (
                          <span className="ml-1">
                            ({r.parcelDelta > 0 ? '+' : ''}
                            {r.parcelDelta} unaccounted)
                          </span>
                        )}
                      </span>
                    </div>
                    <div className="flex items-center justify-between">
                      <span className="text-muted-foreground">
                        Parcel amount: cash + fonepay + returned
                      </span>
                      <span
                        className={`font-semibold ${
                          r.parcelAmount === 0 && r.accountedAmount === 0
                            ? 'text-muted-foreground'
                            : r.amountMatches
                              ? 'text-emerald-600'
                              : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(r.accountedAmount)} / {formatCurrency(r.parcelAmount)}
                        {!r.amountMatches && r.parcelAmount > 0 && (
                          <span className="ml-1">
                            ({r.amountDelta > 0 ? '+' : ''}
                            {formatCurrency(r.amountDelta)} unaccounted)
                          </span>
                        )}
                      </span>
                    </div>
                  </div>
                );
              })()}
              <div className="space-y-2">
                <Label>Notes</Label>
                <Textarea
                  rows={4}
                  value={editForm.notes}
                  onChange={(e) => setEditForm({ ...editForm, notes: e.target.value })}
                />
              </div>
              <AttachmentsList
                entityType="daily_collections"
                entityId={editing.id}
                emptyText="No attachments uploaded with this submission."
              />
              <div className="flex justify-end gap-2">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setEditing(null);
                    setEditForm(null);
                  }}
                  disabled={saving}
                >
                  Cancel
                </Button>
                <Button type="submit" disabled={saving}>
                  {saving ? 'Saving…' : 'Save changes'}
                </Button>
              </div>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {/* Approve / Reject dialog */}
      <Dialog open={reviewing !== null} onOpenChange={(v) => !v && setReviewing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {reviewing?.status === 'approved' ? 'Approve & Post to Daily Cash' : 'Reject Collection'}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            {reviewing && (
              <div className="rounded-md border bg-muted/40 p-3 text-sm">
                <div className="flex items-center justify-between">
                  <span className="font-medium">{reviewing.row.staff?.name ?? 'Rider'}</span>
                  <span className="text-muted-foreground">{formatDate(reviewing.row.date)}</span>
                </div>
                <div className="mt-2 grid grid-cols-2 gap-2 text-xs text-muted-foreground">
                  <div>Cash: <strong>{formatCurrency(Number(reviewing.row.cash_in ?? 0))}</strong></div>
                  <div>Fonepay QR: <strong>{formatCurrency(Number(reviewing.row.fonepay_in ?? 0))}</strong></div>
                  <div>Returned ₹: <strong>{formatCurrency(Number(reviewing.row.return_amount ?? 0))}</strong></div>
                  <div>Parcel amount: <strong>{formatCurrency(Number(reviewing.row.parcel_amount ?? 0))}</strong></div>
                  <div>Parcels: <strong>{reviewing.row.total_parcels}</strong></div>
                  <div>Delivered / Returned: <strong>{reviewing.row.delivery_count} / {reviewing.row.return_count}</strong></div>
                </div>
                {reviewing.row.notes && (
                  <div className="mt-2 border-t pt-2 text-xs">
                    <div className="font-medium text-muted-foreground">Notes</div>
                    <div className="mt-1 whitespace-pre-wrap break-words">
                      {reviewing.row.notes}
                    </div>
                  </div>
                )}
              </div>
            )}
            {reviewing && (
              <AttachmentsList
                entityType="daily_collections"
                entityId={reviewing.row.id}
                emptyText="No attachments uploaded with this submission."
              />
            )}
            <div className="space-y-2">
              <Label>Comment (optional)</Label>
              <Textarea
                rows={3}
                value={reviewComment}
                onChange={(e) => setReviewComment(e.target.value)}
                placeholder="Add a note for the rider"
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setReviewing(null)} disabled={saving}>
                Cancel
              </Button>
              <Button onClick={submitReview} disabled={saving}>
                {saving
                  ? 'Saving...'
                  : reviewing?.status === 'approved'
                    ? 'Approve & Post'
                    : 'Reject'}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}
