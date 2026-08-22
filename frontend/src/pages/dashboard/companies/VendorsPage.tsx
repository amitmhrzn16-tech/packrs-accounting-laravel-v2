import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Store, Search, Truck, CalendarClock, Upload, Eye, Copy, FileText, Download, KeyRound, LogIn, Building2 } from 'lucide-react';
import { ImportDialog } from '@/components/dashboard/ImportDialog';
import { Pagination } from '@/components/dashboard/Pagination';
import { Combobox } from '@/components/ui/combobox';
import { PaymentMethodSelect } from '@/components/PaymentMethodSelect';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { convertHeicToJpeg, isHeic } from '@/lib/heic';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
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

interface ActiveSchedule {
  id: string;
  frequency: 'one_time' | 'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly';
  payment_day?: string | null;
  payment_days?: string[];
  next_run_date: string;
  amount: number | string;
}

/** Pre-checked modules per chart-of-accounts template — same map the New
 *  Company form uses, so a vendor portal is provisioned like any other company. */
const TEMPLATE_DEFAULT_MODULES: Record<string, string[]> = {
  service: ['banking', 'ar'],
  retail: ['banking', 'inventory', 'ar', 'ap'],
  clothing: ['banking', 'inventory', 'ar', 'ap'],
  manufacturing: ['banking', 'inventory', 'ap', 'payroll'],
  logistics: ['banking', 'payroll'],
  personal: ['banking'],
  blank: [],
};

const PORTAL_MODULES = [
  { key: 'banking', label: 'Banking', hint: 'Bank accounts & reconciliation' },
  { key: 'ar', label: 'Accounts Receivable', hint: 'Customers & invoices' },
  { key: 'ap', label: 'Accounts Payable', hint: 'Suppliers & bills' },
  { key: 'inventory', label: 'Inventory', hint: 'Items, warehouses, stock' },
  { key: 'payroll', label: 'Payroll', hint: 'Staff, salary & daily cash' },
  { key: 'fixed_assets', label: 'Assets', hint: 'Fixed assets & depreciation' },
];

interface CoaTemplate {
  key: string;
  label: string;
}

interface Vendor {
  id: number;
  name: string;
  vendor_type?: string;
  contact_person?: string;
  phone: string;
  email?: string;
  address?: string;
  pan_vat?: string;
  notes?: string;
  is_active?: boolean;
  status?: 'active' | 'inactive';
  active_schedule?: ActiveSchedule | null;
  payment_days?: string | null;
  payment_days_list?: string[];
  bank_name?: string | null;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_branch?: string | null;
  khalti_name?: string | null;
  khalti_number?: string | null;
  citizenship_number?: string | null;
  citizenship_issued_place?: string | null;
  portal_company_id?: string | null;
  /**
   * What this company has spent with them, when it is a company that buys
   * from vendors. Null means the question does not apply — a courier's
   * vendors are its customers, so a column of zeros would mean nothing.
   */
  expense_total?: number | null;
  expense_entries?: number | null;
  portal_user_id?: string | null;
  portal_user?: { id: string; name?: string; email?: string; last_login_at?: string | null } | null;
  citizenship_issued_date?: string | null;
  /** The vendor's own DMS login id. Readable; the password never is. */
  dms_username?: string | null;
  /** Whether a DMS password or API key is on file. */
  dms_credentials_set?: boolean;
}

interface StatementLine {
  id: string;
  date: string;
  reference_no?: string | null;
  staff_name?: string | null;
  total_cod_payment: number;
  total_charges: number;
  net_cashout: number;
  payment_method?: string | null;
  status?: string;
}

interface SupplierLine {
  id: string;
  date: string | null;
  particulars?: string | null;
  category?: string | null;
  amount: number;
  payment_method?: string | null;
  status?: string | null;
  reference_no?: string | null;
}

interface Statement {
  /** 'supplier' on a company that buys from its vendors; absent on a courier. */
  kind?: 'supplier';
  supplier_lines?: SupplierLine[];
  vendor: { id: number; name: string; contact_person?: string | null; phone?: string | null; pan_vat?: string | null };
  period: { start: string | null; end: string | null };
  lines: StatementLine[];
  totals: {
    entries: number;
    total_cod_payment: number;
    total_charges: number;
    net_cashout: number;
    completed_cashout: number;
    pending_cashout: number;
  };
  /** Optional: a supplier statement in a company with no AP in use has none. */
  bills_summary?: { bills: number; billed: number; paid: number; balance: number };
}

const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

function weekdayOf(dateStr?: string | null): string | null {
  if (!dateStr) return null;
  const d = new Date(dateStr);
  if (Number.isNaN(d.getTime())) return null;
  return WEEKDAYS[d.getDay()];
}

const FREQUENCY_LABELS: Record<string, string> = {
  one_time: 'One-time',
  daily: 'Daily',
  weekly: 'Weekly',
  monthly: 'Monthly',
  quarterly: 'Quarterly',
  yearly: 'Yearly',
};

const emptyForm = {
  name: '',
  vendor_type: 'vendor',
  contact_person: '',
  phone: '',
  email: '',
  address: '',
  pan_vat: '',
  notes: '',
  payment_days: [] as string[],
  bank_name: '',
  bank_account_name: '',
  bank_account_number: '',
  bank_branch: '',
  khalti_name: '',
  khalti_number: '',
  citizenship_number: '',
  citizenship_issued_place: '',
  citizenship_issued_date: '',
};

const emptyScheduleForm = {
  amount: '',
  frequency: 'monthly' as 'one_time' | 'daily' | 'weekly' | 'monthly' | 'quarterly' | 'yearly',
  payment_days: [] as string[],
  start_date: new Date().toISOString().split('T')[0],
  end_date: '',
  payment_method: 'bank',
  description: '',
};

export default function VendorsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canAdd = can('vendors', 'add');
  const canEdit = can('vendors', 'edit');
  const canDelete = can('vendors', 'delete');
  const [vendors, setVendors] = useState<Vendor[]>([]);
  // Whether a "spent with them" column means anything here. The server sends
  // `expense_total` only for a company that buys from its vendors, so the
  // payload already carries the answer — no second request to ask it.
  const buysFromVendors = vendors.some((v) => v.expense_total !== null && v.expense_total !== undefined);
  const [vendorLabel, setVendorLabel] = useState('Vendors / Clients');
  const [codTotal, setCodTotal] = useState(0);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}`)
      .then((r) => {
        const data = r.data?.data ?? r.data;
        if (data?.vendor_label) setVendorLabel(data.vendor_label);
      })
      .catch(() => {});
  }, [companyId]);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [search, setSearch] = useState('');
  const [typeFilter, setTypeFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');

  const [frequencyFilter, setFrequencyFilter] = useState('all');
  const [dayFilter, setDayFilter] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);
  const [removingDuplicates, setRemovingDuplicates] = useState(false);

  // Scheduled payment state
  const [dmsOpen, setDmsOpen] = useState(false);
  const [dmsVendor, setDmsVendor] = useState<Vendor | null>(null);
  const [dmsSaving, setDmsSaving] = useState(false);
  const [dmsForm, setDmsForm] = useState({ username: '', password: '', api_key: '' });
  const [scheduleOpen, setScheduleOpen] = useState(false);
  const [scheduleVendor, setScheduleVendor] = useState<Vendor | null>(null);
  const [scheduleSaving, setScheduleSaving] = useState(false);
  const [scheduleForm, setScheduleForm] = useState(emptyScheduleForm);
  const [scheduleFiles, setScheduleFiles] = useState<File[]>([]);
  const [importOpen, setImportOpen] = useState(false);
  const [vendorPendingFiles, setVendorPendingFiles] = useState<File[]>([]);
  const [viewVendor, setViewVendor] = useState<Vendor | null>(null);
  const [portalVendor, setPortalVendor] = useState<Vendor | null>(null);
  const [createPortalVendor, setCreatePortalVendor] = useState<Vendor | null>(null);
  const [createPortalSaving, setCreatePortalSaving] = useState(false);
  const [coaTemplates, setCoaTemplates] = useState<CoaTemplate[]>([]);
  const [portalTemplate, setPortalTemplate] = useState('retail');
  const [portalModules, setPortalModules] = useState<string[]>(TEMPLATE_DEFAULT_MODULES.retail);
  const [portalCompanyName, setPortalCompanyName] = useState('');
  const [portalPostsBooks, setPortalPostsBooks] = useState(false);
  const [portalSaving, setPortalSaving] = useState(false);
  const [portalForm, setPortalForm] = useState({ email: '', password: '', name: '' });

  // Settlement statement state
  const [statementVendor, setStatementVendor] = useState<Vendor | null>(null);
  const [statementStart, setStatementStart] = useState('');
  const [statementEnd, setStatementEnd] = useState('');
  const [statement, setStatement] = useState<Statement | null>(null);
  const [statementLoading, setStatementLoading] = useState(false);

  useEffect(() => {
    if (!statementVendor) return;
    let cancelled = false;
    (async () => {
      try {
        setStatementLoading(true);
        const params: Record<string, string> = {};
        if (statementStart) params.start_date = statementStart;
        if (statementEnd) params.end_date = statementEnd;
        const res = await api.get(
          `/companies/${companyId}/vendors/${statementVendor.id}/statement`,
          { params },
        );
        if (!cancelled) setStatement(res.data);
      } catch {
        if (!cancelled) toast.error('Failed to load statement');
      } finally {
        if (!cancelled) setStatementLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, statementVendor, statementStart, statementEnd]);

  function openStatement(v: Vendor) {
    const now = new Date();
    setStatementStart(new Date(now.getFullYear(), now.getMonth(), 1).toISOString().split('T')[0]);
    setStatementEnd(now.toISOString().split('T')[0]);
    setStatement(null);
    setStatementVendor(v);
  }

  function downloadStatementCsv() {
    if (!statement) return;
    const esc = (v: unknown) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const rows = [
      ['Date', 'Reference', 'Rider', 'COD Payment', 'Charges', 'Net Cashout', 'Method', 'Status'],
      ...statement.lines.map((l) => [
        l.date,
        l.reference_no ?? '',
        l.staff_name ?? '',
        l.total_cod_payment,
        l.total_charges,
        l.net_cashout,
        l.payment_method ?? '',
        l.status ?? '',
      ]),
      [],
      ['Totals', '', '', statement.totals.total_cod_payment, statement.totals.total_charges, statement.totals.net_cashout, '', ''],
    ];
    const csv = rows.map((r) => r.map(esc).join(',')).join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `statement-${statement.vendor.name.replace(/\s+/g, '-').toLowerCase()}-${statementStart || 'all'}-${statementEnd || 'all'}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      // Backend paginates at 20/page (max 100). Walk every page so the UI
      // shows the full vendor list regardless of how many were imported.
      const all: Vendor[] = [];
      let page = 1;
      while (true) {
        const res = await api.get(`/companies/${companyId}/vendors`, {
          params: { per_page: 100, page },
        });
        const body = res.data;
        const rows: Vendor[] = Array.isArray(body?.data) ? body.data : Array.isArray(body) ? body : [];
        all.push(...rows);
        const lastPage = Number(body?.last_page ?? 1);
        if (!Number.isFinite(lastPage) || page >= lastPage || rows.length === 0) break;
        page += 1;
      }
      const codRes = await api
        .get(`/companies/${companyId}/cod-cashouts`)
        .catch(() => null);
      setVendors(all);
      if (codRes) {
        const c = codRes.data?.data ?? codRes.data;
        const list: any[] = Array.isArray(c) ? c : [];
        setCodTotal(list.reduce((s, x) => s + Number(x.cashout_amount ?? 0), 0));
      }
    } catch {
      toast.error('Failed to load vendors');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm(emptyForm);
    setVendorPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(v: Vendor) {
    setEditingId(v.id);
    setForm({
      name: v.name,
      vendor_type: v.vendor_type || 'vendor',
      contact_person: v.contact_person || '',
      phone: v.phone,
      email: v.email || '',
      address: v.address || '',
      pan_vat: v.pan_vat || '',
      notes: v.notes || '',
      payment_days: v.payment_days_list ?? (v.payment_days ? v.payment_days.split(',').filter(Boolean) : []),
      bank_name: v.bank_name || '',
      bank_account_name: v.bank_account_name || '',
      bank_account_number: v.bank_account_number || '',
      bank_branch: v.bank_branch || '',
      khalti_name: v.khalti_name || '',
      khalti_number: v.khalti_number || '',
      citizenship_number: v.citizenship_number || '',
      citizenship_issued_place: v.citizenship_issued_place || '',
      citizenship_issued_date: v.citizenship_issued_date
        ? String(v.citizenship_issued_date).split('T')[0]
        : '',
    });
    setVendorPendingFiles([]);
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      const payload: Record<string, unknown> = {
        name: form.name,
        vendor_type: form.vendor_type,
        contact_person: form.contact_person || null,
        phone: form.phone,
        email: form.email || null,
        address: form.address || null,
        pan_vat: form.pan_vat || null,
        notes: form.notes || null,
        is_active: true,
        payment_days: form.payment_days,
        bank_name: form.bank_name || null,
        bank_account_name: form.bank_account_name || null,
        bank_account_number: form.bank_account_number || null,
        bank_branch: form.bank_branch || null,
        khalti_name: form.khalti_name || null,
        khalti_number: form.khalti_number || null,
        citizenship_number: form.citizenship_number || null,
        citizenship_issued_place: form.citizenship_issued_place || null,
        citizenship_issued_date: form.citizenship_issued_date || null,
      };
      let savedId: string | number | undefined = editingId ?? undefined;
      if (editingId) {
        await api.put(`/companies/${companyId}/vendors/${editingId}`, payload);
        toast.success('Vendor updated');
      } else {
        const res = await api.post(`/companies/${companyId}/vendors`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        setPage(1);
        toast.success('Vendor created');
      }
      if (savedId && vendorPendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('vendors', savedId, vendorPendingFiles);
          toast.success(`${vendorPendingFiles.length} attachment(s) uploaded`);
        } catch {
          toast.error('Failed to upload some attachments');
        }
      }
      setModalOpen(false);
      setVendorPendingFiles([]);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save vendor');
    } finally {
      setSaving(false);
    }
  }

  const { confirmDelete, dialog: deleteDialog } = useDeleteWithReason(async (id, reason) => {
    try {
      await api.delete(`/companies/${companyId}/vendors/${id}`, { data: { reason } });
      toast.success('Vendor deleted');
      await load();
    } catch {
      toast.error('Failed to delete vendor');
    }
  });

  async function handleRemoveDuplicates() {
    if (
      !confirm(
        'Find vendors that share the same name + phone in this company and delete all but the oldest in each group?',
      )
    )
      return;
    try {
      setRemovingDuplicates(true);
      const res = await api.delete(`/companies/${companyId}/vendors/duplicates`);
      const removed = Number(res.data?.removed ?? 0);
      toast.success(
        removed > 0
          ? `Removed ${removed} duplicate vendor${removed === 1 ? '' : 's'}`
          : 'No duplicates found',
      );
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to remove duplicates');
    } finally {
      setRemovingDuplicates(false);
    }
  }

  function openDmsLogin(v: Vendor) {
    setDmsVendor(v);
    // Never prefilled with the stored password — we can't read it back, and a
    // masked placeholder would make an unchanged field look like a new value.
    setDmsForm({ username: v.dms_username || '', password: '', api_key: '' });
    setDmsOpen(true);
  }

  async function handleDmsLogin(e: React.FormEvent | null, clear = false) {
    e?.preventDefault();
    if (!dmsVendor) return;
    try {
      setDmsSaving(true);
      const res = await api.put(
        `/companies/${companyId}/vendors/${dmsVendor.id}/dms-credentials`,
        clear ? { clear: true } : dmsForm,
      );
      toast.success(res.data?.message || 'DMS login saved.');
      // The API says so when the company's auth mode won't actually use it.
      if (res.data?.note) toast.warning(res.data.note, { duration: 8000 });
      setDmsOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save the DMS login');
    } finally {
      setDmsSaving(false);
    }
  }

  async function openCreatePortal(v: Vendor) {
    setCreatePortalVendor(v);
    // Default the portal's name off the vendor, marked as the shop so it is
    // distinguishable from the courier's own row in a company list.
    setPortalCompanyName(`${v.name} (shop)`);
    // `retail` rather than the courier's own `logistics`: a vendor sells goods,
    // it does not run deliveries, and the template drives both the chart of
    // accounts and how their dashboard reads.
    setPortalTemplate('retail');
    setPortalModules(TEMPLATE_DEFAULT_MODULES.retail ?? []);
    // Off by default, matching the service: the safe answer is the one that
    // cannot double a vendor's revenue.
    setPortalPostsBooks(false);

    if (coaTemplates.length === 0) {
      try {
        const res = await api.get('/coa-templates');
        const list = res.data?.data ?? res.data;
        setCoaTemplates(Array.isArray(list) ? list : []);
      } catch {
        // Not fatal — the picker falls back to the keys we already know.
      }
    }
  }

  async function handleCreatePortal(e: React.FormEvent) {
    e.preventDefault();
    if (!createPortalVendor) return;
    try {
      setCreatePortalSaving(true);
      const res = await api.post(
        `/companies/${companyId}/vendors/${createPortalVendor.id}/portal`,
        {
          template: portalTemplate,
          modules: portalModules,
          name: portalCompanyName || undefined,
          post_transactions: portalPostsBooks,
        },
      );
      toast.success(res.data?.message || 'Portal created.');
      const created = createPortalVendor;
      setCreatePortalVendor(null);
      await load();
      // Straight on to the login: a portal nobody can sign in to is half the
      // job, and this is the moment the operator is still thinking about it.
      openPortalAccess({ ...created, portal_company_id: res.data?.company?.id ?? 'pending' });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not create the portal');
    } finally {
      setCreatePortalSaving(false);
    }
  }

  function openPortalAccess(v: Vendor) {
    setPortalVendor(v);
    setPortalForm({
      // Default to the vendor's own contact address: it is almost always the
      // right one, and typing it again invites a typo nobody notices until the
      // vendor cannot log in.
      email: v.portal_user?.email || v.email || '',
      password: '',
      name: v.portal_user?.name || v.name || '',
    });
  }

  async function handlePortalAccess(e: React.FormEvent) {
    e.preventDefault();
    if (!portalVendor) return;
    try {
      setPortalSaving(true);
      const payload: Record<string, unknown> = {
        email: portalForm.email,
        name: portalForm.name || null,
      };
      // Blank means "keep the current password" — the server can't send one
      // back for us to round-trip, so an empty field must not reset it.
      if (portalForm.password) payload.password = portalForm.password;

      const res = await api.post(
        `/companies/${companyId}/vendors/${portalVendor.id}/portal/access`,
        payload,
      );
      toast.success(res.data?.message || 'Portal access granted');
      setPortalVendor(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to grant portal access');
    } finally {
      setPortalSaving(false);
    }
  }

  async function handleRevokePortalAccess() {
    if (!portalVendor) return;
    if (!confirm(`Revoke portal access for ${portalVendor.name}? Their account is kept, but they lose access to the portal.`)) {
      return;
    }
    try {
      setPortalSaving(true);
      await api.delete(`/companies/${companyId}/vendors/${portalVendor.id}/portal/access`);
      toast.success('Portal access revoked');
      setPortalVendor(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to revoke access');
    } finally {
      setPortalSaving(false);
    }
  }

  function openSchedule(v: Vendor) {
    setScheduleVendor(v);
    setScheduleForm({ ...emptyScheduleForm, start_date: new Date().toISOString().split('T')[0] });
    setScheduleFiles([]);
    setScheduleOpen(true);
  }

  async function handleSchedule(e: React.FormEvent) {
    e.preventDefault();
    if (!scheduleVendor) return;
    try {
      setScheduleSaving(true);
      const res = await api.post(`/companies/${companyId}/scheduled-payments`, {
        vendor_id: scheduleVendor.id,
        amount: parseFloat(scheduleForm.amount),
        frequency: scheduleForm.frequency,
        payment_days: scheduleForm.payment_days,
        start_date: scheduleForm.start_date,
        end_date: scheduleForm.end_date || null,
        payment_method: scheduleForm.payment_method,
        description: scheduleForm.description || null,
      });
      const scheduleId = res.data?.id;
      if (scheduleId && scheduleFiles.length > 0) {
        let uploaded = 0;
        for (const rawFile of scheduleFiles) {
          try {
            const file = isHeic(rawFile) ? await convertHeicToJpeg(rawFile) : rawFile;
            const fd = new FormData();
            fd.append('file', file);
            fd.append('entity_type', 'scheduled_payments');
            fd.append('entity_id', String(scheduleId));
            await api.post(`/upload`, fd, {
              headers: { 'Content-Type': 'multipart/form-data' },
            });
            uploaded++;
          } catch {
            toast.error(`Failed to upload ${rawFile.name}`);
          }
        }
        if (uploaded > 0) toast.success(`${uploaded} attachment(s) uploaded`);
      }
      toast.success('Payment scheduled');
      setScheduleOpen(false);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to schedule payment');
    } finally {
      setScheduleSaving(false);
    }
  }

  useEffect(() => {
    setPage(1);
  }, [search, typeFilter, statusFilter, frequencyFilter, dayFilter, perPage]);

  const filtered = useMemo(() => {
    return vendors.filter((v) => {
      const active = (v.is_active ?? v.status === 'active') !== false;
      if (statusFilter === 'active' && !active) return false;
      if (statusFilter === 'inactive' && active) return false;
      if (typeFilter !== 'all' && (v.vendor_type ?? '').toLowerCase() !== typeFilter) return false;
      if (frequencyFilter !== 'all') {
        if (frequencyFilter === 'none') {
          if (v.active_schedule) return false;
        } else if ((v.active_schedule?.frequency ?? '') !== frequencyFilter) {
          return false;
        }
      }
      if (dayFilter !== 'all') {
        const days = v.active_schedule?.payment_days ?? [];
        if (days.length > 0) {
          if (!days.includes(dayFilter)) return false;
        } else {
          const d = weekdayOf(v.active_schedule?.next_run_date ?? null);
          if (d !== dayFilter) return false;
        }
      }
      if (search) {
        const q = search.toLowerCase();
        if (
          !v.name.toLowerCase().includes(q) &&
          !(v.contact_person ?? '').toLowerCase().includes(q) &&
          !(v.email ?? '').toLowerCase().includes(q)
        )
          return false;
      }
      return true;
    });
  }, [vendors, search, typeFilter, statusFilter, frequencyFilter, dayFilter]);

  const activeCount = vendors.filter((v) => (v.is_active ?? v.status === 'active') !== false).length;

  const pageRows = useMemo(
    () => filtered.slice((page - 1) * perPage, page * perPage),
    [filtered, page, perPage],
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">{vendorLabel}</h1>
          <p className="text-sm text-muted-foreground">
            Manage vendors and clients for COD deliveries and cashouts
          </p>
        </div>
        <div className="flex gap-2">
          {canDelete && (
            <Button
              variant="outline"
              onClick={handleRemoveDuplicates}
              disabled={removingDuplicates}
            >
              <Copy className="mr-2 h-4 w-4" />
              {removingDuplicates ? 'Removing...' : 'Remove Duplicates'}
            </Button>
          )}
          {canAdd && (
            <Button variant="outline" onClick={() => setImportOpen(true)}>
              <Upload className="mr-2 h-4 w-4" /> Import
            </Button>
          )}
          {canAdd && (
            <Button onClick={openCreate}>
              <Plus className="mr-2 h-4 w-4" /> Add Vendor
            </Button>
          )}
        </div>
      </div>
      <ImportDialog
        open={importOpen}
        onClose={() => setImportOpen(false)}
        onImported={load}
        title="Bulk import vendors / clients"
        description="Upload an .xlsx, .xls, or .csv file. Headers must match the template."
        uploadPath={`/companies/${companyId}/vendors/import`}
        templatePath={`/companies/${companyId}/vendors/import/template`}
        templateFileName="vendors_import_template.csv"
        expectedColumns={['name', 'vendor_type', 'contact_person', 'phone', 'email', 'address', 'pan_vat', 'notes']}
      />

      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <StatCard title="Total Vendors" value={String(vendors.length)} icon={<Store className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Active Vendors" value={String(activeCount)} icon={<Store className="h-4 w-4 text-emerald-500" />} />
        <StatCard
          title="Total COD Cashout"
          value={formatCurrency(codTotal)}
          icon={<Truck className="h-4 w-4 text-orange-500" />}
        />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-5 gap-3">
            <div className="relative">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Search by name, contact, email..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Combobox
              value={typeFilter}
              onChange={setTypeFilter}
              placeholder="Type..."
              options={[
                { value: 'all', label: 'All Types' },
                { value: 'vendor', label: 'Vendor' },
                { value: 'client', label: 'Client' },
                { value: 'both', label: 'Both' },
              ]}
            />
            <Combobox
              value={statusFilter}
              onChange={setStatusFilter}
              placeholder="Status..."
              options={[
                { value: 'all', label: 'All Status' },
                { value: 'active', label: 'Active' },
                { value: 'inactive', label: 'Inactive' },
              ]}
            />
            <Combobox
              value={frequencyFilter}
              onChange={setFrequencyFilter}
              placeholder="Frequency..."
              options={[
                { value: 'all', label: 'All Frequencies' },
                { value: 'none', label: 'No schedule' },
                { value: 'one_time', label: 'One-time' },
                { value: 'daily', label: 'Daily' },
                { value: 'weekly', label: 'Weekly' },
                { value: 'monthly', label: 'Monthly' },
                { value: 'quarterly', label: 'Quarterly' },
                { value: 'yearly', label: 'Yearly' },
              ]}
            />
            <Combobox
              value={dayFilter}
              onChange={setDayFilter}
              placeholder="Day..."
              options={[
                { value: 'all', label: 'Any Day' },
                ...WEEKDAYS.map((d) => ({ value: d, label: d })),
              ]}
            />
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Store className="h-4 w-4" /> Vendors &amp; Clients
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <Store className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">
                {vendors.length === 0 ? 'No vendors found' : 'No matches'}
              </p>
              {vendors.length === 0 && (
                <Button className="mt-4" onClick={openCreate}>
                  <Plus className="mr-2 h-4 w-4" /> Add First Vendor
                </Button>
              )}
            </div>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Contact</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Phone</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Email</th>
                    {buysFromVendors && (
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Spent</th>
                    )}
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Next Payment</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((v) => {
                    const active = (v.is_active ?? v.status === 'active') !== false;
                    return (
                      <tr key={v.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">{v.name}</td>
                        <td className="py-3 px-3 capitalize text-muted-foreground">{v.vendor_type || '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.contact_person || '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.phone}</td>
                        <td className="py-3 px-3 text-muted-foreground">{v.email || '—'}</td>
                        {buysFromVendors && (
                          <td className="py-3 px-3 text-right tabular-nums">
                            {v.expense_total ? (
                              <button
                                type="button"
                                className="font-medium text-primary hover:underline"
                                onClick={() => openStatement(v)}
                                title={`${v.expense_entries} expense${v.expense_entries === 1 ? '' : 's'}`}
                              >
                                {formatCurrency(Number(v.expense_total))}
                              </button>
                            ) : (
                              <span className="text-muted-foreground">—</span>
                            )}
                          </td>
                        )}
                        <td className="py-3 px-3">
                          {v.active_schedule ? (
                            <div className="flex flex-col gap-0.5 text-xs">
                              <div className="flex flex-wrap gap-1">
                                <Badge variant="outline" className="w-fit">
                                  {FREQUENCY_LABELS[v.active_schedule.frequency] ?? v.active_schedule.frequency}
                                </Badge>
                                {(v.active_schedule.payment_days ?? []).map((d) => (
                                  <Badge key={d} variant="secondary" className="w-fit">
                                    {d.slice(0, 3)}
                                  </Badge>
                                ))}
                              </div>
                              <span className="text-muted-foreground">
                                {v.active_schedule.next_run_date}
                                {(v.active_schedule.payment_days ?? []).length === 0 &&
                                weekdayOf(v.active_schedule.next_run_date)
                                  ? ` · ${weekdayOf(v.active_schedule.next_run_date)}`
                                  : ''}
                              </span>
                            </div>
                          ) : (
                            <span className="text-xs text-muted-foreground">—</span>
                          )}
                        </td>
                        <td className="py-3 px-3">
                          <Badge variant={active ? 'default' : 'secondary'}>
                            {active ? 'active' : 'inactive'}
                          </Badge>
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => setViewVendor(v)}
                              title="View details"
                            >
                              <Eye className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => openStatement(v)}
                              title="Settlement statement"
                            >
                              <FileText className="h-3.5 w-3.5" />
                            </Button>
                            {canEdit && (
                              <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => openDmsLogin(v)}
                                title={v.dms_credentials_set ? 'DMS login — set' : 'DMS login — not set'}
                              >
                                <KeyRound
                                  className={`h-3.5 w-3.5 ${v.dms_credentials_set ? 'text-emerald-600' : ''}`}
                                />
                              </Button>
                            )}
                            {canEdit && (
                              <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => openSchedule(v)}
                                title="Schedule payment"
                              >
                                <CalendarClock className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            {canEdit && !v.portal_company_id && (
                              <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => openCreatePortal(v)}
                                title="Create this vendor their own portal"
                              >
                                <Building2 className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            {canEdit && v.portal_company_id && (
                              <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => openPortalAccess(v)}
                                title={v.portal_user_id ? 'Portal login set — reset password' : 'Give this vendor a portal login'}
                              >
                                <LogIn className={`h-3.5 w-3.5 ${v.portal_user_id ? 'text-emerald-600' : ''}`} />
                              </Button>
                            )}
                            {canEdit && (
                              <Button size="sm" variant="ghost" onClick={() => openEdit(v)}>
                                <Pencil className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            {canDelete && (
                              <Button
                                size="sm"
                                variant="ghost"
                                className="text-red-600 hover:text-red-700"
                                onClick={() => confirmDelete({ id: v.id, label: v.name })}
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
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((v) => {
                const active = (v.is_active ?? v.status === 'active') !== false;
                return (
                  <div key={v.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{v.name}</p>
                        <p className="text-xs capitalize text-muted-foreground">{v.vendor_type || '—'}</p>
                      </div>
                      <Badge variant={active ? 'default' : 'secondary'} className="shrink-0">
                        {active ? 'active' : 'inactive'}
                      </Badge>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Contact: {v.contact_person || '—'}</span>
                      <span>Phone: {v.phone}</span>
                      <span className="break-all">Email: {v.email || '—'}</span>
                    </div>
                    <div className="mt-2 text-xs text-muted-foreground">
                      <span className="font-medium">Next Payment: </span>
                      {v.active_schedule ? (
                        <div className="mt-1 flex flex-col gap-0.5">
                          <div className="flex flex-wrap gap-1">
                            <Badge variant="outline" className="w-fit">
                              {FREQUENCY_LABELS[v.active_schedule.frequency] ?? v.active_schedule.frequency}
                            </Badge>
                            {(v.active_schedule.payment_days ?? []).map((d) => (
                              <Badge key={d} variant="secondary" className="w-fit">
                                {d.slice(0, 3)}
                              </Badge>
                            ))}
                          </div>
                          <span className="text-muted-foreground">
                            {v.active_schedule.next_run_date}
                            {(v.active_schedule.payment_days ?? []).length === 0 &&
                            weekdayOf(v.active_schedule.next_run_date)
                              ? ` · ${weekdayOf(v.active_schedule.next_run_date)}`
                              : ''}
                          </span>
                        </div>
                      ) : (
                        '—'
                      )}
                    </div>
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setViewVendor(v)}
                        title="View details"
                      >
                        <Eye className="h-3.5 w-3.5" />
                      </Button>
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => openStatement(v)}
                        title="Settlement statement"
                      >
                        <FileText className="h-3.5 w-3.5" />
                      </Button>
                      {canEdit && (
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openDmsLogin(v)}
                          title={v.dms_credentials_set ? 'DMS login — set' : 'DMS login — not set'}
                        >
                          <KeyRound className={`h-3.5 w-3.5 ${v.dms_credentials_set ? 'text-emerald-600' : ''}`} />
                        </Button>
                      )}
                      {canEdit && (
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openSchedule(v)}
                          title="Schedule payment"
                        >
                          <CalendarClock className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      {canEdit && !v.portal_company_id && (
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openCreatePortal(v)}
                          title="Create this vendor their own portal"
                        >
                          <Building2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      {canEdit && v.portal_company_id && (
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openPortalAccess(v)}
                          title={v.portal_user_id ? 'Portal login set — reset password' : 'Give this vendor a portal login'}
                        >
                          <LogIn className={`h-3.5 w-3.5 ${v.portal_user_id ? 'text-emerald-600' : ''}`} />
                        </Button>
                      )}
                      {canEdit && (
                        <Button size="sm" variant="ghost" onClick={() => openEdit(v)}>
                          <Pencil className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      {canDelete && (
                        <Button
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => confirmDelete({ id: v.id, label: v.name })}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                    </div>
                  </div>
                );
              })}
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

      <Dialog open={dmsOpen} onOpenChange={setDmsOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>DMS login — {dmsVendor?.name}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleDmsLogin} className="space-y-4">
            <p className="text-xs text-muted-foreground">
              The credential this vendor uses to authenticate to the DMS as itself. Used when DMS
              Sync is set to <code>vendor_key</code> auth — which is what makes the DMS, not us,
              enforce that their sync only returns their own parcels.
            </p>

            <div className="space-y-2">
              <Label>Login ID</Label>
              <Input
                value={dmsForm.username}
                onChange={(e) => setDmsForm({ ...dmsForm, username: e.target.value })}
                placeholder="vendor's DMS user id"
                autoComplete="off"
              />
            </div>

            <div className="space-y-2">
              <Label>Password</Label>
              <Input
                type="password"
                value={dmsForm.password}
                onChange={(e) => setDmsForm({ ...dmsForm, password: e.target.value })}
                placeholder={dmsVendor?.dms_credentials_set ? 'unchanged — type to replace' : ''}
                autoComplete="new-password"
              />
            </div>

            <div className="space-y-2">
              <Label>API key (optional)</Label>
              <Input
                value={dmsForm.api_key}
                onChange={(e) => setDmsForm({ ...dmsForm, api_key: e.target.value })}
                placeholder="used instead of a login, if the DMS issues one"
                autoComplete="off"
              />
              <p className="text-xs text-muted-foreground">
                A key takes precedence over the login id and password.
              </p>
            </div>

            <p className="text-xs text-muted-foreground">
              Stored encrypted and never shown again. A blank field keeps what is already saved, so
              you can change the login id without re-typing the password.
            </p>

            <div className="flex gap-2">
              <Button type="submit" disabled={dmsSaving}>
                {dmsSaving ? 'Saving…' : 'Save DMS login'}
              </Button>
              <Button type="button" variant="ghost" onClick={() => setDmsOpen(false)}>
                Cancel
              </Button>
              {dmsVendor?.dms_credentials_set && (
                <Button
                  type="button"
                  variant="ghost"
                  className="ml-auto text-red-600 hover:text-red-700"
                  disabled={dmsSaving}
                  onClick={() => handleDmsLogin(null, true)}
                >
                  Remove
                </Button>
              )}
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={scheduleOpen} onOpenChange={setScheduleOpen}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>
              Schedule Payment {scheduleVendor ? `— ${scheduleVendor.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSchedule} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Amount</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={scheduleForm.amount}
                  onChange={(e) => setScheduleForm({ ...scheduleForm, amount: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Frequency</Label>
                <Select
                  value={scheduleForm.frequency}
                  onValueChange={(v) =>
                    setScheduleForm({
                      ...scheduleForm,
                      frequency: v as typeof scheduleForm.frequency,
                    })
                  }
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="one_time">One-time</SelectItem>
                    <SelectItem value="daily">Daily</SelectItem>
                    <SelectItem value="weekly">Weekly</SelectItem>
                    <SelectItem value="monthly">Monthly</SelectItem>
                    <SelectItem value="quarterly">Quarterly</SelectItem>
                    <SelectItem value="yearly">Yearly</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="space-y-2">
              <Label>Payment Days (optional, pick one or more)</Label>
              <div className="grid grid-cols-4 gap-2 rounded-md border p-2 text-xs">
                {WEEKDAYS.map((d) => {
                  const checked = scheduleForm.payment_days.includes(d);
                  return (
                    <label
                      key={d}
                      className={`flex items-center gap-1.5 rounded px-2 py-1 cursor-pointer ${checked ? 'bg-primary/10 text-primary' : 'hover:bg-muted'}`}
                    >
                      <input
                        type="checkbox"
                        checked={checked}
                        onChange={(e) => {
                          const next = e.target.checked
                            ? [...scheduleForm.payment_days, d]
                            : scheduleForm.payment_days.filter((x) => x !== d);
                          setScheduleForm({ ...scheduleForm, payment_days: next });
                        }}
                      />
                      {d.slice(0, 3)}
                    </label>
                  );
                })}
              </div>
              <p className="text-xs text-muted-foreground">
                If set, the next run date is snapped forward to the soonest selected weekday.
              </p>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Start Date</Label>
                <Input
                  type="date"
                  value={scheduleForm.start_date}
                  onChange={(e) =>
                    setScheduleForm({ ...scheduleForm, start_date: e.target.value })
                  }
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>End Date (optional)</Label>
                <Input
                  type="date"
                  value={scheduleForm.end_date}
                  onChange={(e) =>
                    setScheduleForm({ ...scheduleForm, end_date: e.target.value })
                  }
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Payment Method</Label>
              <PaymentMethodSelect
                companyId={companyId}
                value={scheduleForm.payment_method}
                onChange={(v) => setScheduleForm({ ...scheduleForm, payment_method: v })}
              />
            </div>
            <div className="space-y-2">
              <Label>Description</Label>
              <Textarea
                value={scheduleForm.description}
                onChange={(e) =>
                  setScheduleForm({ ...scheduleForm, description: e.target.value })
                }
                rows={2}
              />
            </div>
            <div className="space-y-2">
              <Label>Attachments (optional)</Label>
              <input
                type="file"
                multiple
                accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.heic,.heif"
                onChange={(e) => setScheduleFiles(Array.from(e.target.files ?? []))}
                className="block w-full text-sm file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-xs file:font-semibold hover:file:opacity-90"
              />
              {scheduleFiles.length > 0 && (
                <div className="text-xs text-muted-foreground">
                  {scheduleFiles.length} file(s) selected: {scheduleFiles.map((f) => f.name).join(', ')}
                </div>
              )}
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setScheduleOpen(false)}
                disabled={scheduleSaving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={scheduleSaving}>
                {scheduleSaving ? 'Scheduling...' : 'Schedule'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Vendor' : 'Add New Vendor'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Vendor / Client Name</Label>
              <Input
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                placeholder="e.g. ABC Logistics"
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Type</Label>
                <Select
                  value={form.vendor_type}
                  onValueChange={(v) => setForm({ ...form, vendor_type: v })}
                >
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="vendor">Vendor</SelectItem>
                    <SelectItem value="client">Client</SelectItem>
                    <SelectItem value="both">Both</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div className="space-y-2">
                <Label>Contact Person</Label>
                <Input
                  value={form.contact_person}
                  onChange={(e) => setForm({ ...form, contact_person: e.target.value })}
                  placeholder="Full name"
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Phone</Label>
                <Input
                  value={form.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Email</Label>
                <Input
                  type="email"
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Address</Label>
              <Input
                value={form.address}
                onChange={(e) => setForm({ ...form, address: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>PAN / VAT No</Label>
              <Input
                value={form.pan_vat}
                onChange={(e) => setForm({ ...form, pan_vat: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Notes (internal)</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                rows={2}
              />
            </div>

            <div className="rounded-md border p-3 space-y-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Payment Days (weekday)
              </div>
              <div className="grid grid-cols-4 gap-2 text-xs">
                {WEEKDAYS.map((d) => {
                  const checked = form.payment_days.includes(d);
                  return (
                    <label
                      key={d}
                      className={`flex items-center gap-1.5 rounded px-2 py-1 cursor-pointer ${checked ? 'bg-primary/10 text-primary' : 'hover:bg-muted'}`}
                    >
                      <input
                        type="checkbox"
                        checked={checked}
                        onChange={(e) => {
                          const next = e.target.checked
                            ? [...form.payment_days, d]
                            : form.payment_days.filter((x) => x !== d);
                          setForm({ ...form, payment_days: next });
                        }}
                      />
                      {d.slice(0, 3)}
                    </label>
                  );
                })}
              </div>
              <p className="text-xs text-muted-foreground">
                Pick one or more weekdays this vendor expects payments on.
              </p>
            </div>

            <div className="rounded-md border p-3 space-y-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Banking Details
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Bank Name</Label>
                  <Input
                    value={form.bank_name}
                    onChange={(e) => setForm({ ...form, bank_name: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Account Name</Label>
                  <Input
                    value={form.bank_account_name}
                    onChange={(e) => setForm({ ...form, bank_account_name: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Account Number</Label>
                  <Input
                    value={form.bank_account_number}
                    onChange={(e) => setForm({ ...form, bank_account_number: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Branch Location</Label>
                  <Input
                    value={form.bank_branch}
                    onChange={(e) => setForm({ ...form, bank_branch: e.target.value })}
                  />
                </div>
              </div>
            </div>

            <div className="rounded-md border p-3 space-y-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Khalti Wallet
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Khalti Name</Label>
                  <Input
                    value={form.khalti_name}
                    onChange={(e) => setForm({ ...form, khalti_name: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Khalti Number</Label>
                  <Input
                    value={form.khalti_number}
                    onChange={(e) => setForm({ ...form, khalti_number: e.target.value })}
                  />
                </div>
              </div>
            </div>

            <div className="rounded-md border p-3 space-y-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Citizenship Details
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Citizenship Number</Label>
                  <Input
                    value={form.citizenship_number}
                    onChange={(e) => setForm({ ...form, citizenship_number: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Issued Place</Label>
                  <Input
                    value={form.citizenship_issued_place}
                    onChange={(e) => setForm({ ...form, citizenship_issued_place: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Issued Date</Label>
                  <Input
                    type="date"
                    value={form.citizenship_issued_date}
                    onChange={(e) => setForm({ ...form, citizenship_issued_date: e.target.value })}
                  />
                </div>
              </div>
            </div>

            <div className="rounded-md border p-3 space-y-2">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Attachments
              </div>
              <AttachmentsInput
                entityType="vendors"
                entityId={editingId ?? null}
                pendingFiles={vendorPendingFiles}
                onPendingChange={setVendorPendingFiles}
              />
            </div>

            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Add Vendor'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={viewVendor !== null} onOpenChange={(v) => !v && setViewVendor(null)}>
        <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Vendor Details — {viewVendor?.name}</DialogTitle>
          </DialogHeader>
          {viewVendor && (
            <div className="space-y-4 text-sm">
              <Section title="Contact">
                <Row label="Type" value={viewVendor.vendor_type || '—'} />
                <Row label="Contact Person" value={viewVendor.contact_person || '—'} />
                <Row label="Phone" value={viewVendor.phone || '—'} />
                <Row label="Email" value={viewVendor.email || '—'} />
                <Row label="Address" value={viewVendor.address || '—'} />
                <Row label="PAN / VAT" value={viewVendor.pan_vat || '—'} />
              </Section>
              <Section title="Payment Days">
                <div className="flex flex-wrap gap-1">
                  {(viewVendor.payment_days_list ?? (viewVendor.payment_days ? viewVendor.payment_days.split(',') : [])).length === 0 ? (
                    <span className="text-muted-foreground">—</span>
                  ) : (
                    (viewVendor.payment_days_list ?? viewVendor.payment_days!.split(',')).map((d) => (
                      <Badge key={d} variant="secondary">{d}</Badge>
                    ))
                  )}
                </div>
              </Section>
              <Section title="Banking">
                <Row label="Bank Name" value={viewVendor.bank_name || '—'} />
                <Row label="Account Name" value={viewVendor.bank_account_name || '—'} />
                <Row label="Account Number" value={viewVendor.bank_account_number || '—'} />
                <Row label="Branch" value={viewVendor.bank_branch || '—'} />
              </Section>
              <Section title="Khalti Wallet">
                <Row label="Khalti Name" value={viewVendor.khalti_name || '—'} />
                <Row label="Khalti Number" value={viewVendor.khalti_number || '—'} />
              </Section>
              <Section title="Citizenship">
                <Row label="Citizenship Number" value={viewVendor.citizenship_number || '—'} />
                <Row label="Issued Place" value={viewVendor.citizenship_issued_place || '—'} />
                <Row label="Issued Date" value={viewVendor.citizenship_issued_date ? String(viewVendor.citizenship_issued_date).split('T')[0] : '—'} />
              </Section>
            </div>
          )}
        </DialogContent>
      </Dialog>
      <Dialog open={statementVendor !== null} onOpenChange={(v) => !v && setStatementVendor(null)}>
        <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>
              {/* What this company settled to them, or what it paid them —
                  opposite relationships, so not the same word. */}
              {statement?.kind === 'supplier' ? 'Supplier Statement' : 'Settlement Statement'} — {statementVendor?.name}
            </DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            <div className="flex flex-wrap items-end gap-3">
              <div className="space-y-1">
                <Label className="text-xs text-muted-foreground">From date</Label>
                <Input
                  type="date"
                  value={statementStart}
                  max={statementEnd || undefined}
                  onChange={(e) => setStatementStart(e.target.value)}
                  className="w-40"
                />
              </div>
              <div className="space-y-1">
                <Label className="text-xs text-muted-foreground">To date</Label>
                <Input
                  type="date"
                  value={statementEnd}
                  min={statementStart || undefined}
                  onChange={(e) => setStatementEnd(e.target.value)}
                  className="w-40"
                />
              </div>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={downloadStatementCsv}
                disabled={!statement || statement.lines.length === 0}
              >
                <Download className="mr-1.5 h-3.5 w-3.5" /> Export CSV
              </Button>
            </div>

            {statementLoading ? (
              <div className="space-y-2">
                {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
              </div>
            ) : !statement ? null : (
              <>
                <div className={`grid grid-cols-2 gap-3 text-sm ${statement.kind === 'supplier' ? 'md:grid-cols-3' : 'md:grid-cols-5'}`}>
                  {(statement.kind === 'supplier'
                    ? [
                        // What they were paid, and what is still owed on open
                        // bills — the two halves of "where do we stand".
                        { label: 'Paid', value: formatCurrency(Number((statement.totals as any)?.spent ?? 0)) },
                        { label: 'Entries', value: String((statement.totals as any)?.entries ?? 0) },
                        { label: 'Bills outstanding', value: formatCurrency(Number(statement.bills_summary?.balance ?? 0)) },
                      ]
                    : [
                        { label: 'COD Payment', value: formatCurrency(statement.totals.total_cod_payment) },
                        { label: 'Charges', value: formatCurrency(statement.totals.total_charges) },
                        { label: 'Net Cashout', value: formatCurrency(statement.totals.net_cashout) },
                        { label: 'Paid Out', value: formatCurrency(statement.totals.completed_cashout) },
                        { label: 'Pending', value: formatCurrency(statement.totals.pending_cashout) },
                      ]
                  ).map((c) => (
                    <div key={c.label} className="rounded-md border p-2.5">
                      <p className="text-xs text-muted-foreground">{c.label}</p>
                      <p className="mt-0.5 text-sm font-semibold">{c.value}</p>
                    </div>
                  ))}
                </div>

                {/* A supplier statement is what this company paid them; the
                    courier one is what it settled to them. Different columns,
                    so the shape is read off `kind` rather than guessed from
                    whichever fields happen to be present. */}
                {statement.kind === 'supplier' ? (
                  ((statement.lines as unknown as SupplierLine[]) ?? []).length === 0 ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                      Nothing paid to this supplier in the selected period
                    </p>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b">
                            <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Date</th>
                            <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Particulars</th>
                            <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Category</th>
                            <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Method</th>
                            <th className="py-2 px-2 text-right font-semibold text-muted-foreground">Amount</th>
                          </tr>
                        </thead>
                        <tbody>
                          {((statement.lines as unknown as SupplierLine[]) ?? []).map((l) => (
                            <tr key={l.id} className="border-b last:border-0">
                              <td className="py-2 px-2 whitespace-nowrap">{l.date ? formatDate(l.date) : '—'}</td>
                              <td className="py-2 px-2">{l.particulars || '—'}</td>
                              <td className="py-2 px-2 text-muted-foreground">{l.category || 'Uncategorised'}</td>
                              <td className="py-2 px-2 text-muted-foreground">{l.payment_method || '—'}</td>
                              <td className="py-2 px-2 text-right tabular-nums font-medium">
                                {formatCurrency(Number(l.amount))}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                        <tfoot>
                          <tr className="border-t-2 font-semibold">
                            <td className="py-2 px-2" colSpan={4}>Total paid</td>
                            <td className="py-2 px-2 text-right tabular-nums">
                              {formatCurrency(Number((statement.totals as any)?.spent ?? 0))}
                            </td>
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                  )
                ) : statement.lines.length === 0 ? (
                  <p className="py-6 text-center text-sm text-muted-foreground">
                    No COD cashouts for this vendor in the selected period
                  </p>
                ) : (
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Date</th>
                          <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Reference</th>
                          <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Rider</th>
                          <th className="py-2 px-2 text-right font-semibold text-muted-foreground">COD Payment</th>
                          <th className="py-2 px-2 text-right font-semibold text-muted-foreground">Charges</th>
                          <th className="py-2 px-2 text-right font-semibold text-muted-foreground">Net Cashout</th>
                          <th className="py-2 px-2 text-left font-semibold text-muted-foreground">Status</th>
                        </tr>
                      </thead>
                      <tbody>
                        {statement.lines.map((l) => (
                          <tr key={l.id} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="py-2 px-2">{l.date}</td>
                            <td className="py-2 px-2 text-muted-foreground">{l.reference_no || '—'}</td>
                            <td className="py-2 px-2 text-muted-foreground">{l.staff_name || '—'}</td>
                            <td className="py-2 px-2 text-right">{formatCurrency(l.total_cod_payment)}</td>
                            <td className="py-2 px-2 text-right text-orange-600">{formatCurrency(l.total_charges)}</td>
                            <td className="py-2 px-2 text-right font-medium">{formatCurrency(l.net_cashout)}</td>
                            <td className="py-2 px-2">
                              <Badge variant={l.status === 'completed' ? 'default' : 'secondary'} className="capitalize">
                                {l.status || '—'}
                              </Badge>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}

                {(statement.bills_summary?.bills ?? 0) > 0 && (
                  <div className="rounded-md border bg-muted/30 p-3 text-xs text-muted-foreground">
                    Bills in period: {statement.bills_summary?.bills ?? 0} · Billed{' '}
                    {formatCurrency(statement.bills_summary?.billed ?? 0)} · Paid{' '}
                    {formatCurrency(statement.bills_summary?.paid ?? 0)} · Balance{' '}
                    {formatCurrency(statement.bills_summary?.balance ?? 0)}
                  </div>
                )}
              </>
            )}
          </div>
        </DialogContent>
      </Dialog>
      <Dialog open={!!createPortalVendor} onOpenChange={(o) => !o && setCreatePortalVendor(null)}>
        <DialogContent className="max-w-lg max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Create portal — {createPortalVendor?.name}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleCreatePortal} className="space-y-4">
            <p className="text-sm text-muted-foreground">
              Gives this vendor their own set of books inside your install: their own chart of
              accounts, modules and dashboard. Their COD settlements and verified exchanges are
              copied across as they happen, and their history is back-filled so the portal
              isn&apos;t empty on day one.
            </p>

            <div className="space-y-2">
              <Label>Portal company name</Label>
              <Input
                value={portalCompanyName}
                onChange={(e) => setPortalCompanyName(e.target.value)}
                placeholder={`${createPortalVendor?.name} (shop)`}
              />
              <p className="text-xs text-muted-foreground">
                Shown wherever companies are listed, so keep it distinguishable from your own.
              </p>
            </div>

            <div className="space-y-2">
              <Label>Chart of accounts</Label>
              <select
                value={portalTemplate}
                onChange={(e) => {
                  setPortalTemplate(e.target.value);
                  setPortalModules(TEMPLATE_DEFAULT_MODULES[e.target.value] ?? []);
                }}
                className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
              >
                {(coaTemplates.length
                  ? coaTemplates
                  : Object.keys(TEMPLATE_DEFAULT_MODULES).map((k) => ({ key: k, label: k }))
                ).map((t) => (
                  <option key={t.key} value={t.key}>{t.label}</option>
                ))}
              </select>
              <p className="text-xs text-muted-foreground">
                Pick what their business actually is — it sets their accounts and how their
                dashboard reads. A shop selling goods is usually Retail or Clothing, not
                Logistics.
              </p>
            </div>

            <div className="space-y-2">
              <Label>Modules</Label>
              <div className="grid gap-2 sm:grid-cols-2">
                {PORTAL_MODULES.map((m) => {
                  const checked = portalModules.includes(m.key);
                  return (
                    <label
                      key={m.key}
                      className={`flex cursor-pointer items-start gap-2 rounded-md border p-2 text-sm transition-colors ${
                        checked ? 'border-primary bg-primary/5' : 'hover:bg-muted/40'
                      }`}
                    >
                      <input
                        type="checkbox"
                        className="mt-0.5 h-4 w-4 cursor-pointer accent-primary"
                        checked={checked}
                        onChange={(e) =>
                          setPortalModules((prev) =>
                            e.target.checked ? [...prev, m.key] : prev.filter((k) => k !== m.key),
                          )
                        }
                      />
                      <span>
                        <span className="block font-medium">{m.label}</span>
                        <span className="block text-xs text-muted-foreground">{m.hint}</span>
                      </span>
                    </label>
                  );
                })}
              </div>
              <p className="text-xs text-muted-foreground">
                Pre-checked to suit the template. Core modules are always on, and anything here
                can be changed later in that portal&apos;s Settings.
              </p>
            </div>

            <div className="space-y-2 rounded-md border p-3">
              <Label>Bookkeeping</Label>
              <label className="flex cursor-pointer items-start gap-2 text-sm">
                <input
                  type="checkbox"
                  className="mt-0.5 h-4 w-4 cursor-pointer accent-primary"
                  checked={portalPostsBooks}
                  onChange={(e) => setPortalPostsBooks(e.target.checked)}
                />
                <span>
                  <span className="block font-medium">This portal is their only set of books</span>
                  <span className="block text-xs text-muted-foreground">
                    Post each delivered parcel&apos;s COD as sales income and your delivery
                    charges as their expense, so a settlement lands against a sale instead of
                    appearing out of nowhere.
                  </span>
                </span>
              </label>
              <p className="text-xs text-muted-foreground">
                Leave it off if this vendor runs their own shop or accounting system — it already
                posts those sales from its own orders, and posting them here too would roughly
                double their revenue. Changeable later under the portal&apos;s DMS Sync settings.
              </p>
            </div>

            <div className="flex gap-2">
              <Button type="submit" disabled={createPortalSaving}>
                {createPortalSaving ? 'Creating…' : 'Create portal'}
              </Button>
              <Button
                type="button"
                variant="ghost"
                onClick={() => setCreatePortalVendor(null)}
                disabled={createPortalSaving}
              >
                Cancel
              </Button>
            </div>
            <p className="text-xs text-muted-foreground">
              You&apos;ll be asked for their login next — a portal nobody can sign in to is half
              the job.
            </p>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!portalVendor} onOpenChange={(o) => !o && setPortalVendor(null)}>
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>
              {portalVendor?.portal_user_id ? 'Portal login' : 'Give portal access'} — {portalVendor?.name}
            </DialogTitle>
          </DialogHeader>
          <form onSubmit={handlePortalAccess} className="space-y-4">
            <p className="text-sm text-muted-foreground">
              {portalVendor?.portal_user_id
                ? 'This vendor can sign in to their portal with the address below. Set a new password to reset it.'
                : 'Creates a login for this vendor so they can sign in to their own portal and see their statements, parcels and settlements. They get admin rights over their portal only — never your company.'}
            </p>

            {portalVendor?.portal_user?.last_login_at && (
              <p className="text-xs text-muted-foreground">
                Last signed in {formatDate(portalVendor.portal_user.last_login_at)}
              </p>
            )}

            <div className="space-y-2">
              <Label>Email</Label>
              <Input
                type="email"
                value={portalForm.email}
                onChange={(e) => setPortalForm({ ...portalForm, email: e.target.value })}
                placeholder="vendor@example.com"
                required
              />
              <p className="text-xs text-muted-foreground">
                This is the address they sign in with. An account that already exists for it is
                linked rather than duplicated.
              </p>
            </div>

            <div className="space-y-2">
              <Label>Contact name</Label>
              <Input
                value={portalForm.name}
                onChange={(e) => setPortalForm({ ...portalForm, name: e.target.value })}
                placeholder={portalVendor?.name || ''}
              />
            </div>

            <div className="space-y-2">
              <Label>{portalVendor?.portal_user_id ? 'Reset password' : 'Password'}</Label>
              <Input
                type="password"
                autoComplete="new-password"
                value={portalForm.password}
                onChange={(e) => setPortalForm({ ...portalForm, password: e.target.value })}
                placeholder={
                  portalVendor?.portal_user_id
                    ? 'Leave blank to keep the current password'
                    : 'At least 8 characters'
                }
                required={!portalVendor?.portal_user_id}
              />
              <p className="text-xs text-muted-foreground">
                You are choosing this password, so they are prompted to change it on first sign-in.
              </p>
            </div>

            <div className="flex justify-between gap-2">
              {portalVendor?.portal_user_id ? (
                <Button
                  type="button"
                  variant="outline"
                  className="text-red-600 hover:text-red-700"
                  onClick={handleRevokePortalAccess}
                  disabled={portalSaving}
                >
                  Revoke access
                </Button>
              ) : (
                <span />
              )}
              <div className="flex gap-2">
                <Button type="button" variant="outline" onClick={() => setPortalVendor(null)} disabled={portalSaving}>
                  Cancel
                </Button>
                <Button type="submit" disabled={portalSaving}>
                  {portalSaving ? 'Saving...' : portalVendor?.portal_user_id ? 'Update' : 'Create login'}
                </Button>
              </div>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteDialog}
    </div>
  );
}

function Section({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="rounded-md border p-3 space-y-1.5">
      <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
        {title}
      </div>
      {children}
    </div>
  );
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4 border-b py-1 last:border-0">
      <span className="text-muted-foreground text-xs">{label}</span>
      <span className="font-medium text-right text-xs break-all">{value}</span>
    </div>
  );
}
