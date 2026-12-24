import { useEffect, useMemo, useState } from 'react';
import { Plus, CalendarOff } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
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

interface Leave {
  id: string;
  start_date: string;
  end_date: string;
  leave_type: string;
  reason?: string | null;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
  is_half_day?: boolean;
  half_day_period?: 'first_half' | 'second_half' | null;
  days_count?: number | string;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyForm = {
  start_date: today(),
  end_date: today(),
  leave_type: 'personal',
  reason: '',
  is_half_day: false,
  half_day_period: 'first_half' as 'first_half' | 'second_half',
};

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function RiderLeavesPage() {
  const [rows, setRows] = useState<Leave[]>([]);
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
      const res = await api.get('/rider/leave-requests', { params: { per_page: 100 } });
      setRows(res.data?.data ?? []);
    } catch {
      toast.error('Failed to load leave requests');
    } finally {
      setLoading(false);
    }
  }

  function openNew() {
    setForm({ ...emptyForm, start_date: today(), end_date: today() });
    setPendingFiles([]);
    setOpen(true);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (form.end_date < form.start_date) {
      toast.error('End date must be on or after start date');
      return;
    }
    if (form.is_half_day && form.start_date !== form.end_date) {
      toast.error('Half-day leave must be a single date');
      return;
    }
    try {
      setSaving(true);
      const payload = {
        start_date: form.start_date,
        end_date: form.end_date,
        leave_type: form.leave_type,
        reason: form.reason || null,
        is_half_day: form.is_half_day,
        half_day_period: form.is_half_day ? form.half_day_period : null,
      };
      const res = await api.post('/rider/leave-requests', payload);
      const savedId = res.data?.id;
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('leave_requests', savedId, pendingFiles, '/rider');
        } catch {
          toast.error('Submitted but some attachments failed to upload');
        }
      }
      toast.success('Leave request submitted');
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
          <h1 className="text-2xl font-bold">Leave Requests</h1>
          <p className="text-sm text-muted-foreground">
            Request a day off and track approval status here.
          </p>
        </div>
        <Button onClick={openNew}>
          <Plus className="mr-2 h-4 w-4" /> New Request
        </Button>
      </div>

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
          ) : rows.length === 0 ? (
            <EmptyState title="No leave requests yet">A request you send shows here with the office’s answer.</EmptyState>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">From</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">To</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Days</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reason</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Comment</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pageRows.map((l) => (
                      <tr key={l.id} className="border-b last:border-0">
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
                        <td className="py-2 px-3 text-muted-foreground">{l.days_count ?? '—'}</td>
                        <td className="py-2 px-3 text-xs text-muted-foreground">{l.reason || '—'}</td>
                        <td className="py-2 px-3">{statusBadge(l.status)}</td>
                        <td className="py-2 px-3 text-xs text-muted-foreground">{l.review_comment || '—'}</td>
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
                        <p className="break-words font-medium capitalize">
                          {l.leave_type}
                          {l.is_half_day && (
                            <Badge variant="outline" className="ml-2">
                              ½ {l.half_day_period === 'second_half' ? 'PM' : 'AM'}
                            </Badge>
                          )}
                        </p>
                        <p className="text-xs text-muted-foreground">
                          {formatDate(l.start_date)} → {formatDate(l.end_date)}
                        </p>
                      </div>
                      <div className="shrink-0 text-right">{statusBadge(l.status)}</div>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>From: {formatDate(l.start_date)}</span>
                      <span>To: {formatDate(l.end_date)}</span>
                      <span>Days: {l.days_count ?? '—'}</span>
                    </div>
                    <div className="mt-2 flex flex-col gap-1 text-xs text-muted-foreground">
                      <span>Reason: {l.reason || '—'}</span>
                      <span>Comment: {l.review_comment || '—'}</span>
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
            <DialogTitle>New Leave Request</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Start Date</Label>
                <Input
                  type="date"
                  value={form.start_date}
                  onChange={(e) => setForm({ ...form, start_date: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>End Date</Label>
                <Input
                  type="date"
                  value={form.end_date}
                  onChange={(e) => setForm({ ...form, end_date: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Leave Type</Label>
              <Combobox
                value={form.leave_type}
                onChange={(v) => setForm({ ...form, leave_type: v })}
                options={[
                  { value: 'personal', label: 'Personal' },
                  { value: 'sick', label: 'Sick' },
                  { value: 'emergency', label: 'Emergency' },
                  { value: 'other', label: 'Other' },
                ]}
              />
            </div>
            <div className="rounded-md border p-3">
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={form.is_half_day}
                  onChange={(e) =>
                    setForm({
                      ...form,
                      is_half_day: e.target.checked,
                      end_date: e.target.checked ? form.start_date : form.end_date,
                    })
                  }
                />
                Half day only
              </label>
              {form.is_half_day && (
                <div className="mt-2 flex items-center gap-3 text-xs">
                  <label className="flex items-center gap-1">
                    <input
                      type="radio"
                      name="half_period"
                      checked={form.half_day_period === 'first_half'}
                      onChange={() => setForm({ ...form, half_day_period: 'first_half' })}
                    />
                    First half (AM)
                  </label>
                  <label className="flex items-center gap-1">
                    <input
                      type="radio"
                      name="half_period"
                      checked={form.half_day_period === 'second_half'}
                      onChange={() => setForm({ ...form, half_day_period: 'second_half' })}
                    />
                    Second half (PM)
                  </label>
                </div>
              )}
            </div>
            <div className="space-y-2">
              <Label>Reason</Label>
              <Textarea
                value={form.reason}
                onChange={(e) => setForm({ ...form, reason: e.target.value })}
                placeholder="Why do you need this leave?"
                rows={3}
              />
            </div>
            <div className="space-y-2">
              <Label>Attachments</Label>
              <AttachmentsInput
                entityType="leave_requests"
                apiBase="/rider"
                entityId={null}
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Submitting...' : 'Submit Request'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
