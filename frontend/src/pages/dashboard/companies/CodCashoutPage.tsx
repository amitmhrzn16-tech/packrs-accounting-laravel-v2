import { useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { FileText, Plus, Trash2, Truck, AlertCircle, X, CalendarDays, CheckCircle2, ChevronLeft, ChevronRight } from 'lucide-react';
import EntryActionsSheet from '@/components/EntryActionsSheet';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { pendingNetParams } from '@/lib/pendingNet';
import { listForDates, localDay, localDaysAgo, thisMonth } from '@/lib/codDates';
import { formatCurrency, formatDate } from '@/lib/utils';
import { chargeLines, chargeTotal, dueChoices, dueKind, figures, heldOn, invoiceNumbers, readyLines, warning, type ChargeLine, type DmsInvoice, type DueKind, type PaymentSchedule } from '@/lib/cashoutInvoices';
import { ExtraCharges } from '@/components/cashouts/ExtraCharges';
import { FromInvoicesCard } from '@/components/cashouts/FromInvoicesCard';
import { VendorBillsCard } from '@/components/cashouts/VendorBillsCard';
import { InvoiceDialog } from '@/components/cashouts/InvoiceDialog';
import { InvoiceNumberField } from '@/components/cashouts/InvoiceNumberField';
import { PaymentDays } from '@/components/cashouts/PaymentDays';
import { HoldsCard } from '@/components/cashouts/HoldsCard';
import { ReadyToInvoice } from '@/components/cashouts/ReadyToInvoice';
import { StatCard } from '@/components/dashboard/StatCard';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import { Combobox } from '@/components/ui/combobox';
import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Pagination } from '@/components/dashboard/Pagination';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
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
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { LoadingRows } from '@/components/ui/loading-rows';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

interface CodCashout {
  id: string;
  vendor_name: string;
  staff_id?: string | null;
  staff?: { id: string; name: string } | null;
  date: string;
  total_cod_payment: number;
  commission: number;
  inside_valley_charges: number;
  outside_valley_charges: number;
  banking_charges: number;
  cancellation_charges: number;
  additional_charges: number;
  additional_charges_label?: string;
  /** Each extra charge with its reason. Older entries have only the total above. */
  extra_charges?: { label: string; amount: number }[] | null;
  /** The DMS invoices this pays, once they have been read. */
  dms_invoices?: DmsInvoice[];
  /** COD kept back from it, held still or released since. */
  holds?: { id: string; amount: number; reason: string }[];
  cashout_amount: number;
  /** Derived by the server: cashout_amount, or collection less charges when
      a DMS-drafted settlement has no cashout_amount yet. */
  net_payable?: number;
  payment_method?: string;
  payment_lines?: { payment_method: string; amount: number }[] | null;
  reference_no?: string;
  description?: string;
  status?: 'pending' | 'completed';
}

type PaymentLine = { payment_method: string; amount: string };

const today = () => localDay();

const emptyForm = {
  vendor_name: '',
  staff_id: '',
  date: today(),
  total_cod_payment: '',
  commission: '0',
  inside_valley_charges: '0',
  outside_valley_charges: '0',
  banking_charges: '0',
  cancellation_charges: '0',
  extra_charges: [] as ChargeLine[],
  payment_method: 'bank',
  payment_lines: [] as PaymentLine[],
  reference_no: '',
  description: '',
};

interface VendorOption {
  id: string;
  name: string;
}

interface StaffOption {
  id: string;
  name: string;
}

interface DueVendor {
  /** Null for a shop the DMS invoices that has no vendor record here. */
  vendor_id: string | null;
  name: string;
  phone?: string | null;
  /** Why they're due today: an invoice, a weekly arrangement, an instalment. */
  reasons: string[];
  scheduled_amount?: number | null;
  payment_method?: string | null;
  paid_today?: boolean;
  cashout_status?: string | null;
  paid_amount?: number | null;
  /** Its usual day, with no DMS invoice yet, so there is no amount to pay. */
  expected?: boolean;
  invoice_numbers?: string[];
  cashout_id?: string | null;
  due_on?: string;
}

interface MirrorRow {
  id: string;
  date: string | null;
  vendor_name: string;
  reference_no?: string | null;
  status: string;
  portal?: string | null;
  mirrored: boolean;
  reason: string;
}

interface MirrorStatus {
  data: MirrorRow[];
  summary: { checked: number; posted: number; not_posted: number; reasons: Record<string, number> };
}

interface PaymentCalendar {
  date: string;
  weekday: string;
  is_today: boolean;
  data: DueVendor[];
  week: { date: string; weekday: string; count: number }[];
  /** Whether the due days come from the DMS's invoices, and a cashout needs one. */
  from_invoices?: boolean;
  invoice_required?: boolean;
  schedule?: PaymentSchedule;
}

const dueKey = (v: DueVendor) => `${v.name}:${v.invoice_numbers?.join('/') ?? ''}`;

/**
 * No local "today" here on purpose.
 *
 * The app runs UTC while Nepal is UTC+5:45, so from about 18:15 local the two
 * are on different dates — and cashout dates are compared server-side. A
 * browser-computed today would have "who am I paying today" quietly showing
 * tomorrow's list for the last six hours of every day. An empty date asks the
 * server, and whatever it answers becomes the selection.
 */
const ASK_SERVER = '';

/**
 * Where a cashout has got to.
 *
 * The list showed the money and the method but never the state, so a settlement
 * waiting to be approved looked exactly like one already paid — and Approve and
 * Reject live inside a row's actions, which nobody opens on a row that looks
 * finished.
 */
function StatusBadge({ status }: { status?: string }) {
  const s = (status ?? 'pending').toLowerCase();
  const done = s === 'approved' || s === 'completed' || s === 'paid';
  const refused = s === 'rejected' || s === 'cancelled';

  return (
    <Badge
      variant={done ? 'default' : refused ? 'destructive' : 'secondary'}
      className="capitalize"
    >
      {refused ? 'rejected' : s}
    </Badge>
  );
}

/** Opens the DMS invoice a cashout pays, and says so when the two do not agree. */
function InvoiceLink({ cashout, onOpen }: { cashout: CodCashout; onOpen: () => void }) {
  const numbers = invoiceNumbers(cashout.reference_no);
  if (numbers.length === 0) return null;
  const wrong = warning(cashout);

  return (
    <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs font-normal">
      <button type="button" className="tap-text inline-flex items-center gap-1 text-primary hover:underline" onClick={onOpen}>
        <FileText className="h-3.5 w-3.5" /> Invoice {numbers.join(', ')}
      </button>
      {wrong && <Badge variant="warning">{wrong}</Badge>}
    </span>
  );
}

/** How far back these screens open on. Widen with the date filter. */
const DEFAULT_WINDOW_DAYS = 90;

export default function CodCashoutPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { labelFor: pmLabel } = usePaymentMethods(companyId);

  // What each method actually holds. The save is refused when a payout
  // exceeds it, and until now that was the first anyone heard of a shortfall —
  // after filling the whole form. Showing it next to the method turns a
  // rejection into a choice made before typing the amount.
  // What of these settlements has reached this company's own books. The card
  // above shows what the courier charged; the Expenses page shows what posted.
  // They answer different questions, and a gap between two big numbers reads as
  // lost money unless something says otherwise.
  // What has not arrived yet. The reconciliation below answers "where did the
  // charges go"; this answers the question before it — how much of my money is
  // still out there, and with whom.
  const [codPosition, setCodPosition] = useState<{
    in_transit: { parcels: number; cod: number };
    collected: { parcels: number; cod: number };
    settled_to_you: number;
    awaiting_settlement: number;
    still_to_reach_you?: number;
    /** The earliest parcel held: every figure here covers that date onward. */
    since?: string | null;
    last_synced_at: string | null;
  } | null>(null);

  const [reconciliation, setReconciliation] = useState<{
    charges: { all: number; completed: number; not_settled_yet: number };
    counts: { all: number; completed: number; not_settled_yet: number };
    posted: { expense: number; income: number };
    unexplained: number;
  } | null>(null);

  const [methodBalances, setMethodBalances] = useState<Record<string, number>>({});
  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}/payment-methods/balances`)
      .then((res) => {
        const rows = Array.isArray(res.data) ? res.data : (res.data?.data ?? []);
        const map: Record<string, number> = {};
        for (const r of rows) map[String(r.key)] = Number(r.balance ?? r.available ?? 0);
        setMethodBalances(map);
      })
      .catch(() => setMethodBalances({}));
  }, [companyId]);

  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const [cashouts, setCashouts] = useState<CodCashout[]>([]);
  const [calendarDate, setCalendarDate] = useState<string>(ASK_SERVER);
  const [isVendorPortal, setIsVendorPortal] = useState(false);
  const [mirror, setMirror] = useState<MirrorStatus | null>(null);
  const [mirrorOpen, setMirrorOpen] = useState(false);
  const [calendar, setCalendar] = useState<PaymentCalendar | null>(null);
  const [calendarLoading, setCalendarLoading] = useState(false);
  const [view, setView] = useState('cashouts');
  const [dueShown, setDueShown] = useState<'all' | DueKind>('all');
  const [vendors, setVendors] = useState<VendorOption[]>([]);
  const [staffList, setStaffList] = useState<StaffOption[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [invoiceOf, setInvoiceOf] = useState<CodCashout | null>(null);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [splitMode, setSplitMode] = useState(false);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [vendorFilter, setVendorFilter] = useState<string>('all');
  const [staffFilter, setStaffFilter] = useState<string>('all');
  /*
   * Opens on a window instead of the whole history.
   *
   * With no dates set, the page asked for every cashout this company has ever
   * made, a hundred rows per request, one request after another — and did it
   * again after every approval. On a few thousand settlements that is most of a
   * minute of sequential round trips before anything appears.
   *
   * Nothing is lost by it: anything still awaiting approval is fetched
   * separately with no date bound (see loadData), so a cashout left pending
   * since last year still shows up on the screen whose job is to approve it.
   * Once somebody picks dates, only those days are listed, and what waits on
   * other days is counted in a line above the list.
   */
  const [openingDate] = useState<string>(() => localDaysAgo(DEFAULT_WINDOW_DAYS));
  const [startDate, setStartDate] = useState<string>(openingDate);
  const [endDate, setEndDate] = useState<string>('');
  const [waitingElsewhere, setWaitingElsewhere] = useState(0);
  // Which load is the newest. A slow answer for the dates before must not land on top of it.
  const loadNumber = useRef(0);
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [paymentMethodFilter, setPaymentMethodFilter] = useState<string>('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    if (companyId) loadPerspective();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  useEffect(() => {
    if (companyId) loadCalendar(calendarDate);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, calendarDate]);

  useEffect(() => {
    // Wait for the grants: `can()` is false while they're in flight, so loading
    // now would decide "no staff module" before anyone had said.
    if (featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, vendorFilter, staffFilter, startDate, endDate, statusFilter, paymentMethodFilter, featuresLoading]);

  useEffect(() => {
    if (!companyId || !isVendorPortal) return;
    const params: Record<string, string> = {};
    if (startDate) params.start_date = startDate;
    if (endDate) params.end_date = endDate;
    api
      .get(`/companies/${companyId}/cod-cashouts/ledger-reconciliation`, { params })
      .then((res) => setReconciliation(res.data))
      .catch(() => setReconciliation(null));
  }, [companyId, isVendorPortal, startDate, endDate]);

  useEffect(() => {
    if (!companyId || !isVendorPortal) return;
    api
      .get(`/companies/${companyId}/dms-sync/cod-position`)
      .then((res) => setCodPosition(res.data))
      // A portal with no DMS link has nothing in flight to report, which is not
      // an error worth showing anybody.
      .catch(() => setCodPosition(null));
  }, [companyId, isVendorPortal]);

  useEffect(() => {
    setPage(1);
  }, [vendorFilter, staffFilter, startDate, endDate, statusFilter, paymentMethodFilter, perPage]);

  /**
   * A vendor receives cashouts; it does not create them. The rows here are
   * copies of the courier's own settlements, rewritten from their record on
   * every save — so one entered on this side would either be overwritten or
   * sit in the vendor's books describing money nobody paid.
   */
  async function loadPerspective() {
    try {
      const res = await api.get(`/companies/${companyId}`);
      const data = res.data?.data ?? res.data;
      setIsVendorPortal(Boolean(data?.is_vendor_portal));
    } catch {
      // Leave it false: hiding the button wrongly is worse than showing it.
    }
  }

  /**
   * Why each settlement did or didn't reach its vendor's books.
   *
   * Every guard in the mirror ends by writing nothing and saying nothing, so
   * "the vendor's income isn't showing" had no answer on any screen. Loaded
   * on demand: it is a diagnostic, not part of the page's job.
   */
  async function loadMirror() {
    try {
      const res = await api.get(`/companies/${companyId}/cod-cashouts/mirror-status`, {
        params: { limit: 200 },
      });
      setMirror(res.data);
    } catch {
      setMirror(null);
    }
  }

  async function loadCalendar(date: string) {
    try {
      setCalendarLoading(true);
      const res = await api.get(`/companies/${companyId}/cod-cashouts/payment-calendar`, {
        params: date ? { date } : {},
      });
      setCalendar(res.data);
      // Adopt the server's answer, so the picker and the arrows work off the
      // same date the list was built from.
      if (!date && res.data?.date) setCalendarDate(res.data.date);
    } catch {
      // A failed calendar must not take the cashout list down with it — the
      // page's actual job still works without knowing who is due.
      setCalendar(null);
    } finally {
      setCalendarLoading(false);
    }
  }

  function shiftCalendar(days: number) {
    const from = calendarDate || calendar?.date;
    if (!from) return;
    const d = new Date(`${from}T00:00:00`);
    d.setDate(d.getDate() + days);
    setCalendarDate(d.toLocaleDateString('en-CA'));
  }

  async function loadData() {
    const mine = ++loadNumber.current;
    try {
      setIsLoading(true);
      const params: Record<string, string> = {};
      if (vendorFilter !== 'all') params.vendor_name = vendorFilter;
      if (staffFilter !== 'all') params.staff_id = staffFilter;
      if (startDate) params.start_date = startDate;
      if (endDate) params.end_date = endDate;
      if (statusFilter !== 'all') params.status = statusFilter;
      if (paymentMethodFilter !== 'all') params.payment_method = paymentMethodFilter;

      /*
       * The pending safety net below carries every filter except the dates.
       *
       * It used to carry none of them, which defeated the whole filter bar:
       * a vendor filter narrowed the windowed list and then every pending
       * cashout of every other vendor was merged straight back in. The vendor
       * filter looked the most broken because vendor is the one people filter
       * by, but staff, payment method and status were all going the same way.
       *
       * Only the date window is bypassed, and only because that window is a
       * default this page chose rather than something somebody asked for —
       * which is the entire reason for fetching pending separately. A filter
       * somebody set by hand is a question, and answering a different one is
       * not a safety net.
       */
      const pendingParams = pendingNetParams(params);

      // Vendor list still loads unfiltered for the form dropdown + filter dropdown.
      const [allVendors, allStaff, allCashouts, pendingAnyDate] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/vendors`).catch(() => [] as any[]),
        // Riders are the courier's. A vendor portal has the module switched
        // off, so asking for them is a guaranteed 404 in their console every
        // time the page loads — the catch swallowed it, which is why it went
        // unnoticed rather than being harmless.
        can('staff', 'view')
          ? fetchAllPages<any>(`/companies/${companyId}/staff/options`).catch(() => [] as any[])
          : Promise.resolve([] as any[]),
        // Deliberately NOT caught. The two above are: a vendor portal has no
        // staff module and a 404 there is expected. This one is the page. A
        // swallowed failure here set the table to zero rows and said nothing,
        // so every reason the request can fail — a rejected filter, an expired
        // session, the server being down — arrived looking identical to "no
        // cashouts match", and a date range was the likeliest thing to blame.
        fetchAllPages<any>(`/companies/${companyId}/cod-cashouts`, { ...params, with_invoices: '1' }),
        // Everything still awaiting approval, whatever its date. This is what
        // makes the window above safe: narrowing the view must never be able to
        // hide something somebody still has to act on, and a settlement left
        // pending since last year is exactly that. Cheap — pending is a small
        // slice — and skipped when the filters already ask for one status.
        statusFilter === 'all'
          ? fetchAllPages<any>(`/companies/${companyId}/cod-cashouts`, { ...pendingParams, with_invoices: '1' })
              .catch(() => [] as any[])
          : Promise.resolve([] as any[]),
      ]);

      if (mine !== loadNumber.current) return;

      const pickedByHand = startDate !== openingDate || endDate !== '';
      const { rows, elsewhere } = listForDates<any>(allCashouts, pendingAnyDate, pickedByHand);
      setCashouts(rows);
      setWaitingElsewhere(elsewhere);
      setVendors(
        allVendors.map((v: any) => ({ id: String(v.id), name: v.name })),
      );
      setStaffList(
        allStaff
          .filter((s: any) => s.is_active !== false)
          .map((s: any) => ({ id: String(s.id), name: s.name })),
      );
    } catch (err: any) {
      if (mine !== loadNumber.current) return;
      // Laravel puts the useful sentence in `message`, and names the offending
      // field in `errors` — "the end date must be after or equal to start
      // date" is worth reading, and is what a backwards range produces.
      const detail = Object.values(err?.response?.data?.errors ?? {})
        .flat()
        .join(' ');

      toast.error(
        detail || err?.response?.data?.message || err?.userMessage
          || 'Failed to load COD cashouts',
      );
    } finally {
      if (mine === loadNumber.current) setIsLoading(false);
    }
  }

  /** One made a moment ago. The list on the page may not have it yet. */
  async function openCashout(id: string) {
    try {
      const { data } = await api.get(`/companies/${companyId}/cod-cashouts/${id}`);
      openEdit(data);
    } catch {
      setView('cashouts');
    }
  }

  /** The entries, and who is still due after them. */
  async function reload() {
    loadCalendar(calendarDate);
    await loadData();
  }

  const pageRows = useMemo(
    () => cashouts.slice((page - 1) * perPage, page * perPage),
    [cashouts, page, perPage],
  );

  const filtersActive =
    vendorFilter !== 'all' || staffFilter !== 'all' || statusFilter !== 'all' || paymentMethodFilter !== 'all' || !!startDate || !!endDate;

  function openCreate() {
    setEditingId(null);
    setForm({ ...emptyForm, date: today() });
    setSplitMode(false);
    setPendingFiles([]);
    setModalOpen(true);
  }

  /**
   * Start a cashout for somebody the calendar says is due, with the vendor and
   * the day already filled in. The point of the list is that it is a to-do —
   * making the operator retype the name they just read is how it stops being
   * used.
   */
  function openCreateFor(v: DueVendor) {
    // Its cashout is already here, waiting for a payment method.
    const made = v.cashout_id && cashouts.find((c) => c.id === v.cashout_id);
    if (made) {
      openEdit(made);
      return;
    }
    setEditingId(null);
    setForm({
      ...emptyForm,
      date: calendarDate || calendar?.date || '',
      vendor_name: v.name,
      reference_no: v.invoice_numbers?.join('/') ?? '',
      ...(v.payment_method ? { payment_method: v.payment_method } : {}),
    });
    setSplitMode(false);
    setPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(c: CodCashout) {
    setEditingId(c.id);
    setPendingFiles([]);
    const lines = Array.isArray(c.payment_lines) ? c.payment_lines : [];
    setSplitMode(lines.length > 0);
    setForm({
      vendor_name: c.vendor_name,
      staff_id: c.staff_id || '',
      date: c.date?.split('T')[0] ?? today(),
      total_cod_payment: String(c.total_cod_payment),
      commission: String(c.commission ?? 0),
      inside_valley_charges: String(c.inside_valley_charges ?? 0),
      outside_valley_charges: String(c.outside_valley_charges ?? 0),
      banking_charges: String(c.banking_charges ?? 0),
      cancellation_charges: String(c.cancellation_charges ?? 0),
      extra_charges: chargeLines(c),
      // Empty until somebody says how it was paid, as on one filled in from an
      // invoice. A guess here would be saved as if somebody had chosen it.
      payment_method: c.payment_method === 'mixed' ? 'bank' : c.payment_method || '',
      payment_lines: lines.map((l) => ({
        payment_method: l.payment_method,
        amount: String(l.amount),
      })),
      reference_no: c.reference_no || '',
      description: c.description || '',
    });
    setModalOpen(true);
  }

  const num = (s: string) => parseFloat(s) || 0;

  function updateLine(i: number, key: keyof PaymentLine, val: string) {
    setForm((f) => ({
      ...f,
      payment_lines: f.payment_lines.map((l, idx) => (idx === i ? { ...l, [key]: val } : l)),
    }));
  }

  function addLine() {
    setForm((f) => ({
      ...f,
      payment_lines: [...f.payment_lines, { payment_method: 'bank', amount: '' }],
    }));
  }

  function removeLine(i: number) {
    setForm((f) => ({ ...f, payment_lines: f.payment_lines.filter((_, idx) => idx !== i) }));
  }
  const totalCharges =
    // Commission belongs here with the rest. Leaving it out did not just
    // under-report the column: `netCashout` is what gets saved as the amount
    // paid, so editing a settlement that had commission wrote back a figure
    // too high by exactly that commission.
    num(form.commission) +
    num(form.inside_valley_charges) +
    num(form.outside_valley_charges) +
    num(form.banking_charges) +
    num(form.cancellation_charges) +
    chargeTotal(form.extra_charges);
  const netCashout = num(form.total_cod_payment) - totalCharges;
  const balanceNote = (methodKey: string, needed: number) => {
    const have = methodBalances[methodKey];
    if (have === undefined) return null;
    const short = needed > have + 0.001;
    return (
      <p className={short ? 'text-xs font-medium text-red-600' : 'text-xs text-muted-foreground'}>
        {pmLabel(methodKey)} holds {formatCurrency(have)}
        {short ? ` — ${formatCurrency(needed - have)} short of this payout` : ''}
      </p>
    );
  };

  const allocated = form.payment_lines.reduce((s, l) => s + num(l.amount), 0);
  const allocationRemaining = netCashout - allocated;
  const allocationOk = Math.abs(allocationRemaining) < 0.01;

  function toggleSplit() {
    if (!splitMode) {
      // Seed the split with the current single method and the full net amount.
      setForm((f) => ({
        ...f,
        payment_lines: [
          { payment_method: f.payment_method || 'bank', amount: netCashout ? String(netCashout) : '' },
        ],
      }));
      setSplitMode(true);
    } else {
      setForm((f) => ({
        ...f,
        payment_method: f.payment_lines[0]?.payment_method || f.payment_method || 'bank',
      }));
      setSplitMode(false);
    }
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.vendor_name || !form.total_cod_payment) {
      toast.error('Vendor name and COD payment amount are required');
      return;
    }

    const extra = readyLines(form.extra_charges);
    if (extra.problem) {
      toast.error(extra.problem);
      return;
    }

    let paymentMethod: string | null = form.payment_method || null;
    let paymentLines: { payment_method: string; amount: number }[] | null = null;
    if (splitMode) {
      const lines = form.payment_lines
        .filter((l) => l.payment_method && num(l.amount) > 0)
        .map((l) => ({ payment_method: l.payment_method, amount: num(l.amount) }));
      if (lines.length === 0) {
        toast.error('Add at least one payment method with an amount');
        return;
      }
      const sum = lines.reduce((s, l) => s + l.amount, 0);
      if (Math.abs(sum - netCashout) > 0.01) {
        toast.error('Payment method amounts must add up to the net cashout to vendor');
        return;
      }
      paymentLines = lines;
      paymentMethod = lines.length === 1 ? lines[0].payment_method : 'mixed';
    }

    try {
      setSaving(true);
      const payload = {
        vendor_name: form.vendor_name,
        staff_id: form.staff_id || null,
        date: form.date,
        collection_amount: num(form.total_cod_payment),
        total_cod_payment: num(form.total_cod_payment),
        commission: num(form.commission),
        inside_valley_charges: num(form.inside_valley_charges),
        outside_valley_charges: num(form.outside_valley_charges),
        banking_charges: num(form.banking_charges),
        cancellation_charges: num(form.cancellation_charges),
        extra_charges: extra.lines,
        cashout_amount: netCashout,
        payment_method: paymentMethod,
        payment_lines: paymentLines,
        reference_no: form.reference_no || null,
        description: form.description || null,
      };
      let savedId: string;
      if (editingId) {
        await api.put(`/companies/${companyId}/cod-cashouts/${editingId}`, payload);
        savedId = editingId;
        toast.success('Cashout updated');
      } else {
        const res = await api.post(`/companies/${companyId}/cod-cashouts`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        setPage(1);
        toast.success('Cashout created');
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('cod_cashouts', savedId, pendingFiles);
        } catch {
          toast.error('Cashout saved but some attachments failed to upload');
        }
      }
      setPendingFiles([]);
      setModalOpen(false);
      await reload();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/cod-cashouts/${id}`, { data: { reason } });
      toast.success('Deleted');
      await reload();
    } catch {
      toast.error('Failed to delete');
    }
  });

  const chargesByCategory = cashouts.reduce(
    (acc, c) => ({
      commission: acc.commission + Number(c.commission ?? 0),
      inside: acc.inside + Number(c.inside_valley_charges ?? 0),
      outside: acc.outside + Number(c.outside_valley_charges ?? 0),
      banking: acc.banking + Number(c.banking_charges ?? 0),
      cancellation: acc.cancellation + Number(c.cancellation_charges ?? 0),
      additional: acc.additional + Number(c.additional_charges ?? 0),
    }),
    { commission: 0, inside: 0, outside: 0, banking: 0, cancellation: 0, additional: 0 }
  );
  // Every COD deduction. Revenue to the courier that kept them; a cost to the
  // vendor they were kept from — same number, opposite sign, so the labels
  // above are driven by which side is looking.
  // Matches ReportController::profitLoss exactly (all six buckets).
  const earnedCharges =
    chargesByCategory.commission +
    chargesByCategory.inside +
    chargesByCategory.outside +
    chargesByCategory.banking +
    chargesByCategory.cancellation +
    chargesByCategory.additional;

  const totals = cashouts.reduce(
    (acc, c) => ({
      cod: acc.cod + Number(c.total_cod_payment ?? 0),
      cashout: acc.cashout + Number(c.net_payable ?? c.cashout_amount ?? 0),
    }),
    { cod: 0, cashout: 0 }
  );

  // "Total Cashout" must reflect money actually disbursed — only completed
  // (approved) entries. Pending cashouts haven't left the account yet, so
  // they're summed separately and shown as a "pending" note, not folded into
  // the cashed-out total.
  const cashoutCompleted = cashouts.reduce(
    (s, c) => (c.status === 'completed' ? s + Number(c.net_payable ?? c.cashout_amount ?? 0) : s),
    0
  );
  const cashoutPending = cashouts.reduce(
    (s, c) => (c.status === 'pending' || c.status == null ? s + Number(c.net_payable ?? c.cashout_amount ?? 0) : s),
    0
  );

  /**
   * Approve / Reject follow the grant, which is what Settings → Permissions
   * ticks and what the route enforces. The sheet used to offer them on the
   * strength of the member's role alone, so anyone whose COD Cashout grants
   * stopped short of Approve — every vendor portal login, and any admin the
   * module was hand-ticked for before Approve was a separate action — was
   * shown a button that answered 403.
   *
   * Withholding the URLs is what hides them: the sheet renders each button
   * only when it has somewhere to send it.
   */
  const canApproveCashouts = can('cod_cashout', 'approve');

  const approvalUrls = (id: string | number) =>
    canApproveCashouts
      ? {
          approveUrl: `/companies/${companyId}/cod-cashouts/${id}/approve`,
          rejectUrl: `/companies/${companyId}/cod-cashouts/${id}/reject`,
        }
      : { approveUrl: undefined, rejectUrl: undefined };

  // A cashout made before this, with a bank reference on it, keeps its old field.
  const editing = editingId ? cashouts.find((c) => c.id === editingId) : undefined;
  const needsInvoice = Boolean(calendar?.invoice_required) && (!editing || invoiceNumbers(editing.reference_no).length > 0);
  const toPay = (calendar?.data ?? []).filter((v) => !v.expected && !v.paid_today);
  const late = toPay.filter((v) => dueKind(v, calendar!.date) === 'late').length;
  const choices = calendar ? dueChoices(calendar.data, calendar.date) : [];
  // Another day may have none of the kind picked. It then shows them all.
  const shownKind = choices.some((c) => c.value === dueShown) ? dueShown : 'all';
  // Invoices are made in the DMS that the cashouts are filled from.
  const canInvoice = !isVendorPortal && Boolean(calendar?.from_invoices);
  const dueRows = (calendar?.data ?? []).filter((v) => shownKind === 'all' || dueKind(v, calendar!.date) === shownKind);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">COD Cashout</h1>
          <p className="text-sm text-muted-foreground">
            Track COD payments released to vendors with detailed charge breakdown
          </p>
        </div>
        {!isVendorPortal && (
          <Button onClick={openCreate}>
            <Plus className="mr-2 h-4 w-4" /> New Cashout
          </Button>
        )}
      </div>

      <Tabs value={view} onValueChange={setView}>
        <TabsList aria-label="COD cashout pages">
          <TabsTrigger value="cashouts">Cashouts</TabsTrigger>
          <TabsTrigger value="due">Payments due{toPay.length > 0 && calendar?.is_today ? ` (${toPay.length})` : ''}</TabsTrigger>
          {canInvoice && <TabsTrigger value="ready">Ready to invoice</TabsTrigger>}
        </TabsList>

        {canInvoice && companyId && (
          <TabsContent value="ready">
            <ReadyToInvoice
              companyId={companyId}
              canSwitch={canApproveCashouts}
              canAdd={can('cod_cashout', 'add')}
              onChanged={reload}
              onOpenCashout={openCashout}
            />
          </TabsContent>
        )}

        <TabsContent value="due" className="space-y-6">
      <Card>
        <CardHeader className="pb-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="min-w-0">
              <CardTitle className="text-base">
                <span className="flex flex-wrap items-center gap-2">
                  <CalendarDays className="h-4 w-4 shrink-0 text-gray-400" />
                  Vendor payments due
                  {calendar?.is_today ? (
                    <Badge>Today</Badge>
                  ) : (
                    calendar && <Badge variant="secondary">{formatDate(calendar.date)}</Badge>
                  )}
                </span>
              </CardTitle>
              {calendar && (
                <p className="mt-1 text-sm text-muted-foreground">
                  {toPay.length > 0 ? (
                    <>
                      {toPay.length} to pay, <span className="tabular-nums">{formatCurrency(toPay.reduce((sum, v) => sum + Number(v.scheduled_amount ?? 0), 0))}</span>
                      {late > 0 && `, ${late} late`}
                    </>
                  ) : 'Nothing to pay'}
                </p>
              )}
            </div>
            <div className="flex items-center gap-2">
              <Button size="sm" variant="outline" onClick={() => shiftCalendar(-1)} title="Previous day">
                <ChevronLeft className="h-4 w-4" />
              </Button>
              <Input
                type="date"
                value={calendarDate || calendar?.date || ''}
                onChange={(e) => setCalendarDate(e.target.value || ASK_SERVER)}
                className="h-9 w-[10.5rem]"
              />
              <Button size="sm" variant="outline" onClick={() => shiftCalendar(1)} title="Next day">
                <ChevronRight className="h-4 w-4" />
              </Button>
              {calendar && !calendar.is_today && (
                <Button size="sm" variant="ghost" onClick={() => setCalendarDate(ASK_SERVER)}>
                  Today
                </Button>
              )}
            </div>
          </div>
        </CardHeader>
        <CardContent className="space-y-3">
          {/* A week from the selected day, so somebody can look ahead without
              a request per day. */}
          {calendar?.week && (
            <div className="grid grid-cols-7 overflow-hidden rounded-md border sm:max-w-xl">
              {calendar.week.map((d) => {
                const active = d.date === (calendarDate || calendar?.date);
                return (
                  <button
                    key={d.date}
                    type="button"
                    onClick={() => setCalendarDate(d.date)}
                    aria-pressed={active}
                    className={`border-l px-1 py-2.5 text-xs transition-colors first:border-l-0 ${
                      active ? 'bg-primary/10 font-medium' : 'hover:bg-muted/50'
                    }`}
                  >
                    <span className="block">{d.weekday}</span>
                    <span className={`block ${d.count ? 'text-primary font-semibold' : 'text-muted-foreground'}`}>
                      {d.count || '—'}
                    </span>
                  </button>
                );
              })}
            </div>
          )}

          {calendar && choices.length > 2 && (
            <Select value={shownKind} onValueChange={(v) => setDueShown(v as typeof dueShown)}>
              <SelectTrigger className="sm:w-48" aria-label="Which payments to show"><SelectValue /></SelectTrigger>
              <SelectContent>
                {choices.map((c) => <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>)}
              </SelectContent>
            </Select>
          )}

          {calendarLoading ? (
            <LoadingRows />
          ) : !calendar?.data?.length ? (
            <p className="text-sm text-muted-foreground">
              No vendor payments scheduled for {calendar ? formatDate(calendar.date) : 'this day'}.{' '}
              {calendar?.from_invoices
                ? 'A payment shows here when the DMS makes its invoice.'
                : 'Payment days are set per vendor on the Vendors / Clients page.'}
            </p>
          ) : (
            <>
            <div className="hidden overflow-x-auto sm:block">
              <table className="w-full text-sm">
                <thead className="text-xs text-muted-foreground">
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-medium">Vendor</th>
                    <th className="py-2 px-3 text-left font-medium">Why</th>
                    <th className="py-2 px-3 text-right font-medium">Scheduled</th>
                    <th className="py-2 px-3 text-left font-medium">Status</th>
                    <th className="py-2 px-3" />
                  </tr>
                </thead>
                <tbody>
                  {dueRows.map((v) => (
                    <tr key={dueKey(v)} className="border-b last:border-0">
                      <td className="py-2 px-3">
                        <span className="font-medium">{v.name}</span>
                        {v.phone && <span className="block text-xs text-muted-foreground">{v.phone}</span>}
                      </td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{v.reasons.join(' · ')}</td>
                      <td className="py-2 px-3 text-right tabular-nums">
                        {v.scheduled_amount ? formatCurrency(v.scheduled_amount) : '—'}
                      </td>
                      <td className="py-2 px-3">
                        {v.paid_today ? (
                          <span className="inline-flex items-center gap-1 text-emerald-600 text-xs">
                            <CheckCircle2 className="h-3.5 w-3.5" />
                            Paid {v.paid_amount ? formatCurrency(v.paid_amount) : ''}
                          </span>
                        ) : v.expected ? (
                          <span className="text-xs text-muted-foreground">Expected, no invoice yet</span>
                        ) : dueKind(v, calendar.date) === 'late' ? (
                          <Badge variant="destructive">Late</Badge>
                        ) : v.cashout_status ? (
                          <Badge variant="secondary">{v.cashout_status}</Badge>
                        ) : (
                          <Badge variant="outline">Due</Badge>
                        )}
                      </td>
                      <td className="py-2 px-3 text-right">
                        {/* Same reason the New Cashout button is gone here: it
                            opens the create form, which a vendor has no use for. */}
                        {!v.paid_today && !v.expected && !isVendorPortal && (
                          <Button size="sm" variant="outline" onClick={() => openCreateFor(v)}>
                            Pay
                          </Button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <ul className="divide-y sm:hidden">
              {dueRows.map((v) => (
                <li key={dueKey(v)} className="flex items-center justify-between gap-3 py-3">
                  <div className="min-w-0">
                    <p className="break-words text-sm font-medium">{v.name}</p>
                    <p className="text-xs text-muted-foreground">
                      {v.phone && `${v.phone} · `}
                      {v.reasons.join(' · ')}
                    </p>
                    <p className="mt-0.5 text-sm tabular-nums">
                      {v.scheduled_amount ? formatCurrency(v.scheduled_amount) : '—'}
                    </p>
                  </div>
                  <div className="flex shrink-0 flex-col items-end gap-1.5">
                    {v.paid_today ? (
                      <>
                        <Badge>Paid</Badge>
                        {v.paid_amount ? (
                          <span className="text-xs tabular-nums text-muted-foreground">{formatCurrency(v.paid_amount)}</span>
                        ) : null}
                      </>
                    ) : (
                      <>
                        {v.expected ? (
                          <span className="text-xs text-muted-foreground">No invoice yet</span>
                        ) : dueKind(v, calendar.date) === 'late' ? (
                          <Badge variant="destructive">Late</Badge>
                        ) : (
                          <Badge variant="outline">{v.cashout_status || 'Due'}</Badge>
                        )}
                        {!v.expected && !isVendorPortal && (
                          <Button size="sm" variant="outline" onClick={() => openCreateFor(v)}>
                            Pay
                          </Button>
                        )}
                      </>
                    )}
                  </div>
                </li>
              ))}
            </ul>
            </>
          )}
          {calendar?.from_invoices && calendar.schedule && <PaymentDays schedule={calendar.schedule} />}
        </CardContent>
      </Card>

      {!isVendorPortal && companyId && (
        <HoldsCard companyId={companyId} canEdit={can('cod_cashout', 'edit')} refresh={cashouts} onChanged={reload} />
      )}
        </TabsContent>

        <TabsContent value="cashouts" className="space-y-6">
      {!isVendorPortal && companyId && (
        <FromInvoicesCard
          companyId={companyId}
          vendors={vendors.map((v) => v.name)}
          canSwitch={canApproveCashouts}
          canEdit={can('cod_cashout', 'edit')}
          canAdd={can('cod_cashout', 'add')}
          onChanged={reload}
        />
      )}

      {!isVendorPortal && companyId && (
        <VendorBillsCard
          companyId={companyId}
          canSwitch={canApproveCashouts}
          canAdd={can('cod_cashout', 'add')}
          canEdit={can('cod_cashout', 'edit')}
          canDelete={can('cod_cashout', 'delete')}
          refresh={cashouts}
          onChanged={reload}
        />
      )}

      {/* Courier side only: it explains what reached the vendors' books, which
          is not a question a vendor asks about their own. */}
      {!isVendorPortal && (
        <Card>
          <CardHeader className="pb-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <CardTitle className="text-base">Vendor portal posting</CardTitle>
              <Button
                size="sm"
                variant="outline"
                onClick={() => {
                  setMirrorOpen((o) => !o);
                  if (!mirror) loadMirror();
                }}
              >
                {mirrorOpen ? 'Hide' : 'Why isn’t a vendor seeing this?'}
              </Button>
            </div>
          </CardHeader>
          {mirrorOpen && (
            <CardContent className="space-y-3">
              {!mirror ? (
                <p className="text-sm text-muted-foreground">Checking…</p>
              ) : (
                <>
                  <p className="text-sm">
                    <span className="font-medium">{mirror.summary.posted}</span> of{' '}
                    {mirror.summary.checked} recent settlements reached a vendor&apos;s books.
                  </p>
                  <div className="space-y-1 text-sm">
                    {Object.entries(mirror.summary.reasons).map(([reason, count]) => (
                      <div key={reason} className="flex items-start gap-2 border-b py-1.5 last:border-0">
                        <Badge variant={reason === 'Posted.' ? 'default' : 'secondary'}>{count}</Badge>
                        <span className={reason === 'Posted.' ? '' : 'text-muted-foreground'}>{reason}</span>
                      </div>
                    ))}
                  </div>
                  {mirror.data.filter((r) => !r.mirrored).length > 0 && (
                    <div className="overflow-x-auto">
                      <table className="w-full text-xs">
                        <thead className="text-muted-foreground">
                          <tr className="border-b">
                            <th className="py-1.5 px-2 text-left font-medium">Date</th>
                            <th className="py-1.5 px-2 text-left font-medium">Vendor</th>
                            <th className="py-1.5 px-2 text-left font-medium">Reference</th>
                            <th className="py-1.5 px-2 text-left font-medium">Why not</th>
                          </tr>
                        </thead>
                        <tbody>
                          {mirror.data.filter((r) => !r.mirrored).slice(0, 25).map((r) => (
                            <tr key={r.id} className="border-b last:border-0">
                              <td className="py-1.5 px-2 whitespace-nowrap">{r.date ? formatDate(r.date) : '—'}</td>
                              <td className="py-1.5 px-2">{r.vendor_name}</td>
                              <td className="py-1.5 px-2">{r.reference_no || '—'}</td>
                              <td className="py-1.5 px-2 text-muted-foreground">{r.reason}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </>
              )}
            </CardContent>
          )}
        </Card>
      )}

      {isVendorPortal && codPosition && (
        <Card>
          <CardHeader className="pb-3">
            <CardTitle className="text-base">COD still to reach you</CardTitle>
          </CardHeader>
          <CardContent className="space-y-2 text-sm">
            <div className="flex items-center justify-between">
              <span className="text-muted-foreground">
                Out for delivery ({codPosition.in_transit.parcels}) — not collected yet
              </span>
              <span className="tabular-nums">{formatCurrency(codPosition.in_transit.cod)}</span>
            </div>
            <div className="flex items-center justify-between">
              <span className="text-muted-foreground">
                Delivered ({codPosition.collected.parcels}) — collected by the courier
              </span>
              <span className="tabular-nums">{formatCurrency(codPosition.collected.cod)}</span>
            </div>
            <div className="flex items-center justify-between">
              <span className="text-muted-foreground">
                Already settled to you
                {codPosition.since ? ` — since ${codPosition.since}` : ''}
              </span>
              <span className="tabular-nums">{formatCurrency(codPosition.settled_to_you)}</span>
            </div>
            <div className="flex items-center justify-between border-t pt-2">
              <span className="text-muted-foreground">
                Courier is holding — collected, not yet paid over
              </span>
              <span className="tabular-nums">{formatCurrency(codPosition.awaiting_settlement)}</span>
            </div>
            {/* The card's own question. Money on a bike has not reached the
                shop either, so the outstanding total is both halves. */}
            <div className="flex items-center justify-between border-t pt-2 font-semibold">
              <span>Still to reach you</span>
              <span className="tabular-nums">
                {formatCurrency(
                  codPosition.still_to_reach_you
                    ?? codPosition.in_transit.cod + codPosition.awaiting_settlement,
                )}
              </span>
            </div>
            {codPosition.since && (
              // Both halves of that total cover the same period, and saying
              // which one stops it reading as an all-time figure.
              <p className="text-xs text-muted-foreground">
                Counting parcels and settlements from {codPosition.since} onward.
              </p>
            )}
            {codPosition.last_synced_at && (
              <p className="pt-1 text-xs text-muted-foreground">
                From the courier's system, refreshed hourly. Last read{' '}
                {new Date(codPosition.last_synced_at).toLocaleString()}.
              </p>
            )}
          </CardContent>
        </Card>
      )}

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Total COD Payment" value={formatCurrency(totals.cod)} icon={<Truck className="h-4 w-4 text-blue-500" />} />
        <StatCard
          title="Total Cashout"
          value={formatCurrency(cashoutCompleted)}
          subtitle={cashoutPending > 0 ? `+ ${formatCurrency(cashoutPending)} pending` : undefined}
          icon={<Truck className="h-4 w-4 text-emerald-500" />}
        />
        {/* The same figure, opposite sides of the trade: the courier earned
            it, the shop paid it. */}
        <StatCard
          title={isVendorPortal ? 'Total Charges Paid' : 'Total Charges Earned'}
          value={formatCurrency(earnedCharges)}
          icon={<Truck className="h-4 w-4 text-orange-500" />}
        />
        <StatCard title="Total Entries" value={String(cashouts.length)} icon={<Truck className="h-4 w-4 text-purple-500" />} />
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">
            {isVendorPortal ? 'Courier Charges by Category' : 'Charges Earned by Category'}
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-x-6 gap-y-4 text-sm md:grid-cols-3 xl:grid-cols-6">
            {[
              { label: 'Commission', value: chargesByCategory.commission },
              { label: 'Inside Valley', value: chargesByCategory.inside },
              { label: 'Outside Valley', value: chargesByCategory.outside },
              { label: 'Banking', value: chargesByCategory.banking },
              { label: 'Cancellation', value: chargesByCategory.cancellation },
              { label: 'Additional', value: chargesByCategory.additional },
            ].map((c) => (
              <div key={c.label}>
                <p className="text-xs text-muted-foreground">{c.label}</p>
                <p className="mt-0.5 text-base font-semibold tabular-nums">
                  {formatCurrency(c.value)}
                </p>
              </div>
            ))}
          </div>
          <div className="mt-4 flex items-baseline justify-between gap-4 border-t pt-3">
            <span className="text-sm text-muted-foreground">
              {/* The same figures mean opposite things on the two sides: the
                  courier earned them, the vendor paid them. Saying "earned…
                  income" on a shop's screen contradicts its own P&L. */}
              {isVendorPortal
                ? 'Charges the courier kept out of your collections'
                : 'Earned charges (counted as income in P&L)'}
            </span>
            <span className="shrink-0 text-base font-semibold tabular-nums">
              {formatCurrency(earnedCharges)}
            </span>
          </div>

          {isVendorPortal && reconciliation && (
            <div className="mt-3 space-y-1 rounded-md border bg-muted/40 px-3 py-2 text-sm">
              <p className="font-semibold">What of this has reached your books</p>
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">
                  On settled cashouts ({reconciliation.counts.completed})
                </span>
                <span className="tabular-nums">{formatCurrency(reconciliation.charges.completed)}</span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">
                  Not settled yet ({reconciliation.counts.not_settled_yet}) — posts nothing until paid
                </span>
                <span className="tabular-nums">{formatCurrency(reconciliation.charges.not_settled_yet)}</span>
              </div>
              <div className="flex items-center justify-between border-t pt-1 font-medium">
                <span>Posted to your expenses</span>
                <span className="tabular-nums">{formatCurrency(reconciliation.posted.expense)}</span>
              </div>
              {Math.abs(reconciliation.unexplained) > 0.01 && (
                <p className="pt-1 text-xs font-medium text-amber-700">
                  {formatCurrency(Math.abs(reconciliation.unexplained))} of settled charges
                  {reconciliation.unexplained > 0 ? ' has not posted' : ' posted more than these settlements charged'}
                  . A receipt you have already approved is left as it was, so a later correction by
                  the courier does not appear here.
                </p>
              )}
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardContent className="grid grid-cols-2 items-end gap-3 pt-4 sm:flex sm:flex-wrap sm:pt-5">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Vendor</Label>
            <Combobox
              value={vendorFilter}
              onChange={setVendorFilter}
              placeholder="Search vendor…"
              className="sm:w-56"
              options={[
                { value: 'all', label: 'All vendors' },
                ...vendors.map((v) => ({ value: v.name, label: v.name })),
              ]}
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Rider</Label>
            <Select value={staffFilter} onValueChange={setStaffFilter}>
              <SelectTrigger className="sm:w-44"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All riders</SelectItem>
                {staffList.map((s) => (
                  <SelectItem key={s.id} value={s.id}>{s.name}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Status</Label>
            <Select value={statusFilter} onValueChange={setStatusFilter}>
              <SelectTrigger className="sm:w-36"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="completed">Completed</SelectItem>
                <SelectItem value="cancelled">Rejected</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Payment method</Label>
            <PaymentMethodSelect
              companyId={companyId}
              value={paymentMethodFilter}
              onChange={setPaymentMethodFilter}
              includeAll
              allLabel="All methods"
              className="sm:w-44"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From date</Label>
            <Input
              type="date"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
              className="sm:w-40"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To date</Label>
            <Input
              type="date"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
              className="sm:w-40"
            />
          </div>
          <div className="flex items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const t = today();
                setStartDate(t);
                setEndDate(t);
              }}
            >
              Today
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                const month = thisMonth();
                setStartDate(month.from);
                setEndDate(month.to);
              }}
            >
              This month
            </Button>
            {filtersActive && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => {
                  setVendorFilter('all');
                  setStaffFilter('all');
                  setStatusFilter('all');
                  setPaymentMethodFilter('all');
                  setStartDate('');
                  setEndDate('');
                }}
              >
                <X className="mr-1 h-3.5 w-3.5" /> Clear
              </Button>
            )}
          </div>
          <div className="text-xs text-muted-foreground sm:ml-auto">
            {filtersActive
              ? `${cashouts.length} match${cashouts.length === 1 ? '' : 'es'}`
              : `${cashouts.length} total`}
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Truck className="h-4 w-4" /> COD Cashout Entries
          </CardTitle>
        </CardHeader>
        <CardContent>
          {!isLoading && waitingElsewhere > 0 && (
            <p className="mb-3 text-sm text-muted-foreground">
              {waitingElsewhere} more wait{waitingElsewhere === 1 ? 's' : ''} for approval on other dates, not counted here.{' '}
              <button
                type="button"
                className="tap-text text-primary hover:underline"
                onClick={() => {
                  setStatusFilter('pending');
                  setStartDate('');
                  setEndDate('');
                }}
              >
                Show all waiting
              </button>
            </p>
          )}
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : cashouts.length === 0 ? (
            <EmptyState
              title="No COD cashouts recorded yet"
              action={
                <Button onClick={openCreate}>
                  <Plus className="mr-2 h-4 w-4" /> Record First Cashout
                </Button>
              }
            />
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Vendor</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Rider</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD Payment</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Charges</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Net Cashout</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Method</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((c) => {
                    const charges =
                      Number(c.commission ?? 0) +
                      Number(c.inside_valley_charges ?? 0) +
                      Number(c.outside_valley_charges ?? 0) +
                      Number(c.banking_charges ?? 0) +
                      Number(c.cancellation_charges ?? 0) +
                      Number(c.additional_charges ?? 0);
                    return (
                      <tr key={c.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">
                          {c.vendor_name}
                          {!isVendorPortal && <InvoiceLink cashout={c} onOpen={() => setInvoiceOf(c)} />}
                        </td>
                        <td className="py-3 px-3 text-muted-foreground">{c.staff?.name || '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{formatDate(c.date)}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(c.total_cod_payment))}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(charges)}</td>
                        <td className="py-3 px-3 text-right font-semibold">
                          {formatCurrency(Number(c.net_payable ?? c.cashout_amount))}
                        </td>
                        <td className="py-3 px-3">
                          <span className="capitalize">{c.payment_method ? pmLabel(c.payment_method) : <span className="normal-case text-muted-foreground">Not chosen</span>}</span>
                        </td>
                        <td className="py-3 px-3">
                          <StatusBadge status={c.status} />
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end items-center gap-1">
                            <EntryActionsSheet
                              title={`COD Cashout — ${c.vendor_name} (${formatDate(c.date)})`}
                              entryId={c.id}
                              companyId={companyId}
                              module="cod_cashouts"
                              status={c.status}
                              {...approvalUrls(c.id)}
                              onChanged={reload}
                              onEdit={isVendorPortal ? undefined : () => openEdit(c)}
                              details={[
                                { label: 'Vendor', value: c.vendor_name },
                                { label: 'Rider', value: c.staff?.name || '—' },
                                { label: 'Date', value: formatDate(c.date) },
                                { label: 'COD Payment', value: formatCurrency(Number(c.total_cod_payment)) },
                                { label: 'Charges', value: formatCurrency(charges) },
                                ...chargeLines(c).map((l) => ({ label: l.label, value: formatCurrency(Number(l.amount)) })),
                                { label: 'Net Cashout', value: formatCurrency(Number(c.net_payable ?? c.cashout_amount)) },
                                { label: 'Method', value: pmLabel(c.payment_method) },
                                { label: 'Reference', value: c.reference_no || '—' },
                                { label: 'Description', value: c.description || '—' },
                              ]}
                            />
                            {!isVendorPortal && (
                            <Button aria-label="Delete"
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => confirmDelete({ id: c.id, label: `${c.vendor_name} — ${formatCurrency(Number(c.net_payable ?? c.cashout_amount ?? 0))}` })}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
                <tfoot>
                  <tr className="border-t-2 bg-muted/40 font-semibold">
                    <td className="py-3 px-3" colSpan={3}>
                      Total — {cashouts.length} {cashouts.length === 1 ? 'entry' : 'entries'}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(cashouts.reduce((s, c) => s + Number(c.total_cod_payment ?? 0), 0))}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(
                        cashouts.reduce(
                          (s, c) =>
                            s +
                            Number(c.commission ?? 0) +
                      Number(c.inside_valley_charges ?? 0) +
                            Number(c.outside_valley_charges ?? 0) +
                            Number(c.banking_charges ?? 0) +
                            Number(c.cancellation_charges ?? 0) +
                            Number(c.additional_charges ?? 0),
                          0
                        )
                      )}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {formatCurrency(cashoutCompleted)}
                      {cashoutPending > 0 && (
                        <span className="block text-[10px] font-normal text-muted-foreground">
                          +{formatCurrency(cashoutPending)} pending
                        </span>
                      )}
                    </td>
                    <td className="py-3 px-3" colSpan={2} />
                  </tr>
                </tfoot>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((c) => {
                const charges =
                  Number(c.commission ?? 0) +
                      Number(c.inside_valley_charges ?? 0) +
                  Number(c.outside_valley_charges ?? 0) +
                  Number(c.banking_charges ?? 0) +
                  Number(c.cancellation_charges ?? 0) +
                  Number(c.additional_charges ?? 0);
                return (
                  <div key={c.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{c.vendor_name}</p>
                        <p className="text-xs text-muted-foreground">
                          {formatDate(c.date)}
                          {c.staff?.name ? ` · ${c.staff.name}` : ''}
                        </p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(Number(c.net_payable ?? c.cashout_amount))}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>COD Payment: {formatCurrency(Number(c.total_cod_payment))}</span>
                      <span>Charges: {formatCurrency(charges)}</span>
                      <span className="flex items-center gap-1">
                        Method:{' '}
                        <span className="capitalize">{c.payment_method ? pmLabel(c.payment_method) : <span className="normal-case text-muted-foreground">Not chosen</span>}</span>
                      </span>
                      <StatusBadge status={c.status} />
                    </div>
                    {!isVendorPortal && <InvoiceLink cashout={c} onOpen={() => setInvoiceOf(c)} />}
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <EntryActionsSheet
                        title={`COD Cashout — ${c.vendor_name} (${formatDate(c.date)})`}
                        entryId={c.id}
                        companyId={companyId}
                        module="cod_cashouts"
                        status={c.status}
                        {...approvalUrls(c.id)}
                        onChanged={reload}
                        onEdit={isVendorPortal ? undefined : () => openEdit(c)}
                        details={[
                          { label: 'Vendor', value: c.vendor_name },
                          { label: 'Rider', value: c.staff?.name || '—' },
                          { label: 'Date', value: formatDate(c.date) },
                          { label: 'COD Payment', value: formatCurrency(Number(c.total_cod_payment)) },
                          { label: 'Charges', value: formatCurrency(charges) },
                                ...chargeLines(c).map((l) => ({ label: l.label, value: formatCurrency(Number(l.amount)) })),
                          { label: 'Net Cashout', value: formatCurrency(Number(c.net_payable ?? c.cashout_amount)) },
                          { label: 'Method', value: pmLabel(c.payment_method) },
                          { label: 'Reference', value: c.reference_no || '—' },
                          { label: 'Description', value: c.description || '—' },
                        ]}
                      />
                      {!isVendorPortal && (
                        <Button aria-label="Delete"
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => confirmDelete({ id: c.id, label: `${c.vendor_name} — ${formatCurrency(Number(c.net_payable ?? c.cashout_amount ?? 0))}` })}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                    </div>
                  </div>
                );
              })}
              <div className="rounded-lg border-2 bg-muted/40 p-3">
                <div className="flex items-start justify-between gap-3">
                  <p className="font-semibold">
                    Total — {cashouts.length} {cashouts.length === 1 ? 'entry' : 'entries'}
                  </p>
                  <p className="shrink-0 text-right font-semibold tabular-nums">
                    {formatCurrency(cashoutCompleted)}
                    {cashoutPending > 0 && (
                      <span className="block text-[10px] font-normal text-muted-foreground">
                        +{formatCurrency(cashoutPending)} pending
                      </span>
                    )}
                  </p>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                  <span>
                    COD Payment:{' '}
                    {formatCurrency(cashouts.reduce((s, c) => s + Number(c.total_cod_payment ?? 0), 0))}
                  </span>
                  <span className="text-orange-700">
                    Charges:{' '}
                    {formatCurrency(
                      cashouts.reduce(
                        (s, c) =>
                          s +
                          Number(c.commission ?? 0) +
                      Number(c.inside_valley_charges ?? 0) +
                          Number(c.outside_valley_charges ?? 0) +
                          Number(c.banking_charges ?? 0) +
                          Number(c.cancellation_charges ?? 0) +
                          Number(c.additional_charges ?? 0),
                        0
                      )
                    )}
                  </span>
                </div>
              </div>
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={cashouts.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>

        </TabsContent>
      </Tabs>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Cashout' : 'Record COD Cashout'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            {needsInvoice && companyId && (
              <InvoiceNumberField
                companyId={companyId}
                value={form.reference_no}
                vendor={form.vendor_name}
                autoFill={!editingId && !form.total_cod_payment}
                has={[num(form.total_cod_payment), num(form.inside_valley_charges), num(form.outside_valley_charges)]}
                onChange={(reference_no) => setForm((f) => ({ ...f, reference_no }))}
                onFill={(found) => setForm((f) => ({ ...f, ...figures(found), vendor_name: f.vendor_name || figures(found).vendor_name }))}
              />
            )}
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Vendor / Client</Label>
                <Combobox
                  value={form.vendor_name}
                  onChange={(v) => setForm({ ...form, vendor_name: v })}
                  placeholder="Search vendor / client…"
                  // The DMS may name a shop that has no vendor record here yet.
                  options={[
                    ...(form.vendor_name && !vendors.some((v) => v.name === form.vendor_name) ? [{ value: form.vendor_name, label: form.vendor_name }] : []),
                    ...vendors.map((v) => ({ value: v.name, label: v.name })),
                  ]}
                />
                {vendors.length === 0 && (
                  <p className="text-xs text-muted-foreground">
                    No vendors/clients — add them in Vendors / Clients first.
                  </p>
                )}
              </div>
              <div className="space-y-2">
                <Label>Date</Label>
                <Input
                  type="date"
                  value={form.date}
                  onChange={(e) => setForm({ ...form, date: e.target.value })}
                  required
                />
              </div>
            </div>

            <div className="space-y-2">
              <Label>Rider / Staff (optional)</Label>
              <Select
                value={form.staff_id || 'none'}
                onValueChange={(v) => setForm({ ...form, staff_id: v === 'none' ? '' : v })}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Attribute to a rider" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">— No rider —</SelectItem>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={s.id}>
                      {s.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-2">
              <Label>Total COD Payment</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={form.total_cod_payment}
                onChange={(e) => setForm({ ...form, total_cod_payment: e.target.value })}
                required
              />
              {editing && heldOn(editing) > 0 && (
                <p className="text-xs text-muted-foreground">{formatCurrency(heldOn(editing))} is held back and already off this amount.</p>
              )}
            </div>

            <div className="rounded-md border border-orange-200 bg-orange-50 p-3 space-y-3">
              <div className="flex items-center gap-2 text-sm font-semibold text-orange-800">
                <AlertCircle className="h-4 w-4" />
                Deductions / Charges
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1">
                  <Label className="text-xs">Commission</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.commission}
                    onChange={(e) => setForm({ ...form, commission: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Inside Valley Delivery</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.inside_valley_charges}
                    onChange={(e) => setForm({ ...form, inside_valley_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Outside Valley Delivery</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.outside_valley_charges}
                    onChange={(e) => setForm({ ...form, outside_valley_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Banking Charges</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.banking_charges}
                    onChange={(e) => setForm({ ...form, banking_charges: e.target.value })}
                  />
                </div>
                <div className="space-y-1">
                  <Label className="text-xs">Cancellation Charges</Label>
                  <Input
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.cancellation_charges}
                    onChange={(e) => setForm({ ...form, cancellation_charges: e.target.value })}
                  />
                </div>
              </div>
              <div className="space-y-1">
                <Label className="text-xs">Extra Charges</Label>
                <ExtraCharges lines={form.extra_charges} onChange={(extra_charges) => setForm((f) => ({ ...f, extra_charges }))} />
              </div>
            </div>

            <div className="rounded-md border bg-muted/30 p-3 space-y-1 text-sm">
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Total COD Payment</span>
                <span>{formatCurrency(num(form.total_cod_payment))}</span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-muted-foreground">Total Charges</span>
                <span className="text-red-600">-{formatCurrency(totalCharges)}</span>
              </div>
              <div className="flex items-center justify-between border-t pt-1">
                <span className="font-bold">Net Cashout to Vendor</span>
                <span className="font-bold text-emerald-600">{formatCurrency(netCashout)}</span>
              </div>
            </div>

            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <Label>{splitMode ? 'Payment Methods' : 'Payment Method'}</Label>
                <button
                  type="button"
                  className="tap-text text-xs font-medium text-primary hover:underline"
                  onClick={toggleSplit}
                >
                  {splitMode ? 'Use single method' : 'Split across methods'}
                </button>
              </div>

              {!splitMode ? (
                <>
                  <PaymentMethodSelect
                    companyId={companyId}
                    value={form.payment_method}
                    onChange={(v) => setForm({ ...form, payment_method: v })}
                  />
                  {form.payment_method && balanceNote(form.payment_method, netCashout)}
                </>
              ) : (
                <div className="space-y-2 rounded-md border p-3">
                  {form.payment_lines.map((line, i) => (
                    <div key={i} className="flex items-center gap-2">
                      <div className="flex-1">
                        <PaymentMethodSelect
                          companyId={companyId}
                          value={line.payment_method}
                          onChange={(v) => updateLine(i, 'payment_method', v)}
                        />
                        {balanceNote(line.payment_method, num(line.amount))}
                      </div>
                      <Input
                        type="number"
                        step="0.01"
                        min="0"
                        value={line.amount}
                        onChange={(e) => updateLine(i, 'amount', e.target.value)}
                        placeholder="Amount"
                        className="w-32"
                      />
                      <Button aria-label="Remove line"
                        type="button"
                        variant="ghost"
                        size="icon"
                        onClick={() => removeLine(i)}
                        disabled={form.payment_lines.length <= 1}
                      >
                        <X className="h-4 w-4" />
                      </Button>
                    </div>
                  ))}
                  <div className="flex items-center justify-between pt-1">
                    <Button type="button" variant="outline" size="sm" onClick={addLine}>
                      <Plus className="mr-1 h-3.5 w-3.5" /> Add method
                    </Button>
                    <span className={allocationOk ? 'text-xs text-muted-foreground' : 'text-xs font-medium text-red-600'}>
                      {allocationOk
                        ? `Allocated ${formatCurrency(allocated)} ✓`
                        : `${formatCurrency(allocated)} of ${formatCurrency(netCashout)} (${formatCurrency(allocationRemaining)} left)`}
                    </span>
                  </div>
                </div>
              )}
            </div>

            {!needsInvoice && (
              <div className="space-y-2">
                <Label>
                  Reference No. <span className="text-red-500">*</span>
                </Label>
                <Input
                  value={form.reference_no}
                  onChange={(e) => setForm({ ...form, reference_no: e.target.value })}
                  placeholder="Bank ref, cheque no."
                  required
                />
              </div>
            )}

            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                value={form.description}
                onChange={(e) => setForm({ ...form, description: e.target.value })}
                placeholder="Optional notes"
                rows={2}
              />
            </div>

            <AttachmentsInput
              entityType="cod_cashouts"
              entityId={editingId}
              pendingFiles={pendingFiles}
              onPendingChange={setPendingFiles}
            />

            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
      {invoiceOf && companyId && (
        <InvoiceDialog
          companyId={companyId}
          cashout={invoiceOf}
          all={cashouts}
          canEdit={can('cod_cashout', 'edit')}
          onClose={() => setInvoiceOf(null)}
          onChanged={reload}
          onPay={() => {
            openEdit(invoiceOf);
            setInvoiceOf(null);
          }}
        />
      )}
    </div>
  );
}
