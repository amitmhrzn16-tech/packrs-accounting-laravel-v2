import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Save,
  Settings as SettingsIcon,
  AlertCircle,
  CheckCircle2,
  Building2,
  Image as ImageIcon,
  Link as LinkIcon,
  Banknote,
  Trash2,
  Plus,
  ShieldCheck,
  ShieldAlert,
  Pencil,
  FolderTree,
  Wallet,
  Zap,
  ReceiptText,
  MapPin,
} from 'lucide-react';
import { toast } from 'sonner';
import { WEEKDAYS } from '@/lib/weekdays';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { useAuth } from '@/contexts/AuthContext';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import ClaudeConnectorCard from '@/components/dashboard/ClaudeConnectorCard';
import DmsStatusReportCard from '@/components/dashboard/DmsStatusReportCard';
import SlackLinkCard from '@/components/dashboard/SlackLinkCard';
import VendorMessagesCard from '@/components/dashboard/VendorMessagesCard';
import {
  Dialog,
  DialogContent,
  DialogDescription,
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
import { SUPPORTED_CURRENCIES } from '@/lib/utils';
import { FEATURE_LABELS } from '@/lib/company-features';
import { BankAccountsManager } from '@/components/dashboard/BankAccountsManager';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { LoadingRows } from '@/components/ui/loading-rows';

/** The same names as CompanyProfile::LABELS, which the dashboard prints. */
const COMPANY_KINDS = [
  ['logistics', 'Courier / Logistics'],
  ['retail', 'Retail'],
  ['clothing', 'Clothing'],
  ['manufacturing', 'Manufacturing'],
  ['service', 'Service business'],
  ['personal', 'Personal finances'],
  ['blank', 'General'],
] as const;

interface CompanySettings {
  id: number;
  name: string;
  legal_name?: string;
  profile?: string | null;
  currency: string;
  pan?: string;
  vat_number?: string;
  pan_vat?: string;
  is_vat_registered?: boolean;
  fiscal_year_start?: string;
  fiscal_year_start_month?: number;
  opening_balance: number;
  logo_url?: string;
  slack_webhook_url?: string;
  slack_modules?: Record<string, boolean> | null;
  slack_commands_enabled?: boolean;
  slack_actions_enabled?: boolean;
  notification_email?: string;
  email?: string;
  phone?: string;
  address?: string;
  payroll_default_deductions?: Array<{ label: string; amount: number }>;
  payroll_default_bonuses?: Array<{ label: string; amount: number }>;
  voucher_particulars?: Array<{ label: string; amount?: number | null; per_parcel?: number | null; category_id?: string | null }>;
  office_lat?: number | string | null;
  office_lng?: number | string | null;
  office_radius_m?: number | null;
  attendance_grace_minutes?: number | null;
  late_action?: string;
  absence_fine_mode?: string;
  absence_fine_value?: number | string;
  overtime_mode?: string;
  overtime_all_on_off_days?: boolean;
  overtime_daily_hours?: number | string;
  overtime_min_minutes?: number;
  overtime_round_minutes?: number;
  overtime_max_minutes?: number | null;
  default_check_in_time?: string | null;
  default_check_out_time?: string | null;
  weekly_off_days?: number[] | null;
  clear_inactive_staff_attendance?: boolean;
  timezone?: string | null;
  advance_limit_enabled?: boolean;
  advance_limit_amount?: number | string | null;
  created_at: string;
}

interface LineItem {
  label: string;
  amount: string;
}

interface VoucherPresetRow {
  label: string;
  amount: string;
  /** Rupees for each parcel delivered that day. Empty: a plain amount. */
  per_parcel: string;
  category_id: string;
}

// Mirrors CompanyFeature::ACTIONS plus MODULE_EXTRA_ACTIONS. `verify` exists
// on Expense Vouchers alone — see the ModulePicker table below, which renders
// it as a column that is blank on every other module.
type ModuleAction = 'view' | 'add' | 'edit' | 'delete' | 'approve' | 'comments' | 'verify';

interface RoleDetail {
  key: string;
  label: string;
  is_system: boolean;
}

interface CompanyUserRow {
  user_id: string;
  name: string;
  email: string;
  global_role: string;
  role: string;
  modules: Record<string, ModuleAction[]>;
}

/** Pages with a grant of their own, listed under the module they belong to. */
type ModulePages = Record<string, { under: string; actions: ModuleAction[] }>;

interface PermissionsData {
  data: CompanyUserRow[];
  available_roles: string[];
  role_details: RoleDetail[];
  available_modules: string[];
  core_modules: string[];
  available_actions: ModuleAction[];
  /** Actions that exist on one module only, keyed by module. */
  module_extra_actions?: Record<string, ModuleAction[]>;
  module_pages?: ModulePages;
  role_actions?: Record<string, ModuleAction[]>;
}

const ACTION_LABELS: Record<ModuleAction, string> = {
  view: 'View',
  add: 'Add',
  edit: 'Edit',
  delete: 'Delete',
  approve: 'Approve',
  comments: 'Comments',
  verify: 'Verify',
};

const ROLE_LABELS: Record<string, string> = {
  company_admin: 'Company Admin',
  accountant: 'Accountant',
  hr_manager: 'HR Manager',
  viewer: 'Viewer',
};

// Roles for which the backend ROLE_DEFAULT_MODULES bundle is configured.
// Keep in sync with App\Support\CompanyFeature::ROLE_DEFAULT_MODULES.
const ROLES_WITH_DEFAULT_BUNDLE = new Set(['hr_manager']);

function labelForRole(key: string, map?: Record<string, string>) {
  return map?.[key] ?? ROLE_LABELS[key] ?? key;
}

const MODULE_LABELS = FEATURE_LABELS;

const SLACK_MODULES: Array<{ key: string; label: string }> = [
  { key: 'transactions', label: 'Transactions (income/expense)' },
  { key: 'advances', label: 'Advance payments' },
  { key: 'salaries', label: 'Salary payments' },
  { key: 'contra', label: 'Contra entries' },
  { key: 'intercompany', label: 'Intercompany transfers' },
  { key: 'daily_cash', label: 'Daily cash' },
  { key: 'cod_cashout', label: 'COD cashouts' },
];

// The figure a company starts on, mirrored from Company::DEFAULT_ADVANCE_LIMIT.
// Only used to pre-fill the input before anything has been saved — the server
// decides what is actually enforced.
const DEFAULT_ADVANCE_LIMIT = 7000;

// ISO-8601 weekday numbers, which is what the API stores and what Carbon's
// isoWeekday() returns on the server.
// Kept short on purpose: the list people here actually need, not the full
// IANA database in a dropdown.
const TIMEZONES = [
  'Asia/Kathmandu',
  'Asia/Kolkata',
  'Asia/Dhaka',
  'Asia/Dubai',
  'Asia/Singapore',
  'Europe/London',
  'UTC',
];

function defaultSlackModules(): Record<string, boolean> {
  return SLACK_MODULES.reduce<Record<string, boolean>>((acc, m) => {
    acc[m.key] = true;
    return acc;
  }, {});
}

export default function SettingsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { user: currentUser } = useAuth();
  const isSuperAdmin = currentUser?.role === 'super_admin';
  // Company admins can manage their own company's modules (enable/disable),
  // matching the backend which authorises isAdmin() for /modules.
  const isAdmin = isSuperAdmin || currentUser?.role === 'company_admin';
  const { has: hasFeature, can, canApproveAdvancesHere } = useCompanyFeatures(companyId);
  const bankReconAvailable = hasFeature('bank_recon');
  // Both tests approving an over-limit advance passes: the role in THIS company
  // (the global one says nothing about who runs these books) and the
  // advances:approve grant. An admin without that grant cannot approve past the
  // limit, so they have no business moving it either — the same pair AdvancesPage
  // uses for its approve button, and the API prohibits the fields to anyone else.
  const canSetAdvanceLimit = canApproveAdvancesHere() && can('advances', 'approve');
  const [company, setCompany] = useState<CompanySettings | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState(false);

  const [form, setForm] = useState({
    name: '',
    legal_name: '',
    profile: 'blank',
    currency: 'NPR',
    pan: '',
    vat_number: '',
    is_vat_registered: false,
    fiscal_year_start_month: 4,
    opening_balance: '0',
    logo_url: '',
    email: '',
    phone: '',
    address: '',
    slack_webhook_url: '',
    notification_email: '',
    slack_modules: defaultSlackModules(),
    slack_commands_enabled: false,
    slack_actions_enabled: false,
    vendor_label: '',
    advance_limit_enabled: true,
    advance_limit_amount: String(DEFAULT_ADVANCE_LIMIT),
    office_lat: '',
    office_lng: '',
    office_radius_m: '200',
    attendance_grace_minutes: '20',
    late_action: 'half_day',
    absence_fine_mode: 'off',
    absence_fine_value: '0',
    overtime_mode: 'off',
    overtime_all_on_off_days: false,
    overtime_daily_hours: '8',
    overtime_min_minutes: '30',
    overtime_round_minutes: '15',
    overtime_max_minutes: '240',
    default_check_in_time: '',
    default_check_out_time: '',
    weekly_off_days: [6] as number[],
    clear_inactive_staff_attendance: false,
    timezone: 'Asia/Kathmandu',
  });
  const [testingSlack, setTestingSlack] = useState(false);

  const [deductions, setDeductions] = useState<LineItem[]>([]);
  const [bonuses, setBonuses] = useState<LineItem[]>([]);
  // The particulars riders pick from on an expense voucher. Each may name the
  // expense category it books to, which is what spares them the chart of
  // accounts when they are standing at a petrol pump.
  const [voucherParticulars, setVoucherParticulars] = useState<VoucherPresetRow[]>([]);
  const [expenseCategories, setExpenseCategories] = useState<Array<{ id: string; name: string }>>([]);

  useEffect(() => {
    load();
  }, [companyId]);

  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}/categories`, { params: { type: 'expense' } })
      .then((res) => setExpenseCategories(res.data?.data ?? res.data ?? []))
      .catch(() => setExpenseCategories([]));
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      setError(null);
      const res = await api.get(`/companies/${companyId}`);
      const data = res.data?.data ?? res.data;
      setCompany(data);
      setForm({
        name: data.name || '',
        legal_name: data.legal_name || '',
        profile: data.profile || 'blank',
        currency: data.currency || 'NPR',
        pan: data.pan || '',
        vat_number: data.vat_number || '',
        is_vat_registered: Boolean(data.is_vat_registered),
        fiscal_year_start_month: Number(data.fiscal_year_start_month ?? 4),
        opening_balance: String(data.opening_balance ?? 0),
        logo_url: data.logo_url || '',
        email: data.email || '',
        phone: data.phone || '',
        address: data.address || '',
        slack_webhook_url: data.slack_webhook_url || '',
        notification_email: data.notification_email || '',
        slack_modules: { ...defaultSlackModules(), ...(data.slack_modules ?? {}) },
        slack_commands_enabled: !!data.slack_commands_enabled,
        slack_actions_enabled: !!data.slack_actions_enabled,
        vendor_label: data.vendor_label || '',
        advance_limit_enabled: data.advance_limit_enabled ?? true,
        advance_limit_amount: String(data.advance_limit_amount ?? DEFAULT_ADVANCE_LIMIT),
        office_lat: data.office_lat == null ? '' : String(data.office_lat),
        office_lng: data.office_lng == null ? '' : String(data.office_lng),
        office_radius_m: String(data.office_radius_m ?? 200),
        attendance_grace_minutes: String(data.attendance_grace_minutes ?? 20),
        late_action: data.late_action ?? 'half_day',
        absence_fine_mode: data.absence_fine_mode ?? 'off',
        absence_fine_value: String(Number(data.absence_fine_value ?? 0)),
        overtime_mode: data.overtime_mode ?? 'off',
        overtime_all_on_off_days: Boolean(data.overtime_all_on_off_days),
        overtime_daily_hours: String(Number(data.overtime_daily_hours ?? 8)),
        overtime_min_minutes: String(data.overtime_min_minutes ?? 30),
        overtime_round_minutes: String(data.overtime_round_minutes ?? 15),
        overtime_max_minutes: data.overtime_max_minutes == null ? '' : String(data.overtime_max_minutes),
        default_check_in_time: (data.default_check_in_time ?? '').slice(0, 5),
        default_check_out_time: (data.default_check_out_time ?? '').slice(0, 5),
        weekly_off_days: Array.isArray(data.weekly_off_days) ? data.weekly_off_days : [6],
        clear_inactive_staff_attendance: Boolean(data.clear_inactive_staff_attendance),
        timezone: data.timezone || 'Asia/Kathmandu',
      });
      setDeductions(
        Array.isArray(data.payroll_default_deductions)
          ? data.payroll_default_deductions.map((d: any) => ({
              label: d.label ?? '',
              amount: String(d.amount ?? 0),
            }))
          : []
      );
      setBonuses(
        Array.isArray(data.payroll_default_bonuses)
          ? data.payroll_default_bonuses.map((b: any) => ({
              label: b.label ?? '',
              amount: String(b.amount ?? 0),
            }))
          : []
      );
      setVoucherParticulars(
        Array.isArray(data.voucher_particulars)
          ? data.voucher_particulars.map((p: any) => ({
              label: p.label ?? '',
              amount: p.amount == null ? '' : String(p.amount),
              per_parcel: p.per_parcel == null ? '' : String(p.per_parcel),
              category_id: p.category_id ?? '',
            }))
          : []
      );
    } catch {
      setError('Failed to load company settings');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleSave() {
    setError(null);
    setSuccess(false);
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}`, {
        name: form.name,
        legal_name: form.legal_name || null,
        // Only when it was changed here, on a tab only a super admin sees.
        ...(isSuperAdmin && company && form.profile !== (company.profile || 'blank') ? { profile: form.profile } : {}),
        currency: form.currency,
        pan: form.pan || null,
        vat_number: form.vat_number || null,
        is_vat_registered: form.is_vat_registered,
        fiscal_year_start_month: form.fiscal_year_start_month,
        opening_balance: parseFloat(form.opening_balance) || 0,
        logo_url: form.logo_url || null,
        email: form.email || null,
        phone: form.phone || null,
        address: form.address || null,
        slack_webhook_url: form.slack_webhook_url || null,
        slack_modules: form.slack_modules,
        slack_commands_enabled: form.slack_commands_enabled,
        slack_actions_enabled: form.slack_actions_enabled,
        notification_email: form.notification_email || null,
        vendor_label: form.vendor_label || null,
        payroll_default_deductions: deductions
          .filter((d) => d.label.trim())
          .map((d) => ({ label: d.label, amount: parseFloat(d.amount) || 0 })),
        payroll_default_bonuses: bonuses
          .filter((b) => b.label.trim())
          .map((b) => ({ label: b.label, amount: parseFloat(b.amount) || 0 })),
        office_lat: form.office_lat === '' ? null : parseFloat(form.office_lat),
        office_lng: form.office_lng === '' ? null : parseFloat(form.office_lng),
        office_radius_m: parseInt(form.office_radius_m, 10) || 200,
        attendance_grace_minutes: parseInt(form.attendance_grace_minutes, 10) || 0,
        late_action: form.late_action,
        absence_fine_mode: form.absence_fine_mode,
        absence_fine_value: parseFloat(form.absence_fine_value) || 0,
        overtime_mode: form.overtime_mode,
        overtime_all_on_off_days: form.overtime_all_on_off_days,
        overtime_daily_hours: parseFloat(form.overtime_daily_hours) || 8,
        overtime_min_minutes: parseInt(form.overtime_min_minutes, 10) || 0,
        overtime_round_minutes: parseInt(form.overtime_round_minutes, 10),
        overtime_max_minutes: form.overtime_max_minutes === '' ? null : parseInt(form.overtime_max_minutes, 10),
        default_check_in_time: form.default_check_in_time || null,
        default_check_out_time: form.default_check_out_time || null,
        weekly_off_days: form.weekly_off_days,
        clear_inactive_staff_attendance: form.clear_inactive_staff_attendance,
        timezone: form.timezone,
        voucher_particulars: voucherParticulars
          .filter((p) => p.label.trim())
          .map((p) => ({
            label: p.label.trim(),
            // A preset with no usual amount is a label the rider fills in
            // themselves, which is different from one that costs nothing.
            amount: p.amount === '' ? null : parseFloat(p.amount) || 0,
            per_parcel: parseFloat(p.per_parcel) || null,
            category_id: p.category_id || null,
          })),
        // The API rejects these from anyone who can't approve advances, so
        // don't send them at all unless the fields were on screen.
        ...(canSetAdvanceLimit
          ? {
              advance_limit_enabled: form.advance_limit_enabled,
              advance_limit_amount:
                parseFloat(form.advance_limit_amount) || 0,
            }
          : {}),
      });
      setSuccess(true);
      toast.success('Settings saved');
      await load();
      setTimeout(() => setSuccess(false), 3000);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save settings');
    } finally {
      setSaving(false);
    }
  }

  if (isLoading) {
    return (
      <div className="space-y-4 max-w-4xl">
        {[1, 2, 3].map((i) => <div key={i} className="h-32 rounded-xl border bg-card animate-pulse" />)}
      </div>
    );
  }

  return (
    <div className="max-w-4xl space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Company Settings</h1>
          <p className="text-sm text-muted-foreground">
            Manage payroll defaults, categories, payment methods, and per-user permissions
          </p>
        </div>
        <Button onClick={handleSave} disabled={saving}>
          <Save className="mr-2 h-4 w-4" />
          {saving ? 'Saving...' : 'Save All Changes'}
        </Button>
      </div>

      {error && (
        <div className="flex items-start gap-2 rounded-md border border-red-200 bg-red-50 p-3">
          <AlertCircle className="h-4 w-4 text-red-600 mt-0.5 shrink-0" />
          <span className="text-sm text-red-700">{error}</span>
        </div>
      )}
      {success && (
        <div className="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 p-3">
          <CheckCircle2 className="h-4 w-4 text-emerald-600 mt-0.5 shrink-0" />
          <span className="text-sm text-emerald-700">Settings saved successfully</span>
        </div>
      )}

      <Tabs defaultValue="payroll">
        <TabsList>
          {isSuperAdmin && <TabsTrigger value="company">Company Info</TabsTrigger>}
          {isSuperAdmin && <TabsTrigger value="branding">Branding &amp; Contact</TabsTrigger>}
          <TabsTrigger value="payroll">Payroll &amp; Cash</TabsTrigger>
          <TabsTrigger value="categories">Categories</TabsTrigger>
          <TabsTrigger value="payment-methods">Payment Methods</TabsTrigger>
          {bankReconAvailable && <TabsTrigger value="banking">Banking</TabsTrigger>}
          {isSuperAdmin && <TabsTrigger value="integrations">Integrations</TabsTrigger>}
          {isAdmin && <TabsTrigger value="modules">Modules</TabsTrigger>}
          {isSuperAdmin && <TabsTrigger value="permissions">Permissions</TabsTrigger>}
          <TabsTrigger value="claude">Claude</TabsTrigger>
        </TabsList>

        {/* Open to anyone with access to the company. A connector carries the
            access of whoever issues it and not one permission more, so there
            is nothing here to keep an ordinary user from. */}
        <TabsContent value="claude">
          {companyId && <ClaudeConnectorCard companyId={companyId} />}
        </TabsContent>

        {isSuperAdmin && (
          <TabsContent value="company">
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <Building2 className="h-4 w-4" /> Company Information
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>Display Name</Label>
                    <Input
                      value={form.name}
                      onChange={(e) => setForm({ ...form, name: e.target.value })}
                      required
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Legal Name</Label>
                    <Input
                      value={form.legal_name}
                      onChange={(e) => setForm({ ...form, legal_name: e.target.value })}
                      placeholder="Optional"
                    />
                  </div>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>Vendors label</Label>
                    <Input
                      value={form.vendor_label}
                      onChange={(e) => setForm({ ...form, vendor_label: e.target.value })}
                      placeholder="Vendors / Clients"
                    />
                    <p className="text-xs text-muted-foreground">
                      What to call the vendors area for this company (e.g. "Suppliers" for retail,
                      "Clients" for courier). Drives the sidebar menu and page title. Blank = default.
                    </p>
                  </div>
                  <div className="space-y-2">
                    <Label htmlFor="company-kind">Kind of company</Label>
                    <Select value={form.profile} onValueChange={(v) => setForm({ ...form, profile: v })}>
                      <SelectTrigger id="company-kind"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {COMPANY_KINDS.map(([key, label]) => (
                          <SelectItem key={key} value={key}>{label}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                    <p className="text-xs text-muted-foreground">
                      Decides what the dashboard shows. Accounts, categories and entries stay as they are.
                      Personal finances also lets a Claude connector sort bank lines into income and expenses.
                    </p>
                  </div>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>Currency</Label>
                    <Select value={form.currency} onValueChange={(v) => setForm({ ...form, currency: v })}>
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {SUPPORTED_CURRENCIES.map((c) => (
                          <SelectItem key={c.code} value={c.code}>
                            {c.code} — {c.name}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-2">
                    <Label>Fiscal Year Start Month</Label>
                    <Select
                      value={String(form.fiscal_year_start_month)}
                      onValueChange={(v) => setForm({ ...form, fiscal_year_start_month: Number(v) })}
                    >
                      <SelectTrigger><SelectValue /></SelectTrigger>
                      <SelectContent>
                        {['January','February','March','April','May','June','July','August','September','October','November','December'].map((m, i) => (
                          <SelectItem key={i+1} value={String(i+1)}>{m}</SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>PAN</Label>
                    <Input
                      value={form.pan}
                      onChange={(e) => setForm({ ...form, pan: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>VAT Number</Label>
                    <Input
                      value={form.vat_number}
                      onChange={(e) => setForm({ ...form, vat_number: e.target.value })}
                    />
                  </div>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>Opening Balance</Label>
                    <Input
                      type="number"
                      step="0.01"
                      value={form.opening_balance}
                      onChange={(e) => setForm({ ...form, opening_balance: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="flex items-center gap-2 mt-6">
                      <input
                        type="checkbox"
                        checked={form.is_vat_registered}
                        onChange={(e) => setForm({ ...form, is_vat_registered: e.target.checked })}
                        className="h-4 w-4 rounded border-input"
                      />
                      VAT Registered
                    </Label>
                  </div>
                </div>
              </CardContent>
            </Card>
          </TabsContent>
        )}

        {isSuperAdmin && (
          <TabsContent value="branding">
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <ImageIcon className="h-4 w-4" /> Branding &amp; Contact
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="space-y-2">
                  <Label>Logo URL</Label>
                  <Input
                    type="url"
                    value={form.logo_url}
                    onChange={(e) => setForm({ ...form, logo_url: e.target.value })}
                    placeholder="https://.../logo.png"
                  />
                  {form.logo_url && (
                    <img
                      src={form.logo_url}
                      alt="logo preview"
                      className="mt-2 h-16 w-auto rounded border"
                      onError={(e) => ((e.target as HTMLImageElement).style.display = 'none')}
                    />
                  )}
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-2">
                    <Label>Email</Label>
                    <Input
                      type="email"
                      value={form.email}
                      onChange={(e) => setForm({ ...form, email: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Phone</Label>
                    <Input
                      value={form.phone}
                      onChange={(e) => setForm({ ...form, phone: e.target.value })}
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
              </CardContent>
            </Card>
          </TabsContent>
        )}

        {/* Payroll & Cash */}
        <TabsContent value="payroll">
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base">
                <Banknote className="h-4 w-4" /> Payroll &amp; Cash Defaults
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-6">
              <p className="text-xs text-muted-foreground">
                Define default deduction and bonus line items that pre-fill when creating a
                salary payment. Leave amount blank to just provide a named field.
              </p>

              <LineItemEditor
                title="Default Deductions"
                items={deductions}
                onChange={setDeductions}
                colorClass="border-red-200 bg-red-50/30"
              />

              <LineItemEditor
                title="Default Bonuses"
                items={bonuses}
                onChange={setBonuses}
                colorClass="border-emerald-200 bg-emerald-50/30"
              />
            </CardContent>
          </Card>

          {/* Advance limit — admins only, because turning it off removes the
              approval step that exists to keep them in the loop. */}
          {canSetAdvanceLimit && (
            <Card className="mt-6">
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <Wallet className="h-4 w-4" /> Advance Limit
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <p className="text-xs text-muted-foreground">
                  The most a staff member may have outstanding in advances before an admin has
                  to approve the advance. Outstanding, not lifetime — recovering an advance
                  frees the headroom back up.
                </p>

                <label className="flex items-start gap-2 rounded-md border p-3">
                  <input
                    type="checkbox"
                    className="mt-0.5"
                    checked={form.advance_limit_enabled}
                    onChange={(e) =>
                      setForm({ ...form, advance_limit_enabled: e.target.checked })
                    }
                  />
                  <span className="text-sm">
                    <span className="font-medium">Enforce an advance limit</span>
                    <span className="block text-xs text-muted-foreground">
                      Off means advances of any size go through without admin approval.
                    </span>
                  </span>
                </label>

                <div className="space-y-2">
                  <Label>Limit per staff ({form.currency})</Label>
                  <Input
                    type="number"
                    min="0"
                    step="0.01"
                    value={form.advance_limit_amount}
                    disabled={!form.advance_limit_enabled}
                    onChange={(e) =>
                      setForm({ ...form, advance_limit_amount: e.target.value })
                    }
                    className="max-w-xs"
                  />
                  <p className="text-xs text-muted-foreground">
                    Defaults to {DEFAULT_ADVANCE_LIMIT.toLocaleString()}. Advances that would
                    take a staff member past this still go through, but only with an admin's
                    explicit approval, which is stamped on the record.
                  </p>
                </div>
              </CardContent>
            </Card>
          )}

          {isAdmin && (
            <Card className="mt-6">
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <MapPin className="h-4 w-4" /> Office Check-in
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <p className="text-xs text-muted-foreground">
                  Office staff must check in at this location, within the radius below. Riders are
                  never held to it — they check in from wherever they are, and may still use this
                  pin.
                </p>

                {/* The rule fails open without a pin, which is right — an empty
                    setting must not lock everybody out of their own attendance
                    — but silently. Said out loud here, because "office staff
                    can check in from anywhere" otherwise reads as a bug. */}
                {(!form.office_lat || !form.office_lng) && (
                  <div className="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 p-3">
                    <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                    <p className="text-xs text-amber-900">
                      <strong>Location is not being enforced.</strong> Until the office
                      coordinates below are filled in, office staff can check in from anywhere.
                      The timing rules below are unaffected.
                    </p>
                  </div>
                )}

                <div className="grid gap-3 sm:grid-cols-3">
                  <div className="space-y-2">
                    <Label>Office latitude</Label>
                    <Input
                      value={form.office_lat}
                      placeholder="27.7172"
                      onChange={(e) => setForm({ ...form, office_lat: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Office longitude</Label>
                    <Input
                      value={form.office_lng}
                      placeholder="85.3240"
                      onChange={(e) => setForm({ ...form, office_lng: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Allowed radius (m)</Label>
                    <Input
                      type="number"
                      min="20"
                      max="20000"
                      value={form.office_radius_m}
                      onChange={(e) => setForm({ ...form, office_radius_m: e.target.value })}
                    />
                  </div>
                </div>
                <p className="text-xs text-muted-foreground">
                  In Google Maps, right-click the office and the first item in the menu is the
                  latitude and longitude — copy them straight in. A phone indoors is often 50m out,
                  so a tight radius mostly teaches people to stand in the car park.
                </p>

                <div className="space-y-2">
                  <Label>Time zone</Label>
                  <Select
                    value={form.timezone}
                    onValueChange={(v) => setForm({ ...form, timezone: v })}
                  >
                    <SelectTrigger className="max-w-xs">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {TIMEZONES.map((tz) => (
                        <SelectItem key={tz} value={tz}>
                          {tz}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  <p className="text-xs text-muted-foreground">
                    The clock the hours below are read against, and the one check-in and check-out
                    times are stamped in. The app itself keeps UTC, which is right for records and
                    wrong for telling whether somebody was late.
                  </p>
                </div>

                <div className="grid gap-3 sm:grid-cols-3">
                  <div className="space-y-2">
                    <Label>Default start</Label>
                    <Input
                      type="time"
                      value={form.default_check_in_time}
                      onChange={(e) => setForm({ ...form, default_check_in_time: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Default finish</Label>
                    <Input
                      type="time"
                      value={form.default_check_out_time}
                      onChange={(e) => setForm({ ...form, default_check_out_time: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label>Late grace (minutes)</Label>
                    <Input
                      type="number"
                      min="0"
                      max="240"
                      value={form.attendance_grace_minutes}
                      onChange={(e) =>
                        setForm({ ...form, attendance_grace_minutes: e.target.value })
                      }
                    />
                  </div>
                </div>
                <p className="text-xs text-muted-foreground">
                  Somebody who checks in more than the grace after the start is late. Individual
                  staff can override these hours on their own record.
                </p>

                <div className="space-y-2">
                  <Label>When somebody is late</Label>
                  <Select
                    value={form.late_action}
                    onValueChange={(v) => setForm({ ...form, late_action: v })}
                  >
                    <SelectTrigger className="max-w-xs">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="half_day">Mark a half day (half pay)</SelectItem>
                      <SelectItem value="report_only">Only record it (full pay)</SelectItem>
                    </SelectContent>
                  </Select>
                  <p className="text-xs text-muted-foreground">
                    The same applies to checking out in the app more than the grace before the
                    finish. Doing both still costs half a day, not the whole one.
                  </p>
                </div>

                <div className="space-y-2">
                  <Label>Fine for absence without approved leave</Label>
                  <div className="flex flex-wrap items-center gap-2">
                    <Select
                      value={form.absence_fine_mode}
                      onValueChange={(v) =>
                        // The number means something else under each choice.
                        setForm({ ...form, absence_fine_mode: v, absence_fine_value: v === 'days' ? '1' : '0' })
                      }
                    >
                      <SelectTrigger className="w-64">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="off">No fine</SelectItem>
                        <SelectItem value="amount">Fixed amount per day</SelectItem>
                        <SelectItem value="days">Extra days&rsquo; pay per day</SelectItem>
                      </SelectContent>
                    </Select>
                    {form.absence_fine_mode !== 'off' && (
                      <Input
                        type="number"
                        min="0"
                        max={form.absence_fine_mode === 'days' ? 5 : 99999}
                        step={form.absence_fine_mode === 'days' ? 0.5 : 1}
                        value={form.absence_fine_value}
                        onChange={(e) => setForm({ ...form, absence_fine_value: e.target.value })}
                        className="w-28"
                        aria-label="Fine per day absent"
                      />
                    )}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Added to the unpaid day itself, for each day marked Absent. Approving a leave
                    request removes it. The salary screen suggests it as a separate line, and it is
                    never taken by itself.
                  </p>
                </div>

                <div className="space-y-2">
                  <Label>Overtime</Label>
                  <Select
                    value={form.overtime_mode}
                    onValueChange={(v) => setForm({ ...form, overtime_mode: v })}
                  >
                    <SelectTrigger className="max-w-xs">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="off">Off</SelectItem>
                      <SelectItem value="after_shift">Time after the finish</SelectItem>
                      <SelectItem value="daily_hours">Time beyond daily hours</SelectItem>
                    </SelectContent>
                  </Select>
                  {form.overtime_mode === 'after_shift' && !form.default_check_out_time && (
                    <p className="text-xs text-amber-700">
                      Set a default finish above, or no overtime is counted for staff without their
                      own hours.
                    </p>
                  )}
                </div>

                {form.overtime_mode !== 'off' && (
                  <div className="grid gap-3 sm:grid-cols-4">
                    {form.overtime_mode === 'daily_hours' && (
                      <div className="space-y-2">
                        <Label>Daily hours</Label>
                        <Input
                          type="number"
                          min="1"
                          max="24"
                          step="0.5"
                          value={form.overtime_daily_hours}
                          onChange={(e) => setForm({ ...form, overtime_daily_hours: e.target.value })}
                        />
                      </div>
                    )}
                    <div className="space-y-2">
                      <Label>Minimum (minutes)</Label>
                      <Input
                        type="number"
                        min="0"
                        max="480"
                        value={form.overtime_min_minutes}
                        onChange={(e) => setForm({ ...form, overtime_min_minutes: e.target.value })}
                      />
                    </div>
                    <div className="space-y-2">
                      <Label>Round down to</Label>
                      <Select
                        value={form.overtime_round_minutes}
                        onValueChange={(v) => setForm({ ...form, overtime_round_minutes: v })}
                      >
                        <SelectTrigger>
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          <SelectItem value="0">No rounding</SelectItem>
                          <SelectItem value="15">15 minutes</SelectItem>
                          <SelectItem value="30">30 minutes</SelectItem>
                          <SelectItem value="60">1 hour</SelectItem>
                        </SelectContent>
                      </Select>
                    </div>
                    <div className="space-y-2">
                      <Label>Daily limit (minutes)</Label>
                      <Input
                        type="number"
                        min="15"
                        max="1440"
                        placeholder="No limit"
                        value={form.overtime_max_minutes}
                        onChange={(e) => setForm({ ...form, overtime_max_minutes: e.target.value })}
                      />
                    </div>
                  </div>
                )}
                {form.overtime_mode !== 'off' && (
                  <div className="space-y-2">
                    <Label>Work on a day off</Label>
                    <Select
                      value={form.overtime_all_on_off_days ? 'all' : 'same'}
                      onValueChange={(v) => setForm({ ...form, overtime_all_on_off_days: v === 'all' })}
                    >
                      <SelectTrigger className="max-w-xs">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="same">Same overtime rule as other days</SelectItem>
                        <SelectItem value="all">All of it is overtime</SelectItem>
                      </SelectContent>
                    </Select>
                    <p className="text-xs text-muted-foreground">
                      Office staff are paid for a day off whether or not they work it, so overtime is
                      the only extra pay for working one.
                    </p>
                  </div>
                )}
                <p className="text-xs text-muted-foreground">
                  Overtime waits on the Attendance page until an approver accepts it, and is never
                  added to a salary by itself. New rules apply to days recorded from now on.
                </p>

                <div className="space-y-2">
                  <Label>Weekly days off</Label>
                  <div className="flex flex-wrap gap-1.5">
                    {WEEKDAYS.map((day) => {
                      const on = form.weekly_off_days.includes(day.iso);
                      return (
                        <Button
                          key={day.iso}
                          type="button"
                          size="sm"
                          variant={on ? 'default' : 'outline'}
                          className="h-10 sm:h-7 text-xs"
                          onClick={() =>
                            setForm({
                              ...form,
                              weekly_off_days: on
                                ? form.weekly_off_days.filter((d) => d !== day.iso)
                                : [...form.weekly_off_days, day.iso].sort(),
                            })
                          }
                        >
                          {day.label}
                        </Button>
                      );
                    })}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Staff can have their own working days on their record. Nobody is marked absent
                    or late on a day off. Every other day, an
                    office staff member who never checks in is marked absent overnight.
                  </p>
                </div>

                <label className="flex items-start gap-2 rounded-md border p-3">
                  <input
                    type="checkbox"
                    className="mt-0.5"
                    checked={form.clear_inactive_staff_attendance}
                    onChange={(e) =>
                      setForm({ ...form, clear_inactive_staff_attendance: e.target.checked })
                    }
                  />
                  <span className="text-sm">
                    <span className="font-medium">
                      Clear attendance and punches for inactive staff and riders
                    </span>
                    <span className="block text-xs text-muted-foreground">
                      Inactive staff and riders drop out of the attendance and fingerprint punch
                      lists, and their punches stop making attendance. When someone is set to
                      inactive, attendance after their last working day (their leaving date, or the
                      day they were made inactive) is removed and kept in Deleted Entries, where it
                      can be restored. Days up to their last working day are kept for salary.
                    </span>
                  </span>
                </label>
              </CardContent>
            </Card>
          )}

          <Card className="mt-6">
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base">
                <ReceiptText className="h-4 w-4" /> Expense Voucher Particulars
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <p className="text-xs text-muted-foreground">
                What riders can pick from when they raise an expense voucher. Naming the
                category a particular books to means their &ldquo;Fuel&rdquo; arrives already
                classified instead of waiting for somebody to work it out. The usual amount is
                a starting figure they can change. An amount per parcel is worked out from the
                parcels the rider delivered that day, and more than that needs a reason and an
                admin.
              </p>

              <div className="space-y-2">
                {voucherParticulars.length === 0 && (
                  <p className="rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                    No particulars yet. Riders can still type their own, and the approver
                    picks the category.
                  </p>
                )}
                {voucherParticulars.map((row, i) => (
                  <div key={i} className="grid gap-2 sm:grid-cols-[1fr_110px_120px_1fr_auto]">
                    <Input
                      value={row.label}
                      placeholder="Particular, e.g. Fuel"
                      onChange={(e) =>
                        setVoucherParticulars(
                          voucherParticulars.map((r, idx) =>
                            idx === i ? { ...r, label: e.target.value } : r,
                          ),
                        )
                      }
                    />
                    <Input
                      type="number"
                      min="0"
                      step="0.01"
                      value={row.amount}
                      placeholder="Usual amt"
                      disabled={row.per_parcel !== ''}
                      onChange={(e) =>
                        setVoucherParticulars(
                          voucherParticulars.map((r, idx) =>
                            idx === i ? { ...r, amount: e.target.value } : r,
                          ),
                        )
                      }
                    />
                    <Input
                      type="number"
                      min="0"
                      step="0.01"
                      value={row.per_parcel}
                      placeholder="Per parcel"
                      onChange={(e) =>
                        setVoucherParticulars(
                          voucherParticulars.map((r, idx) =>
                            idx === i
                              ? { ...r, per_parcel: e.target.value, amount: e.target.value ? '' : r.amount }
                              : r,
                          ),
                        )
                      }
                    />
                    <Select
                      value={row.category_id || 'none'}
                      onValueChange={(v) =>
                        setVoucherParticulars(
                          voucherParticulars.map((r, idx) =>
                            idx === i ? { ...r, category_id: v === 'none' ? '' : v } : r,
                          ),
                        )
                      }
                    >
                      <SelectTrigger>
                        <SelectValue placeholder="Category" />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="none">No category</SelectItem>
                        {expenseCategories.map((c) => (
                          <SelectItem key={c.id} value={String(c.id)}>
                            {c.name}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      title="Remove"
                      onClick={() =>
                        setVoucherParticulars(voucherParticulars.filter((_, idx) => idx !== i))
                      }
                    >
                      <Trash2 className="h-4 w-4 text-red-600" />
                    </Button>
                  </div>
                ))}
              </div>

              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() =>
                  setVoucherParticulars([
                    ...voucherParticulars,
                    { label: '', amount: '', per_parcel: '', category_id: '' },
                  ])
                }
              >
                <Plus className="mr-1 h-3 w-3" /> Add particular
              </Button>
            </CardContent>
          </Card>
        </TabsContent>

        {/* Categories */}
        <TabsContent value="categories">
          <CategoriesTab companyId={companyId!} />
        </TabsContent>

        {/* Payment Methods */}
        <TabsContent value="payment-methods">
          <PaymentMethodsTab companyId={companyId!} />
        </TabsContent>

        {/* Banking — bank account CRUD, gated on the bank_recon module */}
        {bankReconAvailable && (
          <TabsContent value="banking">
            <BankAccountsManager companyId={companyId} />
          </TabsContent>
        )}

        {/* Integrations (super_admin only) */}
        {isSuperAdmin && (
          <TabsContent value="integrations">
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <LinkIcon className="h-4 w-4" /> Integrations &amp; Notifications
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="space-y-2">
                  <Label>Slack Webhook URL</Label>
                  <Input
                    value={form.slack_webhook_url}
                    onChange={(e) => setForm({ ...form, slack_webhook_url: e.target.value })}
                    placeholder="https://hooks.slack.com/services/..."
                    className="font-mono text-xs"
                  />
                  <p className="text-xs text-muted-foreground">
                    Posts approval/notification events to this channel
                  </p>
                  <div className="pt-1">
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      disabled={testingSlack || !form.slack_webhook_url}
                      onClick={async () => {
                        try {
                          setTestingSlack(true);
                          await api.post(`/companies/${companyId}/integrations/slack/test`);
                          toast.success('Test message sent — check Slack');
                        } catch (err: any) {
                          toast.error(err?.response?.data?.message || 'Test failed');
                        } finally {
                          setTestingSlack(false);
                        }
                      }}
                    >
                      {testingSlack ? 'Sending…' : 'Send test message'}
                    </Button>
                  </div>
                </div>

                <div className="space-y-2 rounded-md border p-3">
                  <div className="flex items-center justify-between">
                    <Label className="text-sm font-semibold">Notify Slack from</Label>
                    <div className="flex gap-2 text-xs">
                      <button
                        type="button"
                        className="tap-text text-primary underline"
                        onClick={() => setForm({ ...form, slack_modules: defaultSlackModules() })}
                      >
                        Enable all
                      </button>
                      <span className="text-muted-foreground">·</span>
                      <button
                        type="button"
                        className="tap-text text-primary underline"
                        onClick={() => setForm({
                          ...form,
                          slack_modules: SLACK_MODULES.reduce<Record<string, boolean>>((acc, m) => {
                            acc[m.key] = false;
                            return acc;
                          }, {}),
                        })}
                      >
                        Disable all
                      </button>
                    </div>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Pick which modules send messages to Slack. Disabled modules stay silent even when the webhook is set.
                  </p>
                  <div className="grid grid-cols-1 gap-2 pt-1 sm:grid-cols-2">
                    {SLACK_MODULES.map((m) => (
                      <label
                        key={m.key}
                        className="flex cursor-pointer items-center gap-2 rounded border bg-background px-3 py-2 text-sm hover:bg-muted/50"
                      >
                        <input
                          type="checkbox"
                          className="h-4 w-4"
                          checked={Boolean(form.slack_modules[m.key])}
                          onChange={(e) =>
                            setForm({
                              ...form,
                              slack_modules: { ...form.slack_modules, [m.key]: e.target.checked },
                            })
                          }
                        />
                        <span>{m.label}</span>
                      </label>
                    ))}
                  </div>
                </div>

                <div className="space-y-2 rounded-md border p-3">
                  <Label className="text-sm font-semibold">Slack commands (/packrs)</Label>
                  <p className="text-xs text-muted-foreground">
                    Lets linked people ask the books questions from Slack, and act on expense vouchers.
                    Everything goes through each person&apos;s own permissions and is logged. Only a
                    company admin can change these.
                  </p>
                  <label className="flex cursor-pointer items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      className="h-4 w-4"
                      checked={form.slack_commands_enabled}
                      onChange={(e) => setForm({
                        ...form,
                        slack_commands_enabled: e.target.checked,
                        slack_actions_enabled: e.target.checked ? form.slack_actions_enabled : false,
                      })}
                    />
                    <span>Allow reports from Slack</span>
                  </label>
                  <label className="flex cursor-pointer items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      className="h-4 w-4"
                      disabled={!form.slack_commands_enabled}
                      checked={form.slack_actions_enabled}
                      onChange={(e) => setForm({ ...form, slack_actions_enabled: e.target.checked })}
                    />
                    <span>Allow voucher actions from Slack (raise, verify, approve, reject)</span>
                  </label>
                </div>

                {companyId && <SlackLinkCard companyId={companyId} />}

                {companyId && <DmsStatusReportCard companyId={companyId} />}

                {companyId && <VendorMessagesCard companyId={companyId} />}

                <div className="space-y-2">
                  <Label>Notification Email</Label>
                  <Input
                    type="email"
                    value={form.notification_email}
                    onChange={(e) => setForm({ ...form, notification_email: e.target.value })}
                    placeholder="alerts@example.com"
                  />
                  <p className="text-xs text-muted-foreground">
                    Recipient for system-generated email notifications
                  </p>
                </div>
              </CardContent>
            </Card>
          </TabsContent>
        )}

        {/* Modules — enable/disable which modules the company can access (admins) */}
        {isAdmin && (
          <TabsContent value="modules">
            <ModulesTab companyId={companyId!} />
          </TabsContent>
        )}

        {/* Permissions (super_admin only) */}
        {isSuperAdmin && (
          <TabsContent value="permissions">
            <PermissionsTab companyId={companyId!} />
          </TabsContent>
        )}

      </Tabs>

      {company && (
        <Card className="bg-muted/40">
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <SettingsIcon className="h-4 w-4" /> Company Details
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-2">
            <div className="flex items-center justify-between border-b pb-2">
              <span className="text-sm text-muted-foreground">Company ID</span>
              <span className="text-sm font-medium">{company.id}</span>
            </div>
            <div className="flex items-center justify-between">
              <span className="text-sm text-muted-foreground">Created</span>
              <span className="text-sm font-medium">{formatDate(company.created_at)}</span>
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
}

const COMPANY_MODULE_LABELS: Record<string, string> = {
  gl: 'General Ledger',
  fin_stmt: 'Financial Statements',
  multi_currency: 'Multi-Currency',
  tax: 'Tax / VAT',
  ar: 'Accounts Receivable (Invoices)',
  ap: 'Accounts Payable (Bills)',
  inventory: 'Inventory',
  banking: 'Banking & Reconciliation',
  payroll: 'Payroll',
  fixed_assets: 'Assets',
  rbac: 'Roles & Permissions',
  // Sidebar features — labels mirror company-features.ts / CompanyFeature::LABELS.
  income: 'Income',
  expenses: 'Expenses',
  transactions: 'Transactions',
  payables: 'Payables',
  staff: 'Staff & Riders',
  hr: 'HR Dashboard',
  attendance: 'Attendance & Leaves',
  salary: 'Salary Payments',
  advances: 'Advances',
  daily_cash: 'Daily Cash',
  vendors: 'Vendors / Clients',
  cod_cashout: 'COD Cashout',
  intercompany: 'Intercompany',
  contra: 'Contra Entries',
  bank_recon: 'Bank Reconciliation',
  reconciliation: 'Legacy Reconciliation',
  cash_reconciliation: 'Cash Reconciliation',
  reports: 'Reports',
  dms_sync: 'DMS Sync',
  exchange_orders: 'Exchange Orders',
  // Admin-only sidebar entries.
  complaints: 'Complaints',
  audit_log: 'Audit Log',
  deleted_entries: 'Deleted Entries',
};

const COMPANY_MODULE_DESCRIPTIONS: Record<string, string> = {
  ar: 'Customer invoices and receipts.',
  ap: 'Vendor bills and payments.',
  inventory: 'Items, stock, and warehouses.',
  banking: 'Bank accounts and statement import.',
  payroll: 'Underlying payroll engine for salaries and daily cash.',
  fixed_assets: 'Asset register and depreciation.',
  rbac: 'Custom company roles and granular permissions.',
  income: 'Income entries and categories.',
  expenses: 'Expense entries and categories.',
  transactions: 'The combined all-transactions ledger view.',
  payables: 'Payables, loans, and creditor settlement.',
  staff: 'Staff and rider records, plus the staff report.',
  hr: 'HR overview dashboard.',
  attendance: 'Attendance, live locations, leave and change requests, HR reports.',
  salary: 'Salary payments and payroll summary.',
  advances: 'Staff advances and recovery.',
  daily_cash: 'Daily cash submissions and approvals.',
  vendors: 'Vendor / client directory and creditors.',
  cod_cashout: 'COD collection and cashout runs.',
  intercompany: 'Transfers between your companies.',
  contra: 'Contra entries between payment methods.',
  bank_recon: 'Match bank statement lines against entries.',
  reconciliation: 'The older reconciliation screen. Off for most companies.',
  cash_reconciliation: 'Count cash on hand against the ledger.',
  reports: 'Reports, P&L, logistics reports, and the attachments library.',
  dms_sync: 'Pull parcel data from the delivery management system.',
  exchange_orders: 'Exchanges riders log in the field, verified by the office.',
  complaints: 'Complaints lodged by staff and riders. Admins only.',
  audit_log: 'The company-wide entry history page. Admins only. Per-entry history stays available either way.',
  deleted_entries: 'Deleted-entry audit view and restore. Admins only.',
};

/**
 * How the optional modules are grouped in the UI. Anything not listed falls
 * into "Other" so a newly added module key still shows up rather than silently
 * going missing.
 */
const MODULE_GROUPS: { title: string; hint: string; keys: string[] }[] = [
  {
    title: 'Day-to-day entries',
    hint: 'The screens most people use daily.',
    keys: ['income', 'expenses', 'transactions', 'payables', 'daily_cash', 'contra', 'intercompany'],
  },
  {
    title: 'People & HR',
    hint: 'Staff, riders, attendance, and pay.',
    keys: ['staff', 'hr', 'attendance', 'salary', 'advances'],
  },
  {
    title: 'Operations',
    hint: 'Logistics and partner-facing modules.',
    keys: ['vendors', 'cod_cashout', 'exchange_orders', 'dms_sync'],
  },
  {
    title: 'Banking & reconciliation',
    hint: 'Matching money against the ledger.',
    keys: ['banking', 'bank_recon', 'cash_reconciliation', 'reconciliation'],
  },
  {
    title: 'Reporting & assets',
    hint: 'Output and long-lived records.',
    keys: ['reports', 'fixed_assets', 'inventory'],
  },
  {
    title: 'Accounting & access',
    hint: 'Ledger-level modules and permissions.',
    keys: ['ar', 'ap', 'rbac'],
  },
  {
    title: 'Admin & audit',
    hint: 'Visible to admins only, on top of these toggles.',
    keys: ['complaints', 'audit_log', 'deleted_entries'],
  },
];

interface ModuleRow {
  key: string;
  is_core: boolean;
  enabled: boolean;
}

/**
 * Enable/disable which modules a company can access. Core modules are always
 * on and shown read-only. Backed by GET/PUT /companies/{id}/modules.
 */
function ModulesTab({ companyId }: { companyId: string }) {
  const [loading, setLoading] = useState(true);
  const [modules, setModules] = useState<ModuleRow[]>([]);
  const [savingKey, setSavingKey] = useState<string | null>(null);

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get<{ data: ModuleRow[] }>(`/companies/${companyId}/modules`);
      setModules(res.data.data ?? []);
    } catch {
      toast.error('Failed to load modules');
    } finally {
      setLoading(false);
    }
  }

  async function toggle(key: string, enabled: boolean) {
    setSavingKey(key);
    setModules((ms) => ms.map((m) => (m.key === key ? { ...m, enabled } : m))); // optimistic
    try {
      await api.put(`/companies/${companyId}/modules/${key}`, { enabled });
      toast.success(`${COMPANY_MODULE_LABELS[key] ?? key} ${enabled ? 'enabled' : 'disabled'}`);
    } catch (err: any) {
      setModules((ms) => ms.map((m) => (m.key === key ? { ...m, enabled: !enabled } : m))); // revert
      toast.error(err?.response?.data?.error || 'Failed to update module');
    } finally {
      setSavingKey(null);
    }
  }

  const optional = modules.filter((m) => !m.is_core);
  const core = modules.filter((m) => m.is_core);

  // Bucket the optional modules by MODULE_GROUPS, sweeping anything unlisted
  // into a trailing "Other" group so a new backend key is never dropped.
  const grouped = (() => {
    const byKey = new Map(optional.map((m) => [m.key, m]));
    const claimed = new Set<string>();
    const groups = MODULE_GROUPS.map((g) => {
      const rows = g.keys.flatMap((k) => {
        const row = byKey.get(k);
        if (!row) return [];
        claimed.add(k);
        return [row];
      });
      return { ...g, rows };
    }).filter((g) => g.rows.length > 0);

    const leftovers = optional.filter((m) => !claimed.has(m.key));
    if (leftovers.length > 0) {
      groups.push({ title: 'Other', hint: '', keys: [], rows: leftovers });
    }
    return groups;
  })();

  const enabledCount = optional.filter((m) => m.enabled).length;

  function renderRow(m: ModuleRow) {
    return (
      <label
        key={m.key}
        className="flex cursor-pointer items-start gap-3 rounded border bg-background px-3 py-2.5 hover:bg-muted/50"
      >
        <input
          type="checkbox"
          className="mt-0.5 h-4 w-4"
          checked={m.enabled}
          disabled={savingKey === m.key}
          onChange={(e) => toggle(m.key, e.target.checked)}
        />
        <span className="min-w-0">
          <span className="block text-sm font-medium">{COMPANY_MODULE_LABELS[m.key] ?? m.key}</span>
          {COMPANY_MODULE_DESCRIPTIONS[m.key] && (
            <span className="block text-xs text-muted-foreground">
              {COMPANY_MODULE_DESCRIPTIONS[m.key]}
            </span>
          )}
        </span>
      </label>
    );
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          <SettingsIcon className="h-4 w-4" /> Company Modules
        </CardTitle>
        <p className="text-sm text-muted-foreground">
          Turn features on or off for this company. Disabling a module hides it from the sidebar for
          everyone and blocks its API. Core modules are always active.
        </p>
      </CardHeader>
      <CardContent className="space-y-4">
        {loading ? (
          <LoadingRows />
        ) : (
          <>
            <p className="text-xs text-muted-foreground">
              {enabledCount} of {optional.length} optional modules enabled.
            </p>

            {grouped.map((g) => (
              <div key={g.title}>
                <div className="mb-1.5">
                  <p className="text-xs font-medium">{g.title}</p>
                  {g.hint && <p className="text-xs text-muted-foreground">{g.hint}</p>}
                </div>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">{g.rows.map(renderRow)}</div>
              </div>
            ))}

            {core.length > 0 && (
              <div>
                <p className="mb-1.5 text-xs font-medium text-muted-foreground">
                  Core modules (always on)
                </p>
                <div className="flex flex-wrap gap-1.5">
                  {core.map((m) => (
                    <Badge key={m.key} variant="secondary">
                      {COMPANY_MODULE_LABELS[m.key] ?? m.key}
                    </Badge>
                  ))}
                </div>
              </div>
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}

function PermissionsTab({ companyId }: { companyId: string }) {
  const [loading, setLoading] = useState(true);
  const [rows, setRows] = useState<CompanyUserRow[]>([]);
  const [availableRoles, setAvailableRoles] = useState<string[]>([]);
  const [roleDetails, setRoleDetails] = useState<RoleDetail[]>([]);
  const [availableModules, setAvailableModules] = useState<string[]>([]);
  const [coreModules, setCoreModules] = useState<string[]>([]);
  const [availableActions, setAvailableActions] = useState<ModuleAction[]>([
    'view',
    'add',
    'edit',
    'delete',
    'approve',
    'comments',
  ]);
  const [roleActions, setRoleActions] = useState<Record<string, ModuleAction[]>>({});
  const [moduleExtraActions, setModuleExtraActions] = useState<Record<string, ModuleAction[]>>({});
  const [modulePages, setModulePages] = useState<ModulePages>({});
  const [addOpen, setAddOpen] = useState(false);
  const [editingUser, setEditingUser] = useState<CompanyUserRow | null>(null);

  const roleLabelMap: Record<string, string> = Object.fromEntries(
    roleDetails.map((r) => [r.key, r.label])
  );

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get<PermissionsData>(`/companies/${companyId}/company-users`);
      setRows(res.data.data);
      setAvailableRoles(res.data.available_roles);
      setRoleDetails(res.data.role_details ?? []);
      setAvailableModules(res.data.available_modules);
      setCoreModules(res.data.core_modules);
      if (Array.isArray(res.data.available_actions)) {
        setAvailableActions(res.data.available_actions);
      }
      setRoleActions(res.data.role_actions ?? {});
      setModuleExtraActions(res.data.module_extra_actions ?? {});
      setModulePages(res.data.module_pages ?? {});
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to load permissions');
    } finally {
      setLoading(false);
    }
  }

  async function handleRemove(userId: string) {
    if (!confirm('Remove this user from the company? They will lose all access.')) return;
    try {
      await api.delete(`/companies/${companyId}/company-users/${userId}`);
      toast.success('User removed');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to remove user');
    }
  }

  async function handleApplyDefaults(userId: string, role: string) {
    if (!confirm(`Grant the standard module bundle for the "${labelForRole(role, roleLabelMap)}" role? This is additive — existing grants are preserved.`)) return;
    try {
      const res = await api.post(`/companies/${companyId}/company-users/${userId}/apply-role-defaults`);
      toast.success(res.data?.message || 'Defaults applied');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to apply defaults');
    }
  }

  return (
    <div className="space-y-6">
    <RolesManager companyId={companyId} onRolesChanged={load} />

    <Card className="border-amber-200 bg-amber-50/40">
      <CardHeader className="pb-2">
        <CardTitle className="flex items-center gap-2 text-sm">
          <ShieldAlert className="h-4 w-4 text-amber-600" />
          Super-admin-only capabilities
        </CardTitle>
      </CardHeader>
      <CardContent>
        <p className="mb-2 text-xs text-muted-foreground">
          These actions are reserved for global super admins and cannot be granted through
          the role or module permissions below.
        </p>
        <ul className="space-y-1 text-xs">
          <li className="flex items-start gap-2">
            <Badge variant="outline" className="border-amber-300 text-amber-800">
              Bulk delete
            </Badge>
            <span className="text-muted-foreground">
              Permanently delete multiple Income / Expense entries at once from the
              Income and Expenses pages.
            </span>
          </li>
        </ul>
      </CardContent>
    </Card>

    <Card>
      <CardHeader>
        <div className="flex items-center justify-between">
          <CardTitle className="flex items-center gap-2 text-base">
            <ShieldCheck className="h-4 w-4" /> User Permissions
          </CardTitle>
          <Button size="sm" onClick={() => setAddOpen(true)}>
            <Plus className="mr-1 h-3.5 w-3.5" /> Add User
          </Button>
        </div>
      </CardHeader>
      <CardContent>
        <p className="mb-3 text-xs text-muted-foreground">
          Grant users access to this company and pick which modules they can use. Only
          super admins can change these settings.
        </p>
        {loading ? (
          <div className="space-y-2">
            {[1, 2, 3].map((i) => (
              <div key={i} className="h-12 rounded bg-muted animate-pulse" />
            ))}
          </div>
        ) : rows.length === 0 ? (
          <div className="py-8 text-center text-sm text-muted-foreground">
            No users have access to this company yet.
          </div>
        ) : (
          <>
          <div className="overflow-x-auto hidden sm:block">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-xs text-muted-foreground">
                  <th className="py-2 px-3 font-semibold">Name</th>
                  <th className="py-2 px-3 font-semibold">Role</th>
                  <th className="py-2 px-3 font-semibold">Modules</th>
                  <th className="py-2 px-3 text-right font-semibold">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.user_id} className="border-b last:border-0 hover:bg-muted/40">
                    <td className="py-3 px-3">
                      <div className="font-medium">{r.name}</div>
                      <div className="text-xs text-muted-foreground">{r.email}</div>
                    </td>
                    <td className="py-3 px-3">
                      <Badge variant="secondary">{labelForRole(r.role, roleLabelMap)}</Badge>
                    </td>
                    <td className="py-3 px-3">
                      {r.global_role === 'super_admin' ? (
                        <span className="text-xs text-muted-foreground">All (super admin)</span>
                      ) : Object.keys(r.modules).length === 0 ? (
                        <span className="text-xs text-muted-foreground">None</span>
                      ) : (
                        <div className="flex flex-wrap gap-1">
                          {Object.entries(r.modules).map(([m, acts]) => (
                            <Badge key={m} variant="outline" className="text-[10px]">
                              {MODULE_LABELS[m] ?? m} · {acts.length}/{modulePages[m]?.actions.length ?? 6}
                            </Badge>
                          ))}
                        </div>
                      )}
                    </td>
                    <td className="py-3 px-3 text-right">
                      {ROLES_WITH_DEFAULT_BUNDLE.has(r.role) && (
                        <Button
                          size="sm"
                          variant="ghost"
                          title={`Apply ${labelForRole(r.role, roleLabelMap)} default modules`}
                          onClick={() => handleApplyDefaults(r.user_id, r.role)}
                        >
                          <Zap className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      <Button aria-label="Edit"
                        size="sm"
                        variant="ghost"
                        onClick={() => setEditingUser(r)}
                      >
                        <Pencil className="h-3.5 w-3.5" />
                      </Button>
                      <Button aria-label="Delete"
                        size="sm"
                        variant="ghost"
                        className="text-red-600 hover:text-red-700"
                        onClick={() => handleRemove(r.user_id)}
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="space-y-3 sm:hidden">
            {rows.map((r) => (
              <div key={r.user_id} className="rounded-lg border bg-card p-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="break-words font-medium">{r.name}</p>
                    <p className="text-xs text-muted-foreground">{r.email}</p>
                  </div>
                  <Badge variant="secondary" className="shrink-0">
                    {labelForRole(r.role, roleLabelMap)}
                  </Badge>
                </div>
                <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                  <span className="font-medium">Modules:</span>
                  {r.global_role === 'super_admin' ? (
                    <span>All (super admin)</span>
                  ) : Object.keys(r.modules).length === 0 ? (
                    <span>None</span>
                  ) : (
                    Object.entries(r.modules).map(([m, acts]) => (
                      <Badge key={m} variant="outline" className="text-[10px]">
                        {MODULE_LABELS[m] ?? m} · {acts.length}/{modulePages[m]?.actions.length ?? 6}
                      </Badge>
                    ))
                  )}
                </div>
                <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                  {ROLES_WITH_DEFAULT_BUNDLE.has(r.role) && (
                    <Button
                      size="sm"
                      variant="ghost"
                      title={`Apply ${labelForRole(r.role, roleLabelMap)} default modules`}
                      onClick={() => handleApplyDefaults(r.user_id, r.role)}
                    >
                      <Zap className="h-3.5 w-3.5" />
                    </Button>
                  )}
                  <Button aria-label="Edit"
                    size="sm"
                    variant="ghost"
                    onClick={() => setEditingUser(r)}
                  >
                    <Pencil className="h-3.5 w-3.5" />
                  </Button>
                  <Button aria-label="Delete"
                    size="sm"
                    variant="ghost"
                    className="text-red-600 hover:text-red-700"
                    onClick={() => handleRemove(r.user_id)}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </Button>
                </div>
              </div>
            ))}
          </div>
          </>
        )}
      </CardContent>

      <AddUserDialog
        open={addOpen}
        onClose={() => setAddOpen(false)}
        companyId={companyId}
        availableRoles={availableRoles}
        roleLabelMap={roleLabelMap}
        availableModules={availableModules}
        coreModules={coreModules}
        availableActions={availableActions}
        moduleExtraActions={moduleExtraActions}
        modulePages={modulePages}
        roleActions={roleActions}
        onSaved={load}
      />

      <EditUserDialog
        user={editingUser}
        onClose={() => setEditingUser(null)}
        companyId={companyId}
        availableRoles={availableRoles}
        roleLabelMap={roleLabelMap}
        availableModules={availableModules}
        coreModules={coreModules}
        availableActions={availableActions}
        moduleExtraActions={moduleExtraActions}
        modulePages={modulePages}
        roleActions={roleActions}
        onSaved={load}
      />
    </Card>
    </div>
  );
}

function RolesManager({
  companyId,
  onRolesChanged,
}: {
  companyId: string;
  onRolesChanged: () => void;
}) {
  const [roles, setRoles] = useState<RoleDetail[]>([]);
  const [loading, setLoading] = useState(true);
  const [newLabel, setNewLabel] = useState('');
  const [saving, setSaving] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editLabel, setEditLabel] = useState('');

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get<{ data: (RoleDetail & { id: string })[] }>(
        `/companies/${companyId}/company-roles`
      );
      setRoles(res.data.data);
    } catch {
      toast.error('Failed to load roles');
    } finally {
      setLoading(false);
    }
  }

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault();
    if (!newLabel.trim()) return;
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/company-roles`, { label: newLabel.trim() });
      toast.success('Role added');
      setNewLabel('');
      await load();
      onRolesChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add role');
    } finally {
      setSaving(false);
    }
  }

  async function handleSaveEdit(id: string) {
    try {
      await api.put(`/companies/${companyId}/company-roles/${id}`, { label: editLabel.trim() });
      toast.success('Role renamed');
      setEditingId(null);
      await load();
      onRolesChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to rename');
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this role?')) return;
    try {
      await api.delete(`/companies/${companyId}/company-roles/${id}`);
      toast.success('Role deleted');
      await load();
      onRolesChanged();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          <ShieldCheck className="h-4 w-4" /> Roles
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <p className="text-xs text-muted-foreground">
          Roles are labels you assign to users in this company. Actual permissions are set per
          user in the matrix below. System roles can't be renamed or deleted.
        </p>
        <form onSubmit={handleAdd} className="grid grid-cols-[1fr_auto] gap-2">
          <Input
            value={newLabel}
            onChange={(e) => setNewLabel(e.target.value)}
            placeholder="New role name (e.g. Manager, Auditor)"
          />
          <Button type="submit" disabled={saving || !newLabel.trim()}>
            <Plus className="mr-1 h-3.5 w-3.5" /> Add Role
          </Button>
        </form>

        {loading ? (
          <div className="space-y-2">
            {[1, 2, 3].map((i) => (
              <div key={i} className="h-8 rounded bg-muted animate-pulse" />
            ))}
          </div>
        ) : (
          <ul className="divide-y rounded-md border">
            {roles.map((r: any) => (
              <li key={r.id} className="flex items-center justify-between gap-2 px-3 py-2">
                {editingId === r.id ? (
                  <>
                    <Input
                      value={editLabel}
                      onChange={(e) => setEditLabel(e.target.value)}
                      className="flex-1"
                    />
                    <Button size="sm" onClick={() => handleSaveEdit(r.id)}>
                      Save
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>
                      Cancel
                    </Button>
                  </>
                ) : (
                  <>
                    <div className="flex items-center gap-2">
                      <span className="font-medium text-sm">{r.label}</span>
                      {r.is_system && (
                        <Badge variant="outline" className="text-[9px]">
                          system
                        </Badge>
                      )}
                    </div>
                    <div className="flex items-center gap-1">
                      {!r.is_system && (
                        <>
                          <Button aria-label="Edit"
                            size="sm"
                            variant="ghost"
                            onClick={() => {
                              setEditingId(r.id);
                              setEditLabel(r.label);
                            }}
                          >
                            <Pencil className="h-3.5 w-3.5" />
                          </Button>
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(r.id)}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        </>
                      )}
                    </div>
                  </>
                )}
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}

interface CandidateUser {
  id: string;
  name: string;
  email: string;
  role: string;
}

function AddUserDialog({
  open,
  onClose,
  companyId,
  availableRoles,
  roleLabelMap,
  availableModules,
  coreModules,
  availableActions,
  moduleExtraActions,
  modulePages,
  roleActions,
  onSaved,
}: {
  open: boolean;
  onClose: () => void;
  companyId: string;
  availableRoles: string[];
  roleLabelMap: Record<string, string>;
  availableModules: string[];
  coreModules: string[];
  availableActions: ModuleAction[];
  moduleExtraActions: Record<string, ModuleAction[]>;
  modulePages: ModulePages;
  roleActions: Record<string, ModuleAction[]>;
  onSaved: () => void;
}) {
  const [candidates, setCandidates] = useState<CandidateUser[]>([]);
  const [userId, setUserId] = useState('');
  const [role, setRole] = useState('');
  const [grants, setGrants] = useState<Record<string, ModuleAction[]>>({});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    setUserId('');
    setRole(availableRoles[0] ?? '');
    setGrants({});
    loadCandidates();
  }, [open]);

  async function loadCandidates() {
    try {
      const res = await api.get<{ data: CandidateUser[] }>(
        `/companies/${companyId}/company-users/candidates`
      );
      setCandidates(res.data.data);
    } catch {
      toast.error('Failed to load users');
    }
  }

  async function handleSave() {
    if (!userId || !role) {
      toast.error('Select a user and role');
      return;
    }
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/company-users`, {
        user_id: userId,
        role,
        modules: grants,
      });
      toast.success('User added');
      onSaved();
      onClose();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add user');
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={(v) => !v && onClose()}>
      <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Add User to Company</DialogTitle>
          <DialogDescription>
            Pick an existing user, assign a role, and choose which modules they can access.
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <Label>User</Label>
            <Select value={userId} onValueChange={setUserId}>
              <SelectTrigger>
                <SelectValue placeholder="Select a user" />
              </SelectTrigger>
              <SelectContent>
                {candidates.length === 0 ? (
                  <div className="px-3 py-2 text-xs text-muted-foreground">
                    No users available
                  </div>
                ) : (
                  candidates.map((u) => (
                    <SelectItem key={u.id} value={u.id}>
                      {u.name} — {u.email}
                    </SelectItem>
                  ))
                )}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-2">
            <Label>Role</Label>
            <Select value={role} onValueChange={setRole}>
              <SelectTrigger>
                <SelectValue placeholder="Select a role" />
              </SelectTrigger>
              <SelectContent>
                {availableRoles.map((r) => (
                  <SelectItem key={r} value={r}>
                    {labelForRole(r, roleLabelMap)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <ModulePicker
            availableModules={availableModules}
            coreModules={coreModules}
            availableActions={availableActions}
            moduleExtraActions={moduleExtraActions}
            modulePages={modulePages}
            roleActions={roleActions}
            role={role}
            grants={grants}
            onChange={setGrants}
          />
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={onClose} disabled={saving}>
              Cancel
            </Button>
            <Button onClick={handleSave} disabled={saving}>
              {saving ? 'Adding...' : 'Add User'}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}

function EditUserDialog({
  user,
  onClose,
  companyId,
  availableRoles,
  roleLabelMap,
  availableModules,
  coreModules,
  availableActions,
  moduleExtraActions,
  modulePages,
  roleActions,
  onSaved,
}: {
  user: CompanyUserRow | null;
  onClose: () => void;
  companyId: string;
  availableRoles: string[];
  roleLabelMap: Record<string, string>;
  availableModules: string[];
  coreModules: string[];
  availableActions: ModuleAction[];
  moduleExtraActions: Record<string, ModuleAction[]>;
  modulePages: ModulePages;
  roleActions: Record<string, ModuleAction[]>;
  onSaved: () => void;
}) {
  const [role, setRole] = useState('');
  const [grants, setGrants] = useState<Record<string, ModuleAction[]>>({});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!user) return;
    setRole(user.role);
    setGrants({ ...(user.modules ?? {}) });
  }, [user]);

  async function handleSave() {
    if (!user) return;
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}/company-users/${user.user_id}`, {
        role,
        modules: grants,
      });
      toast.success('Permissions updated');
      onSaved();
      onClose();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog open={Boolean(user)} onOpenChange={(v) => !v && onClose()}>
      <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Edit Permissions — {user?.name}</DialogTitle>
          <DialogDescription>
            Update this user's role and module access for this company.
          </DialogDescription>
        </DialogHeader>
        {user?.global_role === 'super_admin' ? (
          <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            This user is a super admin and always has full access — module toggles are
            ignored.
          </div>
        ) : null}
        <div className="space-y-4">
          <div className="space-y-2">
            <Label>Role</Label>
            <Select value={role} onValueChange={setRole}>
              <SelectTrigger>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {availableRoles.map((r) => (
                  <SelectItem key={r} value={r}>
                    {labelForRole(r, roleLabelMap)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <ModulePicker
            availableModules={availableModules}
            coreModules={coreModules}
            availableActions={availableActions}
            moduleExtraActions={moduleExtraActions}
            modulePages={modulePages}
            roleActions={roleActions}
            role={role}
            grants={grants}
            onChange={setGrants}
          />
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={onClose} disabled={saving}>
              Cancel
            </Button>
            <Button onClick={handleSave} disabled={saving}>
              {saving ? 'Saving...' : 'Save'}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}

function ModulePicker({
  availableModules,
  coreModules,
  availableActions,
  moduleExtraActions,
  modulePages,
  roleActions,
  role,
  grants,
  onChange,
}: {
  availableModules: string[];
  coreModules: string[];
  availableActions: ModuleAction[];
  moduleExtraActions: Record<string, ModuleAction[]>;
  modulePages: ModulePages;
  roleActions: Record<string, ModuleAction[]>;
  role: string;
  grants: Record<string, ModuleAction[]>;
  onChange: (next: Record<string, ModuleAction[]>) => void;
}) {
  // Allowed actions for the currently-selected role. Custom (non-system) roles
  // have no entry in roleActions and fall back to the full available set.
  const allowedActions: ModuleAction[] = roleActions[role] ?? availableActions;

  /**
   * Actions that live on a single module get a column of their own, blank and
   * disabled on every other row. Verify means something on Expense Vouchers
   * and nowhere else, and a column that is empty for twenty-seven modules is
   * still clearer than hiding the only place it can be granted.
   */
  const extraColumns: ModuleAction[] = Array.from(
    new Set(Object.values(moduleExtraActions).flat()),
  ).filter((a) => !availableActions.includes(a));

  const columns: ModuleAction[] = [...availableActions, ...extraColumns];

  /** Does this action exist on this module at all? */
  const appliesTo = (module: string, action: ModuleAction) =>
    modulePages[module]
      ? modulePages[module].actions.includes(action)
      : availableActions.includes(action) || (moduleExtraActions[module] ?? []).includes(action);

  // Each page right after the module it belongs to.
  const rows = availableModules
    .filter((key) => !modulePages[key])
    .flatMap((key) => [key, ...availableModules.filter((k) => modulePages[k]?.under === key)]);

  // Drop any grants that exceed the role's allowed actions when the role
  // changes — keeps the UI honest with what the backend will persist.
  useEffect(() => {
    let dirty = false;
    const next: Record<string, ModuleAction[]> = {};
    for (const [mod, actions] of Object.entries(grants)) {
      const filtered = actions.filter((a) => allowedActions.includes(a));
      if (filtered.length !== actions.length) dirty = true;
      if (filtered.length > 0) next[mod] = filtered;
    }
    if (dirty) onChange(next);
  }, [role]);

  function setActions(module: string, actions: ModuleAction[]) {
    const next = { ...grants };
    if (actions.length === 0) {
      delete next[module];
    } else {
      next[module] = actions;
    }
    onChange(next);
  }

  function toggleAction(module: string, action: ModuleAction) {
    if (!allowedActions.includes(action) || !appliesTo(module, action)) return;
    const current = grants[module] ?? [];
    if (current.includes(action)) {
      setActions(module, current.filter((a) => a !== action));
    } else {
      setActions(module, [...current, action]);
    }
  }

  function toggleAll(module: string, allOn: boolean) {
    setActions(
      module,
      allOn ? [] : allowedActions.filter((a) => appliesTo(module, a)),
    );
  }

  const restricted = allowedActions.length < availableActions.length;

  return (
    <div className="space-y-2">
      <Label>Module Permissions</Label>
      {restricted && (
        <p className="text-[11px] text-muted-foreground">
          The selected role only allows: {allowedActions.map((a) => ACTION_LABELS[a] ?? a).join(', ')}.
          Other actions are disabled.
        </p>
      )}
      <p className="text-[11px] text-muted-foreground">
        An indented page needs a tick of its own. The module above it does not open it.
      </p>
      <div className="max-h-[55vh] overflow-auto rounded-md border">
        <table className="w-full text-xs">
          <thead>
            <tr className="border-b bg-muted/60 text-left">
              <th className="py-2 px-3 font-semibold">Module</th>
              {columns.map((a) => (
                <th
                  key={a}
                  className={`px-2 py-2 text-center font-semibold capitalize ${
                    allowedActions.includes(a) ? '' : 'text-muted-foreground/60'
                  }`}
                >
                  {ACTION_LABELS[a] ?? a}
                </th>
              ))}
              <th className="px-2 py-2 text-center font-semibold">All</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((key) => {
              const isCore = coreModules.includes(key);
              const current = grants[key] ?? [];
              // "All" means every column is granted, not just the role-allowed
              // ones. Otherwise viewer (allowed: ['view']) would light up the
              // All checkbox the moment View was ticked, which reads as the
              // UI auto-selecting everything.
              const applicable = columns.filter((a) => appliesTo(key, a));
              const allOn =
                applicable.length > 0 && applicable.every((a) => current.includes(a));
              return (
                <tr key={key} className="border-b last:border-0 hover:bg-muted/30">
                  <td className="py-2 px-3">
                    <div className={`flex items-center gap-2 ${modulePages[key] ? 'border-l-2 pl-3 ml-1' : ''}`}>
                      <span>{MODULE_LABELS[key] ?? key}</span>
                      {isCore && (
                        <Badge variant="outline" className="text-[9px]">
                          always on
                        </Badge>
                      )}
                    </div>
                  </td>
                  {columns.map((a) => {
                    const here = appliesTo(key, a);
                    const allowed = here && allowedActions.includes(a);
                    return (
                      <td key={a} className="px-2 py-2 text-center">
                        {here ? (
                          <input
                            type="checkbox"
                            checked={allowed && current.includes(a)}
                            disabled={!allowed}
                            onChange={() => toggleAction(key, a)}
                            className="h-4 w-4 rounded border-input disabled:opacity-40"
                          />
                        ) : (
                          // Not a permission this module has, so there is
                          // nothing to tick rather than something switched off.
                          <span className="text-muted-foreground/30">—</span>
                        )}
                      </td>
                    );
                  })}
                  <td className="px-2 py-2 text-center">
                    <input
                      type="checkbox"
                      checked={allOn}
                      // The All toggle is only meaningful for roles that can
                      // grant every action. For restricted roles (e.g. viewer)
                      // we still let it act as "select every allowed action",
                      // but mark it visually muted via the title — and it
                      // will never read as `checked` because allOn is now
                      // computed against the full action set.
                      disabled={allowedActions.length === 0}
                      title={
                        restricted
                          ? `Selects every action this module has that the role allows`
                          : 'Toggle every action'
                      }
                      onChange={() => toggleAll(key, allOn)}
                      className="h-4 w-4 rounded border-input disabled:opacity-40"
                    />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </div>
  );
}

interface CategoryRow {
  id: string;
  name: string;
  type: string;
  parent_id?: string | null;
  transactions_count: number;
}

interface CategoryTypeMeta {
  key: string;
  label: string;
}

function CategoriesTab({ companyId }: { companyId: string }) {
  const { user } = useAuth();
  const isSuperAdmin = user?.role === 'super_admin';
  const [loading, setLoading] = useState(true);
  const [categories, setCategories] = useState<CategoryRow[]>([]);
  const [types, setTypes] = useState<CategoryTypeMeta[]>([
    { key: 'income', label: 'Income' },
    { key: 'expense', label: 'Expense' },
  ]);
  const [name, setName] = useState('');
  const [type, setType] = useState<string>('expense');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setLoading(true);
      const [metaRes, listRes] = await Promise.all([
        api.get<{ types: CategoryTypeMeta[] }>(`/companies/${companyId}/categories/meta`),
        api.get(`/companies/${companyId}/categories`),
      ]);
      const metaTypes = Array.isArray(metaRes.data?.types) ? metaRes.data.types : [];
      if (metaTypes.length > 0) {
        setTypes(metaTypes);
        if (!metaTypes.some((t) => t.key === type)) {
          setType(metaTypes[0].key);
        }
      }
      const list = listRes.data?.data ?? listRes.data;
      const flat: CategoryRow[] = [];
      const pushWithChildren = (nodes: any[], t: string) => {
        for (const n of Array.isArray(nodes) ? nodes : []) {
          flat.push({
            id: String(n.id),
            name: n.name,
            type: t,
            parent_id: n.parent_id ?? null,
            transactions_count: Number(n.transactions_count ?? 0),
          });
          if (Array.isArray(n.children)) pushWithChildren(n.children, t);
        }
      };
      // The list endpoint returns parents only with children embedded, and
      // each row carries its own type — preserve that on the flatten.
      for (const node of Array.isArray(list) ? list : []) {
        pushWithChildren([node], String(node.type));
      }
      setCategories(flat);
    } catch {
      toast.error('Failed to load categories');
    } finally {
      setLoading(false);
    }
  }

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault();
    if (!name.trim()) return;
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/categories`, { name: name.trim(), type });
      toast.success('Category added');
      setName('');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add category');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this category?')) return;
    try {
      await api.delete(`/companies/${companyId}/categories/${id}`);
      toast.success('Deleted');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          <FolderTree className="h-4 w-4" /> Categories
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-6">
        <form onSubmit={handleAdd} className="grid grid-cols-[1fr_220px_auto] gap-2">
          <Input
            value={name}
            onChange={(e) => setName(e.target.value)}
            placeholder="Category name"
          />
          <Select value={type} onValueChange={setType}>
            <SelectTrigger>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {types.map((t) => (
                <SelectItem key={t.key} value={t.key}>
                  {t.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <Button type="submit" disabled={saving || !name.trim()}>
            <Plus className="mr-1 h-3.5 w-3.5" /> Add
          </Button>
        </form>

        {loading ? (
          <div className="space-y-2">
            {[1, 2, 3].map((i) => (
              <div key={i} className="h-8 rounded bg-muted animate-pulse" />
            ))}
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            {types.map((t) => {
              const rows = categories.filter((c) => c.type === t.key);
              if (rows.length === 0 && !['income', 'expense'].includes(t.key)) {
                // Hide empty module sections to keep the page tight; income
                // and expense always render so the legacy UX is preserved.
                return null;
              }
              return (
                <CategoryList
                  key={t.key}
                  title={t.label}
                  rows={rows}
                  onDelete={handleDelete}
                  isSuperAdmin={isSuperAdmin}
                />
              );
            })}
          </div>
        )}
      </CardContent>
    </Card>
  );
}

function CategoryList({
  title,
  rows,
  onDelete,
  isSuperAdmin,
}: {
  title: string;
  rows: CategoryRow[];
  onDelete: (id: string) => void;
  isSuperAdmin: boolean;
}) {
  return (
    <div className="rounded-md border">
      <div className="border-b bg-muted/40 px-3 py-2 text-xs font-medium text-muted-foreground">
        {title} ({rows.length})
      </div>
      {rows.length === 0 ? (
        <div className="px-3 py-6 text-center text-xs text-muted-foreground">
          No {title.toLowerCase()} categories
        </div>
      ) : (
        <ul className="divide-y">
          {rows.map((c) => {
            const locked = c.transactions_count > 0 && !isSuperAdmin;
            return (
              <li key={c.id} className="flex items-center justify-between px-3 py-2 text-sm">
                <span className={c.parent_id ? 'pl-4 text-muted-foreground' : 'font-medium'}>
                  {c.parent_id && '↳ '}
                  {c.name}
                  {c.transactions_count > 0 && (
                    <span className="ml-2 text-xs text-muted-foreground">
                      · {c.transactions_count} txn{c.transactions_count === 1 ? '' : 's'}
                    </span>
                  )}
                </span>
                {locked ? (
                  <span
                    title="This category has transactions linked. Only a super admin can delete it."
                    className="text-xs text-muted-foreground"
                  >
                    locked
                  </span>
                ) : (
                  <Button aria-label="Delete"
                    size="sm"
                    variant="ghost"
                    className="text-red-600 hover:text-red-700"
                    onClick={() => onDelete(c.id)}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </Button>
                )}
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}

interface BankAccountOption {
  id: string;
  account_name?: string;
  bank_name?: string;
  account_number?: string;
}

interface PaymentMethodRow {
  id: string;
  key: string;
  label: string;
  opening_balance: number;
  is_active: boolean;
  bank_account_id?: string | null;
  bank_account?: BankAccountOption | null;
}

/** "Nabil Bank · Main Current" style label for a linked bank account. */
function bankLabel(b?: BankAccountOption | null): string {
  if (!b) return '';
  return [b.bank_name, b.account_name || b.account_number].filter(Boolean).join(' · ');
}

function PaymentMethodsTab({ companyId }: { companyId: string }) {
  // Bank accounts sit behind the banking module; this tab is reachable
  // regardless, so the fetch has to be conditional or it 404s on every load.
  const { has: hasFeature, loading: featuresLoading } = useCompanyFeatures(companyId);
  const [loading, setLoading] = useState(true);
  const [rows, setRows] = useState<PaymentMethodRow[]>([]);
  const [bankAccounts, setBankAccounts] = useState<BankAccountOption[]>([]);
  const [label, setLabel] = useState('');
  const [openingBalance, setOpeningBalance] = useState('0');
  const [bankAccountId, setBankAccountId] = useState('');
  const [saving, setSaving] = useState(false);
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editForm, setEditForm] = useState({ label: '', opening_balance: '0', is_active: true, bank_account_id: '' });

  useEffect(() => {
    // Same race as the transactions page: hasFeature answers false until
    // /my-features resolves, so loading first would skip the bank-account
    // fetch for companies that do have banking.
    if (featuresLoading) return;
    load();
  }, [companyId, featuresLoading]);

  async function load() {
    try {
      setLoading(true);
      const [pmRes, baRes] = await Promise.all([
        api.get(`/companies/${companyId}/payment-methods`),
        // Banking is opt-in; Settings is always reachable, so without this the
        // page 404s on every load for a company that doesn't use banking.
        hasFeature('banking') || hasFeature('bank_recon')
          ? api.get(`/companies/${companyId}/bank-accounts`).catch(() => ({ data: [] }))
          : Promise.resolve({ data: [] }),
      ]);
      const p = pmRes.data?.data ?? pmRes.data;
      setRows(Array.isArray(p) ? p : []);
      const b = baRes.data?.data ?? baRes.data;
      setBankAccounts(Array.isArray(b) ? b : []);
    } catch {
      toast.error('Failed to load payment methods');
    } finally {
      setLoading(false);
    }
  }

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault();
    if (!label.trim()) return;
    try {
      setSaving(true);
      await api.post(`/companies/${companyId}/payment-methods`, {
        label: label.trim(),
        opening_balance: parseFloat(openingBalance) || 0,
        bank_account_id: bankAccountId || null,
      });
      toast.success('Payment method added');
      setLabel('');
      setOpeningBalance('0');
      setBankAccountId('');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: string) {
    if (!confirm('Delete this payment method?')) return;
    try {
      await api.delete(`/companies/${companyId}/payment-methods/${id}`);
      toast.success('Deleted');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete');
    }
  }

  function openEdit(m: PaymentMethodRow) {
    setEditingId(m.id);
    setEditForm({
      label: m.label,
      opening_balance: String(m.opening_balance ?? 0),
      is_active: m.is_active,
      bank_account_id: m.bank_account_id ?? '',
    });
  }

  async function handleSaveEdit() {
    if (!editingId) return;
    try {
      await api.put(`/companies/${companyId}/payment-methods/${editingId}`, {
        label: editForm.label.trim(),
        opening_balance: parseFloat(editForm.opening_balance) || 0,
        is_active: editForm.is_active,
        bank_account_id: editForm.bank_account_id || null,
      });
      toast.success('Updated');
      setEditingId(null);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update');
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          <Wallet className="h-4 w-4" /> Payment Methods
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-6">
        <form onSubmit={handleAdd} className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_150px_1fr_auto]">
          <Input
            value={label}
            onChange={(e) => setLabel(e.target.value)}
            placeholder="Method name (e.g. Esewa, Khalti)"
          />
          <Input
            type="number"
            step="0.01"
            value={openingBalance}
            onChange={(e) => setOpeningBalance(e.target.value)}
            placeholder="Opening balance"
          />
          <select
            value={bankAccountId}
            onChange={(e) => setBankAccountId(e.target.value)}
            className="h-10 rounded-md border border-input bg-background px-3 text-sm"
            title="Link to a bank account (optional)"
          >
            <option value="">No bank link</option>
            {bankAccounts.map((b) => (
              <option key={b.id} value={b.id}>
                {bankLabel(b)}
              </option>
            ))}
          </select>
          <Button type="submit" disabled={saving || !label.trim()}>
            <Plus className="mr-1 h-3.5 w-3.5" /> Add
          </Button>
        </form>

        {loading ? (
          <div className="space-y-2">
            {[1, 2, 3].map((i) => (
              <div key={i} className="h-10 rounded bg-muted animate-pulse" />
            ))}
          </div>
        ) : rows.length === 0 ? (
          <div className="py-6 text-center text-sm text-muted-foreground">
            No custom payment methods yet. Add one above.
          </div>
        ) : (
          <>
          <div className="overflow-x-auto hidden sm:block">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b text-left text-xs text-muted-foreground">
                  <th className="py-2 px-3 font-semibold">Method</th>
                  <th className="py-2 px-3 font-semibold text-right">Opening Balance</th>
                  <th className="py-2 px-3 font-semibold">Bank Account</th>
                  <th className="py-2 px-3 font-semibold">Active</th>
                  <th className="py-2 px-3 font-semibold text-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((m) =>
                  editingId === m.id ? (
                    <tr key={m.id} className="border-b bg-muted/40">
                      <td className="py-2 px-3">
                        <Input
                          value={editForm.label}
                          onChange={(e) => setEditForm({ ...editForm, label: e.target.value })}
                        />
                      </td>
                      <td className="py-2 px-3">
                        <Input
                          type="number"
                          step="0.01"
                          value={editForm.opening_balance}
                          onChange={(e) =>
                            setEditForm({ ...editForm, opening_balance: e.target.value })
                          }
                          className="text-right"
                        />
                      </td>
                      <td className="py-2 px-3">
                        <select
                          value={editForm.bank_account_id}
                          onChange={(e) => setEditForm({ ...editForm, bank_account_id: e.target.value })}
                          className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                        >
                          <option value="">No bank link</option>
                          {bankAccounts.map((b) => (
                            <option key={b.id} value={b.id}>
                              {bankLabel(b)}
                            </option>
                          ))}
                        </select>
                      </td>
                      <td className="py-2 px-3">
                        <input
                          type="checkbox"
                          checked={editForm.is_active}
                          onChange={(e) =>
                            setEditForm({ ...editForm, is_active: e.target.checked })
                          }
                          className="h-4 w-4 rounded border-input"
                        />
                      </td>
                      <td className="py-2 px-3 text-right">
                        <Button size="sm" onClick={handleSaveEdit}>
                          Save
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => setEditingId(null)}
                        >
                          Cancel
                        </Button>
                      </td>
                    </tr>
                  ) : (
                    <tr key={m.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{m.label}</td>
                      <td className="py-3 px-3 text-right">
                        {Number(m.opening_balance).toLocaleString(undefined, {
                          minimumFractionDigits: 2,
                          maximumFractionDigits: 2,
                        })}
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">
                        {m.bank_account ? bankLabel(m.bank_account) : <span className="text-xs">—</span>}
                      </td>
                      <td className="py-3 px-3">
                        <Badge variant={m.is_active ? 'default' : 'outline'}>
                          {m.is_active ? 'Active' : 'Inactive'}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(m)}>
                          <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        <Button aria-label="Delete"
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => handleDelete(m.id)}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      </td>
                    </tr>
                  )
                )}
              </tbody>
            </table>
          </div>

          <div className="space-y-3 sm:hidden">
            {rows.map((m) =>
              editingId === m.id ? (
                <div key={m.id} className="rounded-lg border bg-muted/40 p-3 space-y-2">
                  <div className="space-y-1">
                    <Label className="text-xs">Method</Label>
                    <Input
                      value={editForm.label}
                      onChange={(e) => setEditForm({ ...editForm, label: e.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Opening Balance</Label>
                    <Input
                      type="number"
                      step="0.01"
                      value={editForm.opening_balance}
                      onChange={(e) =>
                        setEditForm({ ...editForm, opening_balance: e.target.value })
                      }
                      className="text-right"
                    />
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs">Bank Account</Label>
                    <select
                      value={editForm.bank_account_id}
                      onChange={(e) => setEditForm({ ...editForm, bank_account_id: e.target.value })}
                      className="h-10 w-full rounded-md border border-input bg-background px-2 text-sm"
                    >
                      <option value="">No bank link</option>
                      {bankAccounts.map((b) => (
                        <option key={b.id} value={b.id}>
                          {bankLabel(b)}
                        </option>
                      ))}
                    </select>
                  </div>
                  <label className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={editForm.is_active}
                      onChange={(e) =>
                        setEditForm({ ...editForm, is_active: e.target.checked })
                      }
                      className="h-4 w-4 rounded border-input"
                    />
                    Active
                  </label>
                  <div className="flex items-center justify-end gap-1 border-t pt-2">
                    <Button size="sm" onClick={handleSaveEdit}>
                      Save
                    </Button>
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => setEditingId(null)}
                    >
                      Cancel
                    </Button>
                  </div>
                </div>
              ) : (
                <div key={m.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{m.label}</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">
                      {Number(m.opening_balance).toLocaleString(undefined, {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                      })}
                    </p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className="flex items-center gap-1">
                      Active:{' '}
                      <Badge variant={m.is_active ? 'default' : 'outline'}>
                        {m.is_active ? 'Active' : 'Inactive'}
                      </Badge>
                    </span>
                    {m.bank_account && <span>Bank: {bankLabel(m.bank_account)}</span>}
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEdit(m)}>
                      <Pencil className="h-3.5 w-3.5" />
                    </Button>
                    <Button aria-label="Delete"
                      size="sm"
                      variant="ghost"
                      className="text-red-600 hover:text-red-700"
                      onClick={() => handleDelete(m.id)}
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </Button>
                  </div>
                </div>
              )
            )}
          </div>
          </>
        )}
      </CardContent>
    </Card>
  );
}

function LineItemEditor({
  title,
  items,
  onChange,
  colorClass,
}: {
  title: string;
  items: LineItem[];
  onChange: (items: LineItem[]) => void;
  colorClass?: string;
}) {
  function addItem() {
    onChange([...items, { label: '', amount: '0' }]);
  }
  function updateItem(index: number, field: keyof LineItem, value: string) {
    const next = [...items];
    next[index] = { ...next[index], [field]: value };
    onChange(next);
  }
  function removeItem(index: number) {
    onChange(items.filter((_, i) => i !== index));
  }
  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <Label className="text-sm font-semibold">{title}</Label>
        <Button type="button" size="sm" variant="outline" onClick={addItem}>
          <Plus className="mr-1 h-3.5 w-3.5" /> Add Line
        </Button>
      </div>
      {items.length === 0 ? (
        <p className="py-3 text-center text-xs text-muted-foreground">
          No {title.toLowerCase()} configured
        </p>
      ) : (
        <div className="space-y-2">
          {items.map((item, i) => (
            <div key={i} className={`grid grid-cols-[1fr,1fr,auto] gap-2 rounded-md border p-2 ${colorClass ?? ''}`}>
              <Input
                placeholder="Label (e.g. Tax, Insurance)"
                value={item.label}
                onChange={(e) => updateItem(i, 'label', e.target.value)}
              />
              <Input
                type="number"
                step="0.01"
                min="0"
                placeholder="Default amount"
                value={item.amount}
                onChange={(e) => updateItem(i, 'amount', e.target.value)}
              />
              <Button aria-label="Delete"
                type="button"
                size="sm"
                variant="ghost"
                className="text-red-600"
                onClick={() => removeItem(i)}
              >
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
