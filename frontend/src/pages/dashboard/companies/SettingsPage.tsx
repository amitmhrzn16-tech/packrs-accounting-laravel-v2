import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Save, Settings as SettingsIcon, AlertCircle, CheckCircle2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
  currency: string;
  pan_vat?: string;
  fiscal_year_start?: string;
  opening_balance: number;
  slack_webhook_url?: string;
  created_at: string;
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
    currency: 'NPR',
    pan_vat: '',
    fiscal_year_start: '01-01',
    opening_balance: '0',
    slack_webhook_url: '',
  });

  useEffect(() => {
    loadSettings();
  }, [companyId]);

  async function loadSettings() {
    try {
      setIsLoading(true);
      setError(null);
      const res = await api.get(`/companies/${companyId}`);
      const data = res.data?.data ?? res.data;
      setCompany(data);
      setForm({
        name: data.name || '',
        currency: data.currency || 'NPR',
        pan_vat: data.pan_vat || '',
        fiscal_year_start: data.fiscal_year_start || '01-01',
        opening_balance: String(data.opening_balance ?? 0),
        slack_webhook_url: data.slack_webhook_url || '',
      });
    } catch {
      setError('Failed to load company settings');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSuccess(false);
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}`, {
        name: form.name,
        currency: form.currency,
        pan_vat: form.pan_vat,
        fiscal_year_start: form.fiscal_year_start,
        opening_balance: parseFloat(form.opening_balance) || 0,
        slack_webhook_url: form.slack_webhook_url,
      });
      setSuccess(true);
      toast.success('Settings saved');
      await loadSettings();
      setTimeout(() => setSuccess(false), 3000);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to save settings');
    } finally {
      setSaving(false);
    }
  }

  if (isLoading) {
    return (
      <div className="space-y-4 max-w-3xl">
        {[1, 2, 3].map((i) => <div key={i} className="h-32 rounded-xl border bg-card animate-pulse" />)}
      </div>
    );
  }

  return (
    <div className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Company Settings</h1>
        <p className="text-sm text-muted-foreground">Manage your company information and integrations</p>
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

      <form onSubmit={handleSave} className="space-y-6">
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <SettingsIcon className="h-4 w-4" /> Company Information
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-2">
              <Label>Company Name</Label>
              <Input
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                disabled={saving}
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Currency</Label>
                <Select
                  value={form.currency}
                  onValueChange={(v) => setForm({ ...form, currency: v })}
                  disabled={saving}
                >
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
                <Label>PAN/VAT Number</Label>
                <Input
                  value={form.pan_vat}
                  onChange={(e) => setForm({ ...form, pan_vat: e.target.value })}
                  placeholder="Optional"
                  disabled={saving}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Fiscal Year Start (MM-DD)</Label>
                <Input
                  value={form.fiscal_year_start}
                  onChange={(e) => setForm({ ...form, fiscal_year_start: e.target.value })}
                  placeholder="01-01"
                  disabled={saving}
                />
              </div>
              <div className="space-y-2">
                <Label>Opening Balance</Label>
                <Input
                  type="number"
                  step="0.01"
                  value={form.opening_balance}
                  onChange={(e) => setForm({ ...form, opening_balance: e.target.value })}
                  disabled={saving}
                />
              </div>
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle className="text-base">Integrations</CardTitle>
          </CardHeader>
          <CardContent>
            <div className="space-y-2">
              <Label>Slack Webhook URL</Label>
              <Input
                value={form.slack_webhook_url}
                onChange={(e) => setForm({ ...form, slack_webhook_url: e.target.value })}
                placeholder="https://hooks.slack.com/services/..."
                className="font-mono text-xs"
                disabled={saving}
              />
              <p className="text-xs text-muted-foreground">
                Enable Slack notifications for important accounting events
              </p>
            </div>
          </CardContent>
        </Card>

        <div className="flex justify-end">
          <Button type="submit" disabled={saving}>
            <Save className="mr-2 h-4 w-4" />
            {saving ? 'Saving...' : 'Save Changes'}
          </Button>
        </div>
      </form>

      {company && (
        <Card className="bg-muted/40">
          <CardHeader>
            <CardTitle className="text-base">Company Details</CardTitle>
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
