import { useEffect, useState } from 'react';
import { CheckCircle2, XCircle, Coins, Bike } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import AttachmentsList from '@/components/AttachmentsList';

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
  notes?: string | null;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
}

interface Props {
  companyId?: string;
  onChanged?: () => void | Promise<void>;
}

export function RiderCollectionsBanner({ companyId, onChanged }: Props) {
  const [rows, setRows] = useState<Collection[]>([]);
  const [loading, setLoading] = useState(false);
  const [reviewing, setReviewing] = useState<{ row: Collection; status: 'approved' | 'rejected' } | null>(null);
  const [reviewComment, setReviewComment] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!companyId) return;
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  async function load() {
    if (!companyId) return;
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/daily-collections`, {
        params: { status: 'pending', per_page: 100 },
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

          <div className="overflow-x-auto rounded-md border border-amber-200 bg-background">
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
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Total</th>
                  <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Notes</th>
                  <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id} className="border-b last:border-0 hover:bg-muted/40">
                    <td className="py-2 px-3 font-medium">{r.staff?.name ?? '—'}</td>
                    <td className="py-2 px-3 text-muted-foreground">{formatDate(r.date)}</td>
                    <td className="py-2 px-3 text-right">{r.total_parcels}</td>
                    <td className="py-2 px-3 text-right">{r.delivery_count}</td>
                    <td className="py-2 px-3 text-right">{r.return_count}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(Number(r.cash_in ?? 0))}</td>
                    <td className="py-2 px-3 text-right">{formatCurrency(Number(r.fonepay_in ?? 0))}</td>
                    <td className="py-2 px-3 text-right font-semibold">
                      <Coins className="mr-1 inline h-3 w-3 text-amber-600" />
                      {formatCurrency(Number(r.cash_in ?? 0) + Number(r.fonepay_in ?? 0))}
                    </td>
                    <td className="py-2 px-3 text-xs text-muted-foreground max-w-[180px] truncate">
                      {r.notes || '—'}
                    </td>
                    <td className="py-2 px-3 text-right">
                      <div className="flex justify-end gap-1">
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
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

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
                  <div>Parcels: <strong>{reviewing.row.total_parcels}</strong></div>
                  <div>Delivered / Returned: <strong>{reviewing.row.delivery_count} / {reviewing.row.return_count}</strong></div>
                </div>
                {reviewing.row.notes && (
                  <div className="mt-2 border-t pt-2 text-xs">
                    <span className="font-medium text-muted-foreground">Notes: </span>
                    <span>{reviewing.row.notes}</span>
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
