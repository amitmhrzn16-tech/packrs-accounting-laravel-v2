import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { MessageSquareWarning, CheckCircle2, XCircle, Eye, ShieldAlert, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { useAuth } from '@/contexts/AuthContext';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { Combobox } from '@/components/ui/combobox';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Complaint {
  id: string;
  staff_id: string;
  staff?: { id: string; name: string };
  subject: string;
  category: string;
  priority: 'low' | 'normal' | 'high';
  body: string;
  status: 'open' | 'acknowledged' | 'resolved' | 'dismissed';
  review_comment?: string | null;
  reviewed_at?: string | null;
  reviewer?: { id: string; name: string } | null;
  created_at: string;
}

type ReviewStatus = 'acknowledged' | 'resolved' | 'dismissed';

function statusBadge(status: Complaint['status']) {
  if (status === 'resolved') return <Badge>resolved</Badge>;
  if (status === 'acknowledged') return <Badge variant="secondary">acknowledged</Badge>;
  if (status === 'dismissed') return <Badge variant="destructive">dismissed</Badge>;
  return <Badge variant="outline">open</Badge>;
}

function priorityBadge(priority: Complaint['priority']) {
  if (priority === 'high') return <Badge variant="destructive">high</Badge>;
  if (priority === 'low') return <Badge variant="outline">low</Badge>;
  return <Badge variant="secondary">normal</Badge>;
}

const REVIEW_LABEL: Record<ReviewStatus, string> = {
  acknowledged: 'Acknowledge',
  resolved: 'Mark Resolved',
  dismissed: 'Dismiss',
};

export default function ComplaintsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { user } = useAuth();
  const isAdmin = user?.role === 'super_admin' || user?.role === 'company_admin';

  const [rows, setRows] = useState<Complaint[]>([]);
  const [loading, setLoading] = useState(true);
  const [statusFilter, setStatusFilter] = useState('all');
  const [priorityFilter, setPriorityFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [viewing, setViewing] = useState<Complaint | null>(null);
  const [reviewing, setReviewing] = useState<{ complaint: Complaint; status: ReviewStatus } | null>(null);
  const [reviewComment, setReviewComment] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (isAdmin) load();
  }, [companyId, isAdmin]);

  useEffect(() => {
    setPage(1);
  }, [statusFilter, priorityFilter, perPage]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/complaints`, { params: { per_page: 100 } });
      setRows(res.data?.data ?? []);
    } catch (err: any) {
      if (err?.response?.status === 403) {
        toast.error('Only admins can view complaints');
      } else {
        toast.error('Failed to load complaints');
      }
    } finally {
      setLoading(false);
    }
  }

  function openReview(complaint: Complaint, status: ReviewStatus) {
    setReviewing({ complaint, status });
    setReviewComment(complaint.review_comment ?? '');
  }

  async function submitReview() {
    if (!reviewing) return;
    try {
      setSaving(true);
      await api.post(
        `/companies/${companyId}/complaints/${reviewing.complaint.id}/review`,
        {
          status: reviewing.status,
          review_comment: reviewComment || null,
        },
      );
      toast.success(`Complaint marked ${reviewing.status}`);
      setReviewing(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/complaints/${id}`, { data: { reason } });
      toast.success('Deleted');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  });

  const filtered = useMemo(() => {
    return rows.filter((r) => {
      if (statusFilter !== 'all' && r.status !== statusFilter) return false;
      if (priorityFilter !== 'all' && r.priority !== priorityFilter) return false;
      return true;
    });
  }, [rows, statusFilter, priorityFilter]);

  const pageRows = useMemo(
    () => filtered.slice((page - 1) * perPage, page * perPage),
    [filtered, page, perPage],
  );
  const openCount = rows.filter((r) => r.status === 'open').length;
  const highOpenCount = rows.filter((r) => r.status === 'open' && r.priority === 'high').length;

  if (!isAdmin) {
    return (
      <Card>
        <CardContent className="flex flex-col items-center gap-3 py-12 text-center">
          <ShieldAlert className="h-8 w-8 text-muted-foreground" />
          <div className="text-base font-semibold">Admins only</div>
          <p className="max-w-md text-sm text-muted-foreground">
            Complaints lodged by staff and riders are visible only to company admins.
          </p>
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Complaints</h1>
          <p className="text-sm text-muted-foreground">
            Complaints submitted by staff and riders. Visible only to admins.
          </p>
        </div>
        <div className="flex gap-2">
          {openCount > 0 && (
            <Badge variant="secondary" className="text-sm">
              {openCount} open
            </Badge>
          )}
          {highOpenCount > 0 && (
            <Badge variant="destructive" className="text-sm">
              {highOpenCount} high priority
            </Badge>
          )}
        </div>
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2 md:max-w-2xl">
            <div>
              <Label className="mb-2 block">Status</Label>
              <Combobox
                value={statusFilter}
                onChange={setStatusFilter}
                options={[
                  { value: 'all', label: 'All' },
                  { value: 'open', label: 'Open' },
                  { value: 'acknowledged', label: 'Acknowledged' },
                  { value: 'resolved', label: 'Resolved' },
                  { value: 'dismissed', label: 'Dismissed' },
                ]}
              />
            </div>
            <div>
              <Label className="mb-2 block">Priority</Label>
              <Combobox
                value={priorityFilter}
                onChange={setPriorityFilter}
                options={[
                  { value: 'all', label: 'All' },
                  { value: 'high', label: 'High' },
                  { value: 'normal', label: 'Normal' },
                  { value: 'low', label: 'Low' },
                ]}
              />
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <MessageSquareWarning className="h-4 w-4" /> Submissions
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <EmptyState title="No complaints here">Complaints your staff send from their app show here.</EmptyState>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Staff</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Subject</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Priority</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reviewer</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((c) => (
                    <tr key={c.id} className="border-b last:border-0 align-top">
                      <td className="py-2 px-3 text-muted-foreground whitespace-nowrap">
                        {formatDate(c.created_at)}
                      </td>
                      <td className="py-2 px-3 font-medium">{c.staff?.name ?? '—'}</td>
                      <td className="py-2 px-3">
                        <button
                          type="button"
                          onClick={() => setViewing(c)}
                          className="tap-text text-left font-medium text-primary hover:underline"
                        >
                          {c.subject}
                        </button>
                      </td>
                      <td className="py-2 px-3 capitalize">{c.category}</td>
                      <td className="py-2 px-3">{priorityBadge(c.priority)}</td>
                      <td className="py-2 px-3">{statusBadge(c.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">
                        {c.reviewer?.name ?? '—'}
                        {c.review_comment ? ` · ${c.review_comment}` : ''}
                      </td>
                      <td className="py-2 px-3 text-right">
                        <div className="flex justify-end gap-1">
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setViewing(c)}
                            title="View details"
                          >
                            <Eye className="h-4 w-4" />
                          </Button>
                          {c.status !== 'resolved' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-emerald-600"
                              onClick={() => openReview(c, 'resolved')}
                              title="Mark resolved"
                            >
                              <CheckCircle2 className="h-4 w-4" />
                            </Button>
                          )}
                          {c.status === 'open' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => openReview(c, 'acknowledged')}
                              title="Acknowledge"
                            >
                              <ShieldAlert className="h-4 w-4" />
                            </Button>
                          )}
                          {c.status !== 'dismissed' && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600"
                              onClick={() => openReview(c, 'dismissed')}
                              title="Dismiss"
                            >
                              <XCircle className="h-4 w-4" />
                            </Button>
                          )}
                          <Button
                            size="sm"
                            variant="ghost"
                            className="text-red-600"
                            onClick={() => confirmDelete({ id: c.id, label: c.subject })}
                            title="Delete"
                          >
                            <Trash2 className="h-4 w-4" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((c) => (
                <div key={c.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <button
                        type="button"
                        onClick={() => setViewing(c)}
                        className="tap-text break-words text-left font-medium text-primary hover:underline"
                      >
                        {c.subject}
                      </button>
                      <p className="text-xs text-muted-foreground">{formatDate(c.created_at)}</p>
                    </div>
                    <div className="shrink-0 text-right">{statusBadge(c.status)}</div>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Staff: <span className="font-medium text-foreground">{c.staff?.name ?? '—'}</span></span>
                    <span className="capitalize">Category: {c.category}</span>
                    <span className="flex items-center gap-1">Priority: {priorityBadge(c.priority)}</span>
                    <span>
                      Reviewer: {c.reviewer?.name ?? '—'}
                      {c.review_comment ? ` · ${c.review_comment}` : ''}
                    </span>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => setViewing(c)}
                      title="View details"
                    >
                      <Eye className="h-4 w-4" />
                    </Button>
                    {c.status !== 'resolved' && (
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-emerald-600"
                        onClick={() => openReview(c, 'resolved')}
                        title="Mark resolved"
                      >
                        <CheckCircle2 className="h-4 w-4" />
                      </Button>
                    )}
                    {c.status === 'open' && (
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => openReview(c, 'acknowledged')}
                        title="Acknowledge"
                      >
                        <ShieldAlert className="h-4 w-4" />
                      </Button>
                    )}
                    {c.status !== 'dismissed' && (
                      <Button
                        size="sm"
                        variant="ghost"
                        className="text-red-600"
                        onClick={() => openReview(c, 'dismissed')}
                        title="Dismiss"
                      >
                        <XCircle className="h-4 w-4" />
                      </Button>
                    )}
                    <Button
                      size="sm"
                      variant="ghost"
                      className="text-red-600"
                      onClick={() => confirmDelete({ id: c.id, label: c.subject })}
                      title="Delete"
                    >
                      <Trash2 className="h-4 w-4" />
                    </Button>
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

      <Dialog open={viewing !== null} onOpenChange={(v) => !v && setViewing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{viewing?.subject}</DialogTitle>
          </DialogHeader>
          {viewing && (
            <div className="space-y-3 text-sm">
              <div className="flex flex-wrap gap-2 text-xs">
                <Badge variant="outline">{formatDate(viewing.created_at)}</Badge>
                <Badge variant="outline" className="capitalize">{viewing.category}</Badge>
                {priorityBadge(viewing.priority)}
                {statusBadge(viewing.status)}
              </div>
              <div className="text-xs text-muted-foreground">
                From <span className="font-medium text-foreground">{viewing.staff?.name ?? '—'}</span>
              </div>
              <div className="rounded-md border bg-muted/30 p-3 whitespace-pre-wrap">
                {viewing.body}
              </div>
              {viewing.review_comment && (
                <div className="space-y-1">
                  <div className="text-xs text-muted-foreground">
                    Admin comment by {viewing.reviewer?.name ?? '—'}:
                  </div>
                  <div className="rounded-md border p-3 text-xs">{viewing.review_comment}</div>
                </div>
              )}
            </div>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={reviewing !== null} onOpenChange={(v) => !v && setReviewing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {reviewing ? REVIEW_LABEL[reviewing.status] : ''}
              {reviewing?.complaint?.staff?.name ? ` — ${reviewing.complaint.staff.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            {reviewing && (
              <div className="text-sm text-muted-foreground">
                <span className="font-medium text-foreground">{reviewing.complaint.subject}</span>{' '}
                · <span className="capitalize">{reviewing.complaint.category}</span>
              </div>
            )}
            <div className="space-y-2">
              <Label>Comment (optional)</Label>
              <Textarea
                rows={3}
                value={reviewComment}
                onChange={(e) => setReviewComment(e.target.value)}
                placeholder="Add a note for internal record"
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setReviewing(null)} disabled={saving}>
                Cancel
              </Button>
              <Button onClick={submitReview} disabled={saving}>
                {saving ? 'Saving...' : reviewing ? REVIEW_LABEL[reviewing.status] : ''}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}
