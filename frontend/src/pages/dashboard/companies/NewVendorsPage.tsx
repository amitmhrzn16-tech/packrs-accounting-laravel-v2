import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Store } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { LIVE_QUESTION, MODE_LINE, inOrder, kycLine, payLine, stepLine, type Mode, type NewVendor } from '@/lib/newVendors';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Settings { mode: Mode; dms_messages: boolean; last_run_at: string | null }

const day = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

export default function NewVendorsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('new_vendors', 'edit');
  const [settings, setSettings] = useState<Settings | null>(null);
  const [vendors, setVendors] = useState<NewVendor[]>([]);
  const [saving, setSaving] = useState(false);
  const base = `/companies/${companyId}/new-vendors`;

  useEffect(() => {
    api.get(base)
      .then((res) => { setSettings(res.data.settings); setVendors(inOrder(res.data.vendors)); })
      .catch((err) => toast.error(err?.response?.data?.message || 'Failed to load the new vendors'));
  }, [base]);

  async function save(change: Partial<Settings>) {
    if (change.mode === 'live' && !confirm(LIVE_QUESTION)) return;
    try {
      setSaving(true);
      setSettings((await api.put(`${base}/settings`, change)).data);
      toast.success('Saved');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  if (!settings) return <LoadingRows />;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">New Vendors</h1>
        <p className="text-sm text-muted-foreground">Typed once in marketing, approved there, then made here and in the DMS.</p>
      </div>

      <Card>
        <CardContent className="space-y-4 pt-6">
          <div className="flex flex-wrap items-center gap-3">
            <div className="flex gap-1" role="group" aria-label="Making new vendors">
              {([['off', 'Off'], ['practice', 'Practice'], ['live', 'Live']] as [Mode, string][]).map(([mode, label]) => (
                <Button key={mode} size="sm" variant={settings.mode === mode ? 'default' : 'outline'} aria-pressed={settings.mode === mode}
                  disabled={!canEdit || saving} onClick={() => settings.mode !== mode && save({ mode })}>
                  {label}
                </Button>
              ))}
            </div>
            <p className="text-sm text-muted-foreground">{MODE_LINE[settings.mode]}</p>
          </div>
          <label className="flex min-h-10 items-center gap-2 text-sm">
            <input type="checkbox" checked={settings.dms_messages} disabled={!canEdit || saving} onChange={(e) => save({ dms_messages: e.target.checked })} />
            The DMS sends a new vendor SMS and the daily report from the first day
          </label>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Store className="h-4 w-4" /> Vendors from marketing</CardTitle></CardHeader>
        <CardContent>
          {vendors.length === 0 ? (
            <EmptyState title="No vendors yet">A vendor shows here once an admin approves it in marketing.</EmptyState>
          ) : (
            <div className="space-y-3">
              {vendors.map((v) => (
                <div key={v.id} className="grid gap-3 rounded-lg border p-3 text-sm md:grid-cols-[1.2fr_1.8fr_auto]">
                  <div className="min-w-0">
                    <p className="break-words font-medium">{v.shop}</p>
                    <p className="text-muted-foreground">{v.owner} · {v.phone}</p>
                  </div>
                  <div className="min-w-0 space-y-1">
                    {(['accounting', 'dms'] as const).map((w) => (
                      <p key={w}>{stepLine(w, v.steps[w])}{v.steps[w].note && <span className="text-muted-foreground">. {v.steps[w].note}</span>}</p>
                    ))}
                    {v.steps.kyc && <p>{kycLine(v.steps.kyc)}{v.steps.kyc.note && <span className="text-muted-foreground">. {v.steps.kyc.note}</span>}</p>}
                    {payLine(v) && <p className="text-muted-foreground">{payLine(v)}</p>}
                  </div>
                  <div className="md:text-right">
                    <Badge variant={v.state === 'needs a person' ? 'destructive' : v.state === 'done' ? 'secondary' : 'outline'}>{v.state}</Badge>
                    <p className="mt-1 text-xs text-muted-foreground">Approved by {v.approved_by}, {day(v.created_at)}</p>
                  </div>
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
