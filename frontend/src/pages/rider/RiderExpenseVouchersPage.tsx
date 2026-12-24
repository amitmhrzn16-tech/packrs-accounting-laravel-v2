import { useEffect, useMemo, useState } from 'react';
import { Plus, ReceiptText, Printer } from 'lucide-react';
import { toast } from 'sonner';
import { isoDay } from '@/lib/riderParcels';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { aboveUsualText, type UsualCheck } from '@/lib/riderUsual';
import { useAuth } from '@/contexts/AuthContext';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import {
  ParticularsEditor,
  type ParticularLine,
  type VoucherPreset,
} from '@/components/VoucherParticularsEditor';
import ExpenseVoucherPrint, { type PrintableVoucher } from '@/components/ExpenseVoucherPrint';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';

interface Voucher extends PrintableVoucher {
  id: string;
  usual_check?: UsualCheck | null;
}

const today = () => isoDay(new Date());

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

/**
 * Where a pending voucher has got to.
 *
 * A request now passes a check before anybody can approve it, and a rider
 * watching an unchanged "pending" for two days has no way to tell a queue from
 * a problem. A failed check is the one that matters: it is waiting on them.
 */
function verificationNote(v: Voucher): { text: string; tone: string } | null {
  if (v.status !== 'pending') return null;
  if (v.verification_status === 'failed') {
    return {
      text: v.verification_note
        ? `Sent back: ${v.verification_note}`
        : 'Sent back — this needs correcting before it can be approved.',
      tone: 'text-red-700',
    };
  }
  if (v.verification_status === 'verified') {
    return { text: 'Checked — waiting for approval.', tone: 'text-muted-foreground' };
  }
  return { text: 'Waiting to be checked.', tone: 'text-muted-foreground' };
}

/**
 * A rider asking for money they have spent, or are about to.
 *
 * Nothing here moves any: a voucher is a request until somebody in the office
 * approves it, which is when it becomes an expense. The rider's own slip
 * prints the same as the office copy, so both sides hold the same piece of
 * paper.
 */
export default function RiderExpenseVouchersPage() {
  const { user } = useAuth();
  const [rows, setRows] = useState<Voucher[]>([]);
  const [presets, setPresets] = useState<VoucherPreset[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [open, setOpen] = useState(false);
  const [date, setDate] = useState(today());
  const [notes, setNotes] = useState('');
  const [lines, setLines] = useState<ParticularLine[]>([{ label: '', amount: '' }]);
  const [parcels, setParcels] = useState<number | null>(null);
  /** Set when the server said the claim is above the day's limit. */
  const [overLimit, setOverLimit] = useState<string | null>(null);
  const [reason, setReason] = useState('');
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [printing, setPrinting] = useState<Voucher | null>(null);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    load();
  }, []);

  // A particular paid by the parcel is worth a different amount every day.
  useEffect(() => {
    let current = true;
    api
      .get('/rider/expense-voucher-presets', { params: { date } })
      .then((res) => {
        if (!current) return;
        const next: VoucherPreset[] = res.data?.data ?? [];
        setPresets(next);
        setParcels(res.data?.parcels ?? null);
        setLines((ls) =>
          ls.map((l) => {
            const p = next.find((x) => x.per_parcel && x.label.toLowerCase() === l.label.trim().toLowerCase());
            return p ? { ...l, amount: String(p.amount ?? '') } : l;
          }),
        );
      })
      .catch(() => {});
    return () => {
      current = false;
    };
  }, [date]);

  async function load() {
    try {
      setLoading(true);
      const vouchers = await api.get('/rider/expense-vouchers', { params: { per_page: 100 } });
      setRows(vouchers.data?.data ?? []);
    } catch {
      toast.error('Failed to load vouchers');
    } finally {
      setLoading(false);
    }
  }

  function openNew() {
    setDate(today());
    setNotes('');
    setLines([{ label: '', amount: '' }]);
    setPendingFiles([]);
    setOverLimit(null);
    setReason('');
    setOpen(true);
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    const particulars = lines
      .filter((l) => l.label.trim() && (parseFloat(l.amount) || 0) > 0)
      .map((l) => ({ label: l.label.trim(), amount: parseFloat(l.amount) }));

    if (particulars.length === 0) {
      toast.error('Add at least one particular with an amount');
      return;
    }

    try {
      setSaving(true);
      const res = await api.post('/rider/expense-vouchers', {
        date,
        particulars,
        notes: notes || null,
        above_usual_reason: reason.trim(),
      });
      const savedId = res.data?.id;
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('expense_vouchers', savedId, pendingFiles, '/rider');
        } catch {
          toast.error('Submitted, but the receipt failed to upload');
        }
      }
      const above = aboveUsualText(res.data?.usual_check);
      if (above) {
        toast.warning(`Sent. This is above your usual (${above}), so an admin has to approve it.`);
      } else {
        toast.success('Voucher sent for approval');
      }
      setOpen(false);
      setPage(1);
      await load();
    } catch (err: any) {
      if (err?.response?.data?.needs_reason) {
        setOverLimit(err.response.data.message);
        return;
      }
      toast.error(err?.response?.data?.message || 'Failed to submit');
    } finally {
      setSaving(false);
    }
  }

  const pageRows = useMemo(
    () => rows.slice((page - 1) * perPage, page * perPage),
    [rows, page, perPage],
  );

  const pendingTotal = rows
    .filter((r) => r.status === 'pending')
    .reduce((sum, r) => sum + Number(r.amount), 0);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Expense Vouchers</h1>
          <p className="text-sm text-muted-foreground">
            Ask for money you have spent on the job. The office approves it before anything is paid.
          </p>
        </div>
        <Button onClick={openNew}>
          <Plus className="mr-2 h-4 w-4" /> New
        </Button>
      </div>

      {pendingTotal > 0 && (
        <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          {formatCurrency(pendingTotal)} is waiting for approval.
        </div>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ReceiptText className="h-4 w-4" /> My vouchers
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-16 animate-pulse rounded-md bg-muted" />
              ))}
            </div>
          ) : rows.length === 0 ? (
            <EmptyState title="No vouchers yet">Tap New when you spend on the job.</EmptyState>
          ) : (
            <>
              <div className="space-y-2">
                {pageRows.map((v) => (
                  <div key={v.id} className="rounded-lg border p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="font-medium">
                          {(v.particulars ?? []).map((l) => l.label).join(', ') || '—'}
                        </p>
                        <p className="text-xs text-muted-foreground">
                          {v.voucher_no ? `${v.voucher_no} · ` : ''}
                          {v.date ? formatDate(v.date) : '—'}
                        </p>
                        {v.status === 'rejected' && v.rejection_reason && (
                          <p className="mt-1 text-xs text-red-700">{v.rejection_reason}</p>
                        )}
                        {(() => {
                          const note = verificationNote(v);
                          return note ? (
                            <p className={`mt-1 text-xs ${note.tone}`}>{note.text}</p>
                          ) : null;
                        })()}
                        {v.status === 'pending' && v.usual_check?.above_usual && (
                          <p className="mt-1 text-xs text-amber-800">
                            Above your usual: {aboveUsualText(v.usual_check)}. An admin has to approve it.
                          </p>
                        )}
                      </div>
                      <div className="flex shrink-0 flex-col items-end gap-1">
                        <span className="font-semibold tabular-nums">
                          {formatCurrency(Number(v.amount))}
                        </span>
                        {statusBadge(v.status)}
                        <Button
                          variant="ghost"
                          size="sm"
                          className="h-10 sm:h-7 px-2 text-xs"
                          onClick={() => setPrinting(v)}
                        >
                          <Printer className="mr-1 h-3 w-3" /> Slip
                        </Button>
                      </div>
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
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
          <DialogHeader>
            <DialogTitle>New Expense Voucher</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="space-y-2">
              <Label>Date</Label>
              <Input
                type="date"
                value={date}
                onChange={(e) => setDate(e.target.value)}
                required
              />
            </div>

            <ParticularsEditor lines={lines} presets={presets} onChange={setLines} />
            {parcels !== null && (
              <p className="text-xs text-muted-foreground">
                The DMS shows {parcels} {parcels === 1 ? 'parcel' : 'parcels'} delivered on this date.
              </p>
            )}

            {overLimit && (
              <div className="space-y-2 rounded-md border border-amber-200 bg-amber-50 p-3">
                <p className="text-sm text-amber-900">{overLimit}</p>
                <Label htmlFor="above-reason">Reason</Label>
                <Textarea
                  id="above-reason"
                  rows={2}
                  maxLength={500}
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                  placeholder="Why it is more this time"
                />
              </div>
            )}

            <div className="space-y-2">
              <Label>Note</Label>
              <Textarea
                rows={2}
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
                placeholder="Anything the office should know"
              />
            </div>

            <div className="space-y-2">
              <Label>Receipt</Label>
              <AttachmentsInput
                entityType="expense_vouchers"
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
                apiBase="/rider"
              />
            </div>

            <div className="flex justify-end gap-2 border-t pt-3">
              <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Sending...' : 'Send for approval'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {printing && (
        <ExpenseVoucherPrint
          voucher={{ ...printing, staff_name: printing.staff_name ?? user?.name ?? null }}
          companyName={(user as any)?.company_name ?? null}
          onClose={() => setPrinting(null)}
        />
      )}
    </div>
  );
}
