import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { RefreshCcw, Check, X, Paperclip, Search } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import AttachmentsList from '@/components/AttachmentsList';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import EntryLogDialog from '@/components/EntryLogDialog';
import ExchangePhotoCount from '@/components/dashboard/ExchangePhotoCount';
import ExchangeOrderLog from './ExchangeOrderLog';

interface ExchangeOrder {
  id: string;
  code: string;
  customer_name: string;
  customer_phone: string;
  customer_address: string;
  vendor_name: string;
  notes?: string | null;
  status: 'pending' | 'verified' | 'rejected';
  review_comment?: string | null;
  verified_at?: string | null;
  /** Set when the photo was deleted, 7 days after the entry. */
  photos_deleted_at?: string | null;
  created_at: string;
  vendor_id?: string | null;
  vendor?: { id: string; name: string; phone?: string | null; contact_person?: string | null } | null;
  staff?: { id: string; name: string } | null;
  /** Set on a vendor's copy: the courier's rider isn't in their staff table. */
  rider_name?: string | null;
  verifier?: { id: string; name: string } | null;
  attachments?: Array<{ id: number | string; original_name?: string }>;
}

const STATUS_OPTIONS = [
  { value: 'all', label: 'All statuses' },
  { value: 'pending', label: 'Awaiting check' },
  { value: 'verified', label: 'Verified' },
  { value: 'rejected', label: 'Rejected' },
];

function statusBadge(s: ExchangeOrder['status']) {
  if (s === 'verified') return <Badge variant="default">Verified</Badge>;
  if (s === 'rejected') return <Badge variant="destructive">Rejected</Badge>;
  return <Badge variant="secondary">Awaiting check</Badge>;
}

/**
 * Office view of exchanges riders logged in the field.
 *
 * The rider's photo is the evidence being checked, so it is shown inline on
 * each row rather than behind a click — verifying without seeing it would be
 * rubber-stamping.
 */
export default function ExchangeOrdersPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, isSuperAdmin, companyRole, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canApprove = can('exchange_orders', 'approve');

  const [orders, setOrders] = useState<ExchangeOrder[]>([]);
  const [loading, setLoading] = useState(true);
  const [status, setStatus] = useState('all');
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');
  const [vendor, setVendor] = useState('all');
  const [staffId, setStaffId] = useState('all');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [vendorOptions, setVendorOptions] = useState<string[]>([]);
  const [riderOptions, setRiderOptions] = useState<Array<{ id: string; name: string }>>([]);
  const [reviewerOptions, setReviewerOptions] = useState<Array<{ id: string; name: string }>>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [reviewing, setReviewing] = useState<ExchangeOrder | null>(null);
  const [reviewAction, setReviewAction] = useState<'verify' | 'reject'>('verify');
  const [reviewComment, setReviewComment] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search), 350);
    return () => clearTimeout(t);
  }, [search]);

  useEffect(() => {
    // Wait for the feature set: can() answers false until it loads.
    if (featuresLoading) return;
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, status, debounced, vendor, staffId, from, to, featuresLoading]);

  useEffect(() => {
    if (featuresLoading) return;
    loadFilterOptions();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading]);

  async function loadFilterOptions() {
    try {
      const res = await api.get(`/companies/${companyId}/exchange-orders/filters`);
      setVendorOptions(res.data?.vendors ?? []);
      setRiderOptions(res.data?.riders ?? []);
      setReviewerOptions(res.data?.reviewers ?? []);
    } catch {
      // Filters are a convenience; the list still works without them.
      setVendorOptions([]);
      setRiderOptions([]);
      setReviewerOptions([]);
    }
  }

  async function load() {
    try {
      setLoading(true);
      const params: Record<string, string> = { per_page: '100' };
      if (status !== 'all') params.status = status;
      if (debounced) params.search = debounced;
      if (vendor !== 'all') params.vendor = vendor;
      if (staffId !== 'all') params.staff_id = staffId;
      if (from) params.from = from;
      if (to) params.to = to;
      const res = await api.get(`/companies/${companyId}/exchange-orders`, { params });
      setOrders(res.data?.data ?? []);
      setPage(1);
    } catch {
      toast.error('Failed to load exchange orders');
    } finally {
      setLoading(false);
    }
  }

  function openReview(order: ExchangeOrder, action: 'verify' | 'reject') {
    setReviewing(order);
    setReviewAction(action);
    setReviewComment('');
  }

  async function submitReview() {
    if (!reviewing) return;
    // A rejection without a reason leaves the rider guessing what to fix.
    if (reviewAction === 'reject' && !reviewComment.trim()) {
      toast.error('Say why it was rejected — the rider sees this');
      return;
    }
    try {
      setSaving(true);
      await api.post(
        `/companies/${companyId}/exchange-orders/${reviewing.id}/${reviewAction}`,
        { review_comment: reviewComment.trim() || null },
      );
      toast.success(reviewAction === 'verify' ? 'Verified' : 'Rejected');
      setReviewing(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save the review');
    } finally {
      setSaving(false);
    }
  }

  const counts = useMemo(() => ({
    pending: orders.filter((o) => o.status === 'pending').length,
    verified: orders.filter((o) => o.status === 'verified').length,
    rejected: orders.filter((o) => o.status === 'rejected').length,
  }), [orders]);

  const pageRows = orders.slice((page - 1) * perPage, page * perPage);

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-bold">
          <RefreshCcw className="h-5 w-5" /> Exchange Orders
        </h1>
        <p className="text-sm text-muted-foreground">
          Exchanges logged by riders in the field, with the photo they took
        </p>
      </div>

      {companyId && !featuresLoading && (isSuperAdmin || companyRole === 'company_admin') && (
        <ExchangePhotoCount companyId={companyId} />
      )}

      <Tabs defaultValue="entries" className="space-y-4">
        <TabsList>
          <TabsTrigger value="entries">Entries</TabsTrigger>
          <TabsTrigger value="log">Verify / reject log</TabsTrigger>
        </TabsList>

        <TabsContent value="log" className="space-y-4">
          <ExchangeOrderLog companyId={companyId} reviewers={reviewerOptions} />
        </TabsContent>

        <TabsContent value="entries" className="space-y-4">
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatCard
          title="Awaiting check"
          value={String(counts.pending)}
          icon={<RefreshCcw className="h-4 w-4 text-amber-500" />}
          subtitle="Needs someone to verify"
        />
        <StatCard
          title="Verified"
          value={String(counts.verified)}
          icon={<Check className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Rejected"
          value={String(counts.rejected)}
          icon={<X className="h-4 w-4 text-red-500" />}
        />
      </div>

      <Card>
        <CardHeader className="pb-3">
          <div className="flex flex-wrap items-end gap-2">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-2 top-2.5 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-8"
                placeholder="Code, customer, phone or vendor…"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Combobox
              value={status}
              onChange={setStatus}
              options={STATUS_OPTIONS}
              placeholder="Status"
            />
            {/* Options come from the entries themselves, so these only list
                vendors and riders that have actually logged something. */}
            <Combobox
              value={vendor}
              onChange={setVendor}
              placeholder="Vendor"
              emptyText="No vendors yet"
              options={[
                { value: 'all', label: 'All vendors' },
                ...vendorOptions.map((v) => ({ value: v, label: v })),
              ]}
            />
            <Combobox
              value={staffId}
              onChange={setStaffId}
              placeholder="Rider"
              emptyText="No riders yet"
              options={[
                { value: 'all', label: 'All riders' },
                ...riderOptions.map((r) => ({ value: r.id, label: r.name })),
              ]}
            />
            <div className="flex items-end gap-1">
              <div>
                <Label className="text-xs text-muted-foreground">From</Label>
                <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
              </div>
              <div>
                <Label className="text-xs text-muted-foreground">To</Label>
                <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
              </div>
            </div>
            {(status !== 'all' || vendor !== 'all' || staffId !== 'all' || from || to || search) && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setStatus('all');
                  setVendor('all');
                  setStaffId('all');
                  setFrom('');
                  setTo('');
                  setSearch('');
                }}
              >
                Clear
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent>
          {loading ? (
            <p className="py-10 text-center text-sm text-muted-foreground">Loading…</p>
          ) : orders.length === 0 ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              No exchange orders yet. Riders log these from their app.
            </p>
          ) : (
            <>
              <div className="space-y-3">
                {pageRows.map((o) => (
                  <div key={o.id} className="rounded-lg border p-3">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0 space-y-1">
                        <p className="font-mono text-sm font-semibold">{o.code}</p>
                        <p className="text-sm font-medium">
                          {o.customer_name} · {o.customer_phone}
                        </p>
                        <p className="text-xs text-muted-foreground">{o.customer_address}</p>
                        <p className="text-xs text-muted-foreground">
                          Vendor: <span className="font-medium">{o.vendor_name}</span>
                          {/* Only a linked vendor has contact details worth
                              showing; a typed one is just a name, and saying
                              "not on file" tells the office to add it. */}
                          {o.vendor?.phone && <> · {o.vendor.phone}</>}
                          {!o.vendor_id && (
                            <span className="ml-1 text-amber-600">(not on file)</span>
                          )}
                          {' · '}Logged by {o.staff?.name ?? o.rider_name ?? '—'} on {formatDate(o.created_at)}
                        </p>
                        {o.notes && <p className="text-xs">{o.notes}</p>}
                        {o.review_comment && (
                          <p className="rounded bg-muted px-2 py-1 text-xs">
                            {o.verifier?.name ? `${o.verifier.name}: ` : ''}
                            {o.review_comment}
                          </p>
                        )}
                      </div>
                      <div className="flex shrink-0 flex-col items-end gap-2">
                        {statusBadge(o.status)}
                        {/* Full change history for this one entry — who logged
                            it, who decided it, and anything edited since. */}
                        <EntryLogDialog
                          module="exchange_orders"
                          entryId={o.id}
                          companyId={companyId}
                          label="History"
                        />
                        {o.status === 'pending' && canApprove && (
                          <div className="flex gap-1">
                            <Button size="sm" onClick={() => openReview(o, 'verify')}>
                              <Check className="mr-1 h-4 w-4" /> Verify
                            </Button>
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() => openReview(o, 'reject')}
                            >
                              <X className="mr-1 h-4 w-4" /> Reject
                            </Button>
                          </div>
                        )}
                      </div>
                    </div>

                    <div className="mt-3 border-t pt-2">
                      {(o.attachments?.length ?? 0) > 0 ? (
                        <AttachmentsList
                          entityType="exchange_orders"
                          entityId={o.id}
                          emptyText="The photo has been deleted"
                        />
                      ) : o.photos_deleted_at ? (
                        <p className="flex items-center gap-1 text-xs text-muted-foreground">
                          <Paperclip className="h-3 w-3" /> Photo deleted on{' '}
                          {formatDate(o.photos_deleted_at)}. Photos are kept for 7 days
                        </p>
                      ) : (
                        <p className="flex items-center gap-1 text-xs text-amber-600">
                          <Paperclip className="h-3 w-3" /> No photo attached — verify with care
                        </p>
                      )}
                    </div>
                  </div>
                ))}
              </div>
              <Pagination
                page={page}
                perPage={perPage}
                total={orders.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={!!reviewing} onOpenChange={(v) => !v && setReviewing(null)}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>
              {reviewAction === 'verify' ? 'Verify' : 'Reject'} {reviewing?.code}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            <p className="text-sm text-muted-foreground">
              {reviewing?.customer_name} · {reviewing?.vendor_name}
            </p>
            <div className="space-y-2">
              <Label htmlFor="exo-review">
                Comment {reviewAction === 'reject' && <span className="text-red-500">*</span>}
              </Label>
              <Textarea
                id="exo-review"
                rows={3}
                placeholder={
                  reviewAction === 'reject'
                    ? 'Why is this being rejected? The rider sees this.'
                    : 'Optional note'
                }
                value={reviewComment}
                onChange={(e) => setReviewComment(e.target.value)}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setReviewing(null)}>
                Cancel
              </Button>
              <Button
                onClick={submitReview}
                disabled={saving}
                variant={reviewAction === 'reject' ? 'destructive' : 'default'}
              >
                {saving ? 'Saving…' : reviewAction === 'verify' ? 'Verify' : 'Reject'}
              </Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
