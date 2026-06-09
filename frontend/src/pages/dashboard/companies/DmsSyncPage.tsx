import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Database, RefreshCcw, Save, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';

interface DmsConfig {
  id?: number;
  company_id?: number;
  dms_base_url?: string;
  dms_username?: string;
  dms_password?: string;
  branch_id?: string;
  sync_enabled?: boolean;
}

interface DmsLog {
  id: number;
  status: string;
  message?: string;
  records_processed?: number;
  created_at: string;
}

export default function DmsSyncPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [config, setConfig] = useState<DmsConfig>({});
  const [logs, setLogs] = useState<DmsLog[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [running, setRunning] = useState(false);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      const [cfgRes, logsRes] = await Promise.all([
        api.get(`/companies/${companyId}/dms-sync/config`),
        api.get(`/companies/${companyId}/dms-sync/logs`),
      ]);
      const cfg = cfgRes.data?.data ?? cfgRes.data;
      const logsPayload = logsRes.data?.data ?? logsRes.data;
      setConfig(cfg && typeof cfg === 'object' && !Array.isArray(cfg) ? cfg : {});
      setLogs(Array.isArray(logsPayload) ? logsPayload : []);
    } catch {
      toast.error('Failed to load DMS sync config');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleSaveConfig(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}/dms-sync/config`, {
        dms_base_url: config.dms_base_url || '',
        dms_username: config.dms_username || '',
        dms_password: config.dms_password || '',
        branch_id: config.branch_id || '',
        sync_enabled: Boolean(config.sync_enabled),
      });
      toast.success('Configuration saved');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save config');
    } finally {
      setSaving(false);
    }
  }

  async function handleRunSync() {
    try {
      setRunning(true);
      await api.post(`/companies/${companyId}/dms-sync/run`);
      toast.success('Sync triggered');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to trigger sync');
    } finally {
      setRunning(false);
    }
  }

  return (
    <div className="max-w-4xl space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">DMS Sync</h1>
          <p className="text-sm text-muted-foreground">
            Configure and monitor integration with your DMS provider
          </p>
        </div>
        <Button onClick={handleRunSync} disabled={running || !config.sync_enabled}>
          {running ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCcw className="mr-2 h-4 w-4" />}
          {running ? 'Running...' : 'Run Sync Now'}
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Database className="h-4 w-4" /> DMS Configuration
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-3">
              {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
            </div>
          ) : (
            <form onSubmit={handleSaveConfig} className="space-y-4">
              <div className="space-y-2">
                <Label htmlFor="dms_base_url">Base URL</Label>
                <Input
                  id="dms_base_url"
                  type="url"
                  placeholder="https://dms.example.com"
                  value={config.dms_base_url || ''}
                  onChange={(e) => setConfig({ ...config, dms_base_url: e.target.value })}
                  disabled={saving}
                  required
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label htmlFor="dms_username">Username</Label>
                  <Input
                    id="dms_username"
                    value={config.dms_username || ''}
                    onChange={(e) => setConfig({ ...config, dms_username: e.target.value })}
                    disabled={saving}
                    required
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="dms_password">Password</Label>
                  <Input
                    id="dms_password"
                    type="password"
                    value={config.dms_password || ''}
                    onChange={(e) => setConfig({ ...config, dms_password: e.target.value })}
                    disabled={saving}
                    required
                  />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label htmlFor="branch_id">Branch ID</Label>
                  <Input
                    id="branch_id"
                    value={config.branch_id || ''}
                    onChange={(e) => setConfig({ ...config, branch_id: e.target.value })}
                    disabled={saving}
                    required
                  />
                </div>
                <div className="space-y-2">
                  <Label>Sync Enabled</Label>
                  <div className="flex items-center gap-2 h-10">
                    <input
                      id="sync_enabled"
                      type="checkbox"
                      checked={Boolean(config.sync_enabled)}
                      onChange={(e) => setConfig({ ...config, sync_enabled: e.target.checked })}
                      disabled={saving}
                      className="h-4 w-4 rounded border-input"
                    />
                    <Label htmlFor="sync_enabled" className="text-sm text-muted-foreground cursor-pointer">
                      Enable scheduled syncs for this company
                    </Label>
                  </div>
                </div>
              </div>
              <div className="flex justify-end">
                <Button type="submit" disabled={saving}>
                  <Save className="mr-2 h-4 w-4" />
                  {saving ? 'Saving...' : 'Save Configuration'}
                </Button>
              </div>
            </form>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Sync Logs</CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
            </div>
          ) : logs.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No sync logs yet</p>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Time</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Message</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Records</th>
                  </tr>
                </thead>
                <tbody>
                  {logs.map((l) => (
                    <tr key={l.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(l.created_at)}</td>
                      <td className="py-3 px-3">
                        <Badge
                          variant={
                            l.status === 'success'
                              ? 'default'
                              : l.status === 'failed' || l.status === 'error'
                              ? 'destructive'
                              : 'secondary'
                          }
                        >
                          {l.status}
                        </Badge>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">{l.message || '—'}</td>
                      <td className="py-3 px-3 text-right">{l.records_processed ?? 0}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="space-y-3 sm:hidden">
              {logs.map((l) => (
                <div key={l.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{l.message || '—'}</p>
                      <p className="text-xs text-muted-foreground">{formatDate(l.created_at)}</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{l.records_processed ?? 0}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className="flex items-center gap-1">
                      Status:
                      <Badge
                        variant={
                          l.status === 'success'
                            ? 'default'
                            : l.status === 'failed' || l.status === 'error'
                            ? 'destructive'
                            : 'secondary'
                        }
                      >
                        {l.status}
                      </Badge>
                    </span>
                    <span>Records: {l.records_processed ?? 0}</span>
                  </div>
                </div>
              ))}
            </div>
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
