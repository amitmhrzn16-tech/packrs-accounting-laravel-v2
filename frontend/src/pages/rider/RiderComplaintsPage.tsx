import { useEffect, useMemo, useState } from 'react';
import { Plus, MessageSquareWarning } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Combobox } from '@/components/ui/combobox';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Complaint {
  id: string;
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

const CATEGORY_OPTIONS = [
  { value: 'workplace', label: 'Workplace' },
  { value: 'payroll', label: 'Payroll' },
  { value: 'equipment', label: 'Equipment' },
  { value: 'harassment', label: 'Harassment' },
  { value: 'safety', label: 'Safety' },
  { value: 'other', label: 'Other' },
];

const PRIORITY_OPTIONS = [
  { value: 'low', label: 'Low' },
  { value: 'normal', label: 'Normal' },
  { value: 'high', label: 'High' },
];

const emptyForm = {
  subject: '',
  category: 'other',
  priority: 'normal' as 'low' | 'normal' | 'high',
  body: '',
};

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

export default function RiderComplaintsPage() {
  const [rows, setRows] = useState<Complaint[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, []);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get('/rider/complaints', { params: { per_page: 100 } });
      setRows(res.data?.data ?? []);
    } catch {
      toast.error('Failed to load complaints');
    } finally {
      setLoading(false);
    }
  }

  function openNew() {
    setForm({ ...emptyForm });
    setOpen(true);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!form.subject.trim() || !form.body.trim()) {
      toast.error('Subject and details are required');
      return;
    }
    try {
      setSaving(true);
      await api.post('/rider/complaints', {
        subject: form.subject.trim(),
        category: form.category,
        priority: form.priority,
        body: form.body.trim(),
      });
      toast.success('Complaint submitted — admin will review it');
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

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Complaints</h1>
          <p className="text-sm text-muted-foreground">
            Lodge a complaint with your company. Only admins can see your submissions.
          </p>
        </div>
        <Button onClick={openNew}>
          <Plus className="mr-2 h-4 w-4" /> Lodge Complaint
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <MessageSquareWarning className="h-4 w-4" /> My Complaints
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : rows.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No complaints lodged yet.
            </p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Subject</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Priority</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Admin Comment</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pageRows.map((c) => (
                      <tr key={c.id} className="border-b last:border-0 align-top">
                        <td className="py-2 px-3 text-muted-foreground whitespace-nowrap">
                          {formatDate(c.created_at)}
                        </td>
                        <td className="py-2 px-3 font-medium">
                          <div>{c.subject}</div>
                          <div className="text-xs text-muted-foreground line-clamp-2">{c.body}</div>
                        </td>
                        <td className="py-2 px-3 capitalize">{c.category}</td>
                        <td className="py-2 px-3">{priorityBadge(c.priority)}</td>
                        <td className="py-2 px-3">{statusBadge(c.status)}</td>
                        <td className="py-2 px-3 text-xs text-muted-foreground">
                          {c.review_comment || '—'}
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
                        <p className="break-words font-medium">{c.subject}</p>
                        <p className="text-xs text-muted-foreground">{formatDate(c.created_at)}</p>
                      </div>
                      <div className="shrink-0 text-right">{statusBadge(c.status)}</div>
                    </div>
                    <p className="mt-2 break-words text-xs text-muted-foreground line-clamp-3">{c.body}</p>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span className="capitalize">Category: {c.category}</span>
                      <span className="flex items-center gap-1">Priority: {priorityBadge(c.priority)}</span>
                    </div>
                    <div className="mt-2 border-t pt-2 text-xs text-muted-foreground">
                      <span className="font-medium text-foreground">Admin Comment: </span>
                      {c.review_comment || '—'}
                    </div>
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

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Lodge a Complaint</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="space-y-2">
              <Label>Subject</Label>
              <Input
                value={form.subject}
                onChange={(e) => setForm({ ...form, subject: e.target.value })}
                placeholder="Short summary"
                required
                maxLength={255}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Category</Label>
                <Combobox
                  value={form.category}
                  onChange={(v) => setForm({ ...form, category: v })}
                  options={CATEGORY_OPTIONS}
                />
              </div>
              <div className="space-y-2">
                <Label>Priority</Label>
                <Combobox
                  value={form.priority}
                  onChange={(v) => setForm({ ...form, priority: v as typeof form.priority })}
                  options={PRIORITY_OPTIONS}
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Details</Label>
              <Textarea
                value={form.body}
                onChange={(e) => setForm({ ...form, body: e.target.value })}
                placeholder="Describe what happened, when, and anyone involved."
                rows={5}
                required
                maxLength={5000}
              />
              <p className="text-xs text-muted-foreground">
                Only your company's admins can see this complaint.
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Submitting...' : 'Submit'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
