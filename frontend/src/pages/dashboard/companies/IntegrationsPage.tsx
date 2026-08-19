import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plug, Plus, RefreshCcw, Copy, KeyRound, Trash2, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';

interface Connection {
  id: string;
  name: string;
  target_url?: string | null;
  modules: string[];
  push_enabled: boolean;
  pull_enabled: boolean;
  is_active: boolean;
  last_push_at?: string | null;
  last_pull_at?: string | null;
  inbound_url: string;
  inbound_secret_hint: string;
  has_signing_secret: boolean;
}

interface ModuleOption {
  key: string;
  label: string;
  match_on: string;
}

interface EventRow {
  id: string;
  direction: string;
  module?: string | null;
  action?: string | null;
  status: string;
  http_status?: number | null;
  message?: string | null;
  created_at: string;
}

const BLANK = {
  name: '',
  target_url: '',
  modules: [] as string[],
  push_enabled: true,
  pull_enabled: false,
  is_active: true,
};

export default function IntegrationsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [connections, setConnections] = useState<Connection[]>([]);
  const [modules, setModules] = useState<ModuleOption[]>([]);
  const [events, setEvents] = useState<EventRow[]>([]);
  const [openEventsFor, setOpenEventsFor] = useState<string | null>(null);
  const [form, setForm] = useState({ ...BLANK });
  const [showForm, setShowForm] = useState(false);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pulling, setPulling] = useState<string | null>(null);

  /**
   * Shown once, after create or rotate. The server never returns it again, so
   * losing this means rotating rather than looking it up.
   */
  const [freshSecret, setFreshSecret] = useState<{ name: string; secret: string } | null>(null);

  useEffect(() => {
    load();
  }, [companyId]);

  async function load() {
    try {
      setIsLoading(true);
      const [connRes, modRes] = await Promise.all([
        api.get(`/companies/${companyId}/integrations`),
        api.get(`/companies/${companyId}/integrations/modules`),
      ]);
      setConnections(connRes.data?.data ?? []);
      setModules(modRes.data?.data ?? []);
    } catch {
      toast.error('Failed to load integrations');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleCreate(e: React.FormEvent) {
    e.preventDefault();
    if (!form.name.trim()) {
      toast.error('Give the connection a name');
      return;
    }
    try {
      setSaving(true);
      const res = await api.post(`/companies/${companyId}/integrations`, form);
      setFreshSecret({ name: res.data.name, secret: res.data.signing_secret });
      setForm({ ...BLANK });
      setShowForm(false);
      await load();
      toast.success('Connection created');
    } catch (err: any) {
      toast.error(err?.response?.data?.message ?? 'Could not create the connection');
    } finally {
      setSaving(false);
    }
  }

  async function toggle(conn: Connection, patch: Partial<Connection>) {
    try {
      await api.put(`/companies/${companyId}/integrations/${conn.id}`, patch);
      await load();
    } catch {
      toast.error('Could not update the connection');
    }
  }

  async function rotate(conn: Connection) {
    try {
      const res = await api.post(`/companies/${companyId}/integrations/${conn.id}/rotate`);
      setFreshSecret({ name: conn.name, secret: res.data.signing_secret });
      await load();
      toast.success('New secrets issued — the old webhook URL stopped working');
    } catch {
      toast.error('Could not rotate the secrets');
    }
  }

  async function pullNow(conn: Connection) {
    try {
      setPulling(conn.id);
      const res = await api.post(`/companies/${companyId}/integrations/${conn.id}/pull`);
      toast.success(res.data?.message ?? 'Pull finished');
      await load();
      if (openEventsFor === conn.id) await loadEvents(conn);
    } catch (err: any) {
      toast.error(err?.response?.data?.message ?? 'Pull failed');
    } finally {
      setPulling(null);
    }
  }

  async function remove(conn: Connection) {
    if (!confirmRemoval(conn.name)) return;
    try {
      await api.delete(`/companies/${companyId}/integrations/${conn.id}`);
      await load();
      toast.success('Connection removed');
    } catch {
      toast.error('Could not remove the connection');
    }
  }

  async function loadEvents(conn: Connection) {
    try {
      const res = await api.get(`/companies/${companyId}/integrations/${conn.id}/events`);
      setEvents(res.data?.data ?? []);
      setOpenEventsFor(conn.id);
    } catch {
      toast.error('Could not load the activity log');
    }
  }

  function copy(text: string, what: string) {
    navigator.clipboard?.writeText(text);
    toast.success(`${what} copied`);
  }

  function toggleModule(key: string) {
    setForm((f) => ({
      ...f,
      modules: f.modules.includes(key) ? f.modules.filter((m) => m !== key) : [...f.modules, key],
    }));
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center py-16">
        <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold flex items-center gap-2">
            <Plug className="h-5 w-5" /> Integrations
          </h1>
          <p className="text-sm text-muted-foreground">
            Connect this company to another system. Changes here are pushed out as they happen, and
            their changes come back in — so both sides stay in step.
          </p>
        </div>
        <Button onClick={() => setShowForm((s) => !s)}>
          <Plus className="h-4 w-4 mr-1" /> New connection
        </Button>
      </div>

      {freshSecret && (
        <Card className="border-amber-500">
          <CardHeader>
            <CardTitle className="text-base">Signing secret for {freshSecret.name}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-2">
            <p className="text-sm text-muted-foreground">
              Copy this now — it is not shown again and cannot be looked up. If it is lost, rotate
              to issue a new one.
            </p>
            <div className="flex gap-2">
              <Input readOnly value={freshSecret.secret} className="font-mono text-xs" />
              <Button variant="outline" onClick={() => copy(freshSecret.secret, 'Signing secret')}>
                <Copy className="h-4 w-4" />
              </Button>
            </div>
            <Button variant="ghost" size="sm" onClick={() => setFreshSecret(null)}>
              I've saved it
            </Button>
          </CardContent>
        </Card>
      )}

      {showForm && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">New connection</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleCreate} className="space-y-4">
              <div className="grid gap-4 md:grid-cols-2">
                <div className="space-y-2">
                  <Label>Name</Label>
                  <Input
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                    placeholder="Partner CRM"
                  />
                </div>
                <div className="space-y-2">
                  <Label>Their base URL</Label>
                  <Input
                    value={form.target_url}
                    onChange={(e) => setForm({ ...form, target_url: e.target.value })}
                    placeholder="https://partner.example/api"
                  />
                  <p className="text-xs text-muted-foreground">
                    Module paths hang off this — vendors go to <code>/api/vendors</code>.
                  </p>
                </div>
              </div>

              <div className="space-y-2">
                <Label>Modules to sync</Label>
                <div className="flex flex-wrap gap-2">
                  {modules.map((m) => (
                    <button
                      key={m.key}
                      type="button"
                      onClick={() => toggleModule(m.key)}
                      className={`rounded-full border px-3 py-1 text-xs transition-colors ${
                        form.modules.includes(m.key)
                          ? 'bg-primary text-primary-foreground border-primary'
                          : 'bg-background text-muted-foreground'
                      }`}
                    >
                      {m.label}
                    </button>
                  ))}
                </div>
                <p className="text-xs text-muted-foreground">
                  Records are matched on a natural key, not our ids — suppliers on normalised
                  phone, customers on code. Nothing is duplicated when the same record syncs twice.
                </p>
              </div>

              <div className="flex flex-wrap gap-4 text-sm">
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={form.push_enabled}
                    onChange={(e) => setForm({ ...form, push_enabled: e.target.checked })}
                  />
                  Push our changes to them
                </label>
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={form.pull_enabled}
                    onChange={(e) => setForm({ ...form, pull_enabled: e.target.checked })}
                  />
                  Pull their records every 15 minutes
                </label>
                <label className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    checked={form.is_active}
                    onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                  />
                  Active
                </label>
              </div>

              <div className="flex gap-2">
                <Button type="submit" disabled={saving}>
                  {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : 'Create connection'}
                </Button>
                <Button type="button" variant="ghost" onClick={() => setShowForm(false)}>
                  Cancel
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
      )}

      {connections.length === 0 && !showForm && (
        <Card>
          <CardContent className="py-10 text-center text-sm text-muted-foreground">
            No systems connected yet. Create a connection to start syncing.
          </CardContent>
        </Card>
      )}

      {connections.map((conn) => (
        <Card key={conn.id}>
          <CardHeader className="flex flex-row items-start justify-between gap-4">
            <div>
              <CardTitle className="text-base flex items-center gap-2">
                {conn.name}
                <Badge variant={conn.is_active ? 'default' : 'secondary'}>
                  {conn.is_active ? 'Active' : 'Paused'}
                </Badge>
                {!conn.has_signing_secret && (
                  <Badge variant="destructive">Unsigned — URL secret only</Badge>
                )}
              </CardTitle>
              <p className="text-xs text-muted-foreground mt-1">
                {conn.target_url || 'No target URL — inbound only'}
                {conn.last_push_at && ` · last push ${formatDate(conn.last_push_at)}`}
                {conn.last_pull_at && ` · last pull ${formatDate(conn.last_pull_at)}`}
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={pulling === conn.id || !conn.pull_enabled || !conn.is_active}
                onClick={() => pullNow(conn)}
              >
                {pulling === conn.id ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <RefreshCcw className="h-4 w-4" />
                )}
                <span className="ml-1">Pull now</span>
              </Button>
              <Button size="sm" variant="outline" onClick={() => rotate(conn)}>
                <KeyRound className="h-4 w-4 mr-1" /> Rotate
              </Button>
              <Button size="sm" variant="ghost" onClick={() => remove(conn)}>
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-2">
              <Label>Webhook URL — give this to them</Label>
              <div className="flex gap-2">
                <Input readOnly value={conn.inbound_url} className="font-mono text-xs" />
                <Button variant="outline" onClick={() => copy(conn.inbound_url, 'Webhook URL')}>
                  <Copy className="h-4 w-4" />
                </Button>
              </div>
              <p className="text-xs text-muted-foreground">
                They POST <code>{'{ module, action, record }'}</code> here. The URL identifies this
                connection, so treat it as a credential.
              </p>
            </div>

            <div className="flex flex-wrap gap-2">
              {conn.modules.length === 0 ? (
                <span className="text-xs text-amber-600">
                  No modules selected — this connection carries nothing.
                </span>
              ) : (
                conn.modules.map((m) => (
                  <Badge key={m} variant="outline">
                    {modules.find((o) => o.key === m)?.label ?? m}
                  </Badge>
                ))
              )}
            </div>

            <div className="flex flex-wrap gap-4 text-sm">
              <label className="flex items-center gap-2">
                <input
                  type="checkbox"
                  checked={conn.push_enabled}
                  onChange={(e) => toggle(conn, { push_enabled: e.target.checked })}
                />
                Push
              </label>
              <label className="flex items-center gap-2">
                <input
                  type="checkbox"
                  checked={conn.pull_enabled}
                  onChange={(e) => toggle(conn, { pull_enabled: e.target.checked })}
                />
                Scheduled pull
              </label>
              <label className="flex items-center gap-2">
                <input
                  type="checkbox"
                  checked={conn.is_active}
                  onChange={(e) => toggle(conn, { is_active: e.target.checked })}
                />
                Active
              </label>
              <Button size="sm" variant="link" onClick={() => loadEvents(conn)}>
                Activity log
              </Button>
            </div>

            {openEventsFor === conn.id && (
              <div className="rounded-md border">
                <table className="w-full text-xs">
                  <thead className="bg-muted/50">
                    <tr>
                      <th className="text-left p-2">When</th>
                      <th className="text-left p-2">Direction</th>
                      <th className="text-left p-2">Module</th>
                      <th className="text-left p-2">Status</th>
                      <th className="text-left p-2">Detail</th>
                    </tr>
                  </thead>
                  <tbody>
                    {events.length === 0 && (
                      <tr>
                        <td colSpan={5} className="p-3 text-center text-muted-foreground">
                          Nothing logged yet.
                        </td>
                      </tr>
                    )}
                    {events.map((ev) => (
                      <tr key={ev.id} className="border-t">
                        <td className="p-2 whitespace-nowrap">{formatDate(ev.created_at)}</td>
                        <td className="p-2">{ev.direction}</td>
                        <td className="p-2">{ev.module ?? '—'}</td>
                        <td className="p-2">
                          <Badge variant={ev.status === 'ok' ? 'default' : 'destructive'}>
                            {ev.status}
                            {ev.http_status ? ` ${ev.http_status}` : ''}
                          </Badge>
                        </td>
                        <td className="p-2 text-muted-foreground">{ev.message ?? '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </CardContent>
        </Card>
      ))}
    </div>
  );
}

/**
 * Deleting a connection stops the sync but leaves both sides' records where
 * they are, so a plain confirm is proportionate.
 */
function confirmRemoval(name: string): boolean {
  return window.confirm(`Remove the connection "${name}"? Syncing stops immediately.`);
}
