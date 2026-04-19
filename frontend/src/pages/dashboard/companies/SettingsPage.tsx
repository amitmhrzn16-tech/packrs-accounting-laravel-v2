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
} from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { SUPPORTED_CURRENCIES } from '@/lib/utils';

interface CompanySettings {
  id: number;
  name: string;
  legal_name?: string;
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
  notification_email?: string;
  email?: string;
  phone?: string;
  address?: string;
  payroll_default_deductions?: Array<{ label: string; amount: number }>;
  payroll_default_bonuses?: Array<{ label: string; amount: number }>;
  created_at: string;
}

interface LineItem {
  label: string;
  amount: string;
}

export default function SettingsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [company, setCompany] = useState<CompanySettings | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState(false);

  const [form, setForm] = useState({
    name: '',
    legal_name: '',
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
  });

  const [deductions, setDeductions] = useState<LineItem[]>([]);
  const [bonuses, setBonuses] = useState<LineItem[]>([]);

  useEffect(() => {
    load();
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
        notification_email: form.notification_email || null,
        payroll_default_deductions: deductions
          .filter((d) => d.label.trim())
          .map((d) => ({ label: d.label, amount: parseFloat(d.amount) || 0 })),
        payroll_default_bonuses: bonuses
          .filter((b) => b.label.trim())
          .map((b) => ({ label: b.label, amount: parseFloat(b.amount) || 0 })),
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
            Manage company information, branding, integrations, and payroll defaults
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

      <Tabs defaultValue="company">
        <TabsList>
          <TabsTrigger value="company">Company Info</TabsTrigger>
          <TabsTrigger value="branding">Branding &amp; Contact</TabsTrigger>
          <TabsTrigger value="payroll">Payroll &amp; Cash</TabsTrigger>
          <TabsTrigger value="integrations">Integrations</TabsTrigger>
        </TabsList>

        {/* Company Info */}
        <TabsContent value="company">
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base">
                <Building2 className="h-4 w-4" /> Company Information
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid grid-cols-2 gap-3">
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
              <div className="grid grid-cols-2 gap-3">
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
              <div className="grid grid-cols-2 gap-3">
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
              <div className="grid grid-cols-2 gap-3">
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

        {/* Branding & Contact */}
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
              <div className="grid grid-cols-2 gap-3">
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
        </TabsContent>

        {/* Integrations */}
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
              </div>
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
              <Button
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
