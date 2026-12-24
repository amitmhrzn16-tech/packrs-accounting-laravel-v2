import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CalendarOff, CheckCircle2, XCircle } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { LeaveCoverNote } from '@/components/dashboard/LeaveCoverNote';
import { Pagination } from '@/components/dashboard/Pagination';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { Combobox } from '@/components/ui/combobox';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Leave {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string };
  start_date: string;
  end_date: string;
  leave_type: string;
  reason?: string | null;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
  reviewer?: { id: string; name: string } | null;
  is_half_day?: boolean;
  half_day_period?: 'first_half' | 'second_half' | null;
  days_count?: number | string;
}

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function LeaveRequestsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canApprove = can('attendance', 'approve');

  const [rows, setRows] = useState<Leave[]>([]);
  const [loading, setLoading] = useState(true);
  const [reviewing, setReviewing] = useState<{ leave: Leave; status: 'approved' | 'rejected' } | null>(null);
  const [reviewComment, setReviewComment] = useState('');
  const [saving, setSaving] = useState(false);
  const [statusFilter, setStatusFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, [companyId]);

  useEffect(() => {
    setPage(1);
  }, [statusFilter, perPage]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/leave-requests`, { params: { per_page: 100 } });
      setRows(res.data?.data ?? []);
    } catch {
      toast.error('Failed to load leave requests');
    } finally {
      setLoading(false);
    }
  }

  function openReview(leave: Leave, status: 'approved' | 'rejected') {
    setReviewing({ leave, status });
    setReviewComment(leave.review_comment ?? '');
  }

  async function submitReview() {
    if (!reviewing) return;
    try {
      setSaving(true);
      const path = reviewing.status === 'approved' ? 'approve' : 'reject';
      await api.post(
        `/companies/${companyId}/leave-requests/${reviewing.leave.id}/${path}`,
        { review_comment: reviewComment || null },
      );
      toast.success(`Marked ${reviewing.status}`);
      setReviewing(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    } finally {
      setSaving(false);
    }
  }

  const filtered = useMemo(
    () => (statusFilter === 'all' ? rows : rows.filter((r) => r.status === statusFilter)),
    [rows, statusFilter],
  );
  const pageRows = useMemo(
    () => filtered.slice((page - 1) * perPage, page * perPage),
    [filtered, page, perPage],
  );
  const pendingCount = rows.filter((r) => r.status === 'pending').length;

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Leave Requests</h1>
          <p className="text-sm text-muted-foreground">
            Review leave requests from riders and staff.
          </p>
        </div>
        {pendingCount > 0 && (
          <Badge variant="secondary" className="text-sm">
            {pendingCount} pending
          </Badge>
        )}
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="max-w-xs">
            <Label className="mb-2 block">Status</Label>
            <Combobox
              value={statusFilter}
              onChange={setStatusFilter}
              options={[
                { value: 'all', label: 'All' },
                { value: 'pending', label: 'Pending' },
                { value: 'approved', label: 'Approved' },
                { value: 'rejected', label: 'Rejected' },
              ]}
            />
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <CalendarOff className="h-4 w-4" /> Requests
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <EmptyState title="No leave requests here">Requests your staff send from their app show here.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">From</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">To</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Days</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reason</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reviewer</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((l) => (
                    <tr key={l.id} className="border-b last:border-0">
                      <td className="py-2 px-3 font-medium">{l.staff?.name ?? '—'}</td>
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.start_date)}</td>
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.end_date)}</td>
                      <td className="py-2 px-3 capitalize">
                        {l.leave_type}
                        {l.is_half_day && (
                          <Badge variant="outline" className="ml-2">
                            ½ {l.half_day_period === 'second_half' ? 'PM' : 'AM'}
                          </Badge>
                        )}
                      </td>
                      <td className="py-2 px-3 tabular-nums">{l.days_count ?? '—'}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{l.reason || '—'}</td>
                      <td className="py-2 px-3">{statusBadge(l.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">
                        {l.reviewer?.name ?? '—'}
                        {l.review_comment ? ` · ${l.review_comment}` : ''}
                      </td>
                      <td className="py-2 px-3 text-right">
                        {canApprove && l.status === 'pending' ? (
                          <div className="flex justify-end gap-1">
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => openReview(l, 'approved')}
                              title="Approve"
                            >
                              <CheckCircle2 className="h-4 w-4" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600"
                              onClick={() => openReview(l, 'rejected')}
                              title="Reject"
                            >
                              <XCircle className="h-4 w-4" />
                            </Button>
                          </div>
                        ) : (
                          <span className="text-xs text-muted-foreground">—</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((l) => (
                <div key={l.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{l.staff?.name ?? '—'}</p>
                      <p className="text-xs text-muted-foreground">
                        {formatDate(l.start_date)} → {formatDate(l.end_date)}
                      </p>
                    </div>
                    <div className="shrink-0 text-right">{statusBadge(l.status)}</div>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className="capitalize">
                      Type: {l.leave_type}
                      {l.is_half_day && (
                        <Badge variant="outline" className="ml-2">
                          ½ {l.half_day_period === 'second_half' ? 'PM' : 'AM'}
                        </Badge>
                      )}
                    </span>
                    <span className="tabular-nums">Days: {l.days_count ?? '—'}</span>
                    <span className="break-words">Reason: {l.reason || '—'}</span>
                    <span className="break-words">
                      Reviewer: {l.reviewer?.name ?? '—'}
                      {l.review_comment ? ` · ${l.review_comment}` : ''}
                    </span>
                  </div>
                  {canApprove && l.status === 'pending' && (
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-emerald-600"
                        onClick={() => openReview(l, 'approved')}
                        title="Approve"
                      >
                        <CheckCircle2 className="h-4 w-4" />
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-red-600"
                        onClick={() => openReview(l, 'rejected')}
                        title="Reject"
                      >
                        <XCircle className="h-4 w-4" />
                      </Button>
                    </div>
                  )}
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={filtered.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={reviewing !== null} onOpenChange={(v) => !v && setReviewing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {reviewing?.status === 'approved' ? 'Approve Leave' : 'Reject Leave'}
              {reviewing?.leave?.staff?.name ? ` — ${reviewing.leave.staff.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            <div className="text-sm text-muted-foreground">
              {reviewing && (
                <>
                  {formatDate(reviewing.leave.start_date)} → {formatDate(reviewing.leave.end_date)} ·{' '}
                  <span className="capitalize">{reviewing.leave.leave_type}</span>
                </>
              )}
            </div>
            {reviewing?.status === 'approved' && (
              <LeaveCoverNote companyId={companyId} leaveId={reviewing.leave.id} />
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
                {saving ? 'Saving...' : reviewing?.status === 'approved' ? 'Approve' : 'Reject'}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
