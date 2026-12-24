import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, ClipboardEdit, XCircle } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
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

type Status = 'pending' | 'approved' | 'rejected';

interface ChangeRequest {
  id: string;
  reason?: string | null;
  status: Status;
  requested_changes: Record<string, unknown>;
  review_comment?: string | null;
  reviewed_at?: string | null;
  created_at: string;
  requester?: { id: string; name: string } | null;
  reviewer?: { id: string; name: string } | null;
  attendance?: {
    id: string;
    date: string;
    status: string;
    half_day_period?: string | null;
    check_in?: string | null;
    check_out?: string | null;
    hours?: number | string | null;
    notes?: string | null;
    staff?: { id: string; name: string };
  };
}

function statusBadge(s: Status) {
  if (s === 'approved') return <Badge>approved</Badge>;
  if (s === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

function fmtVal(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  return String(v);
}

export default function AttendanceChangeRequestsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canApprove = can('attendance', 'approve');

  const [rows, setRows] = useState<ChangeRequest[]>([]);
  const [loading, setLoading] = useState(true);
  const [reviewing, setReviewing] = useState<{ req: ChangeRequest; status: 'approved' | 'rejected' } | null>(null);
  const [reviewComment, setReviewComment] = useState('');
  const [saving, setSaving] = useState(false);
  const [statusFilter, setStatusFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  useEffect(() => {
    setPage(1);
  }, [statusFilter, perPage]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/attendance/change-requests`, {
        params: { per_page: 100 },
      });
      setRows(res.data?.data ?? []);
    } catch {
      toast.error('Failed to load change requests');
    } finally {
      setLoading(false);
    }
  }

  function openReview(req: ChangeRequest, status: 'approved' | 'rejected') {
    setReviewing({ req, status });
    setReviewComment(req.review_comment ?? '');
  }

  async function submitReview() {
    if (!reviewing) return;
    try {
      setSaving(true);
      const path = reviewing.status === 'approved' ? 'approve' : 'reject';
      await api.post(
        `/companies/${companyId}/attendance/change-requests/${reviewing.req.id}/${path}`,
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
          <h1 className="text-2xl font-bold">Attendance Change Requests</h1>
          <p className="text-sm text-muted-foreground">
            Review proposed edits to saved attendance from staff and managers.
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
            <ClipboardEdit className="h-4 w-4" /> Requests
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <EmptyState title="No change requests here">When someone asks to correct their attendance, it shows here.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Requested by</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Changes</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Reason</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Reviewer</th>
                    <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((r) => (
                    <tr key={r.id} className="border-b last:border-0 align-top">
                      <td className="px-3 py-2 font-medium">{r.attendance?.staff?.name ?? '—'}</td>
                      <td className="px-3 py-2 text-muted-foreground">
                        {r.attendance?.date ? formatDate(r.attendance.date) : '—'}
                      </td>
                      <td className="px-3 py-2 text-muted-foreground">{r.requester?.name ?? '—'}</td>
                      <td className="px-3 py-2">
                        <ul className="space-y-0.5 text-xs">
                          {Object.entries(r.requested_changes ?? {}).map(([k, v]) => {
                            const cur = (r.attendance as any)?.[k];
                            return (
                              <li key={k}>
                                <span className="font-medium capitalize">{k.replace(/_/g, ' ')}:</span>{' '}
                                <span className="text-muted-foreground line-through">{fmtVal(cur)}</span>{' '}
                                <span aria-hidden>→</span>{' '}
                                <span>{fmtVal(v)}</span>
                              </li>
                            );
                          })}
                        </ul>
                      </td>
                      <td className="px-3 py-2 text-xs text-muted-foreground max-w-[16rem]">
                        {r.reason || '—'}
                      </td>
                      <td className="px-3 py-2">{statusBadge(r.status)}</td>
                      <td className="px-3 py-2 text-xs text-muted-foreground">
                        {r.reviewer?.name ?? '—'}
                        {r.review_comment ? ` · ${r.review_comment}` : ''}
                      </td>
                      <td className="px-3 py-2 text-right">
                        {canApprove && r.status === 'pending' ? (
                          <div className="flex justify-end gap-1">
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => openReview(r, 'approved')}
                              title="Approve"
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
              {pageRows.map((r) => (
                <div key={r.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="min-w-0 break-words font-medium">{r.attendance?.staff?.name ?? '—'}</p>
                      <p className="text-xs text-muted-foreground">
                        {r.attendance?.date ? formatDate(r.attendance.date) : '—'}
                      </p>
                    </div>
                    <div className="shrink-0 text-right">{statusBadge(r.status)}</div>
                  </div>

                  <div className="mt-2 space-y-1 text-xs text-muted-foreground">
                    <div>
                      <span className="font-medium">Requested by:</span> {r.requester?.name ?? '—'}
                    </div>
                    <div>
                      <span className="font-medium text-foreground">Changes:</span>
                      <ul className="mt-0.5 space-y-0.5">
                        {Object.entries(r.requested_changes ?? {}).map(([k, v]) => {
                          const cur = (r.attendance as any)?.[k];
                          return (
                            <li key={k}>
                              <span className="font-medium capitalize">{k.replace(/_/g, ' ')}:</span>{' '}
                              <span className="line-through">{fmtVal(cur)}</span>{' '}
                              <span aria-hidden>→</span>{' '}
                              <span className="text-foreground">{fmtVal(v)}</span>
                            </li>
                          );
                        })}
                      </ul>
                    </div>
                    <div>
                      <span className="font-medium">Reason:</span> {r.reason || '—'}
                    </div>
                    <div>
                      <span className="font-medium">Reviewer:</span> {r.reviewer?.name ?? '—'}
                      {r.review_comment ? ` · ${r.review_comment}` : ''}
                    </div>
                  </div>

                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    {canApprove && r.status === 'pending' ? (
                      <>
                        <Button
                          size="sm"
                          variant="ghost"
                          className="text-emerald-600"
                          onClick={() => openReview(r, 'approved')}
                          title="Approve"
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
                    ) : (
                      <span className="text-xs text-muted-foreground">—</span>
                    )}
                  </div>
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
              {reviewing?.status === 'approved' ? 'Approve change' : 'Reject change'}
              {reviewing?.req?.attendance?.staff?.name ? ` — ${reviewing.req.attendance.staff.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            {reviewing && (
              <div className="text-sm text-muted-foreground">
                {reviewing.req.attendance?.date ? formatDate(reviewing.req.attendance.date) : ''}
                {reviewing.req.requester?.name ? ` · requested by ${reviewing.req.requester.name}` : ''}
              </div>
            )}
            <div className="space-y-2">
              <Label>Comment (optional)</Label>
              <Textarea
                rows={3}
                value={reviewComment}
                onChange={(e) => setReviewComment(e.target.value)}
                placeholder="Add a note for the requester"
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
