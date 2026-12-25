import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plug, Plus, RefreshCcw, Copy, KeyRound, Trash2, Loader2, Link as LinkIcon } from 'lucide-react';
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
  /** Set when this connection speaks for one vendor's shop system. */
  vendor_id?: string | null;
  vendor_name?: string | null;
  target_url?: string | null;
  /** Their receiver. Blank means we derive it from target_url. */
  webhook_url?: string | null;
  /** What we would actually POST to, derived or explicit. */
  webhook_url_effective?: string | null;
  modules: string[];
  push_enabled: boolean;
  pull_enabled: boolean;
  webhook_enabled: boolean;
  /** Read the vendor's own shop on a schedule, through its admin API. */
  shop_pull_enabled: boolean;
  /** Null or empty means every dataset. */
  shop_pull_datasets?: string[] | null;
  /** Whether a staff token is stored. The token itself never comes back. */
  has_shop_token: boolean;
  /** Why a shop pull would do nothing, in the words the log would use. */
  shop_pull_blocked_reason?: string | null;
  /** Null or empty means all five events. */
  webhook_events?: string[] | null;
  is_active: boolean;
  last_push_at?: string | null;
  last_pull_at?: string | null;
  last_shop_pull_at?: string | null;
  last_webhook_at?: string | null;
  inbound_url: string;
  /** A pairing link is outstanding — the other system hasn't claimed it yet. */
  setup_link_pending?: boolean;
  setup_link_expires_at?: string | null;
  setup_claimed_at?: string | null;
  inbound_secret_hint: string;
  has_signing_secret: boolean;
}

interface ModuleOption {
  key: string;
  label: string;
  match_on: string;
}

/** Something we can read out of a vendor's shop. Served by the API, not hardcoded. */
interface DatasetOption {
  key: string;
  label: string;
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

/** The five things that can happen to a vendor's money, in the order they do. */
const WEBHOOK_EVENTS: { key: string; label: string }[] = [
  { key: 'handover', label: 'Handed over' },
  { key: 'delivered', label: 'Delivered' },
  { key: 'returned', label: 'Returned' },
  { key: 'cancelled', label: 'Cancelled' },
  { key: 'settled', label: 'Settled' },
];

const BLANK = {
  name: '',
  vendor_id: '',
  target_url: '',
  webhook_url: '',
  modules: [] as string[],
  push_enabled: true,
  pull_enabled: false,
  webhook_enabled: false,
  shop_token: '',
  shop_pull_enabled: false,
  shop_pull_datasets: [] as string[],
  webhook_events: [] as string[],
  is_active: true,
};

export default function IntegrationsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [connections, setConnections] = useState<Connection[]>([]);
  const [vendors, setVendors] = useState<{ id: string; name: string }[]>([]);
  const [pairingLink, setPairingLink] = useState<{ name: string; url: string; expiresAt: string } | null>(null);
  const [modules, setModules] = useState<ModuleOption[]>([]);
  const [shopDatasets, setShopDatasets] = useState<DatasetOption[]>([]);
  /** Per-connection token box. Held apart from the row: the stored token is never returned. */
  const [tokenDraft, setTokenDraft] = useState<Record<string, string>>({});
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
      const [connRes, modRes, vendorRes] = await Promise.all([
        api.get(`/companies/${companyId}/integrations`),
        api.get(`/companies/${companyId}/integrations/modules`),
        // Vendors are only needed to offer the shop picker, so a company with
        // the vendors module off should still see its integrations.
        api.get(`/companies/${companyId}/vendors`).catch(() => ({ data: { data: [] } })),
      ]);
      setConnections(connRes.data?.data ?? []);
      setModules(modRes.data?.data ?? []);
      setShopDatasets(modRes.data?.shop_datasets ?? []);
      const vendorRows = vendorRes.data?.data ?? vendorRes.data ?? [];
      setVendors(Array.isArray(vendorRows) ? vendorRows.map((v: any) => ({ id: v.id, name: v.name })) : []);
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

  /**
   * Issue a one-time pairing link. The other system exchanges it once for the
   * credentials, so the long-lived token never has to be read off a screen and
   * retyped — which is how secrets end up in chat threads.
   */
  async function setupLink(conn: Connection) {
    try {
      const res = await api.post(`/companies/${companyId}/integrations/${conn.id}/setup-link`);
      setPairingLink({ name: conn.name, url: res.data.setup_url, expiresAt: res.data.expires_at });
      await load();
      toast.success('Setup link created — any previous link stopped working');
    } catch {
      toast.error('Could not create a setup link');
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

  /**
   * Store or clear the shop's staff token.
   *
   * Sent on its own rather than folded into the row's other switches: this is
   * the one field the server will not read back, so a save that silently
   * carried a stale copy of it would blank a working credential.
   */
  async function saveShopToken(conn: Connection) {
    const token = (tokenDraft[conn.id] ?? '').trim();
    try {
      await api.put(`/companies/${companyId}/integrations/${conn.id}`, { shop_token: token });
      setTokenDraft((d) => ({ ...d, [conn.id]: '' }));
      await load();
      toast.success(token ? 'Shop token stored' : 'Shop token cleared');
    } catch {
      toast.error('Could not store the shop token');
    }
  }

  function toggleFormDataset(key: string) {
    setForm((f) => ({
      ...f,
      shop_pull_datasets: f.shop_pull_datasets.includes(key)
        ? f.shop_pull_datasets.filter((d) => d !== key)
        : [...f.shop_pull_datasets, key],
    }));
  }

  /** Empty means all of them, so a click on the only chosen one goes back to all. */
  function toggleConnDataset(conn: Connection, key: string) {
    const current = conn.shop_pull_datasets ?? [];
    const next = current.includes(key) ? current.filter((d) => d !== key) : [...current, key];
    toggle(conn, { shop_pull_datasets: next.length ? next : null });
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

      {pairingLink && (
        <Card className="border-primary/40 bg-primary/5">
          <CardHeader>
            <CardTitle className="text-base">Setup link for {pairingLink.name}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-2">
            <code className="block break-all rounded bg-background p-2 text-xs">{pairingLink.url}</code>
            <div className="flex items-center gap-2">
              <Button
                size="sm"
                variant="outline"
                onClick={() => {
                  navigator.clipboard.writeText(pairingLink.url);
                  toast.success('Copied');
                }}
              >
                <Copy className="h-4 w-4 mr-1" /> Copy link
              </Button>
              <Button size="sm" variant="ghost" onClick={() => setPairingLink(null)}>
                Done
              </Button>
            </div>
            <p className="text-xs text-muted-foreground">
              Single use, and it stops working{' '}
              {pairingLink.expiresAt ? formatDate(pairingLink.expiresAt) : 'in 24 hours'}. Anyone
              holding it can collect the credentials once, so send it the way you would send a
              password. Issuing another link cancels this one.
            </p>
          </CardContent>
        </Card>
      )}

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
              <Button aria-label="Copy signing secret" variant="outline" onClick={() => copy(freshSecret.secret, 'Signing secret')}>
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
                  <Label>Vendor shop (optional)</Label>
                  <select
                    value={form.vendor_id || ''}
                    onChange={(e) => setForm({ ...form, vendor_id: e.target.value })}
                    className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                  >
                    <option value="">Company-wide — not a vendor shop</option>
                    {vendors.map((v) => (
                      <option key={v.id} value={v.id}>{v.name}</option>
                    ))}
                  </select>
                  <p className="text-xs text-muted-foreground">
                    Pick a vendor to let their own shop system read its statements from{' '}
                    <code>/api/vendor-shop</code>. The token then sees that vendor&apos;s money and
                    nothing else — a company-wide connection is refused by those endpoints.
                  </p>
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
                <div className="space-y-2">
                  <Label>Their webhook receiver (optional)</Label>
                  <Input
                    value={form.webhook_url}
                    onChange={(e) => setForm({ ...form, webhook_url: e.target.value })}
                    placeholder="https://shop.example/api/webhooks/packrs"
                  />
                  <p className="text-xs text-muted-foreground">
                    Where we tell the shop its parcels moved. Leave blank and we use{' '}
                    <code>/webhooks/packrs</code> on their base URL, which is where a shop
                    listens — or let them register it themselves when they claim the setup link.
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
                      className={`tap rounded-full border px-3 py-1 text-xs transition-colors ${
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
                    checked={form.webhook_enabled}
                    onChange={(e) => setForm({ ...form, webhook_enabled: e.target.checked })}
                  />
                  Notify their shop when parcels move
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

              <div className="space-y-3 rounded-md border p-3">
                <label className="flex items-center gap-2 text-sm font-medium">
                  <input
                    type="checkbox"
                    checked={form.shop_pull_enabled}
                    onChange={(e) => setForm({ ...form, shop_pull_enabled: e.target.checked })}
                  />
                  Read this vendor's shop every hour
                </label>
                <p className="text-xs text-muted-foreground">
                  COD cashouts and the DMS tell us what a vendor sold and what we delivered.
                  Neither knows what the goods cost. This reads the shop's own admin API for the
                  rest — purchases, suppliers, stock and its ledger — as reference data only.
                  Nothing read here is posted to anyone's books.
                </p>

                <div className="space-y-2">
                  <Label htmlFor="shop_token">Shop staff token</Label>
                  <Input
                    id="shop_token"
                    type="password"
                    autoComplete="off"
                    value={form.shop_token}
                    onChange={(e) => setForm({ ...form, shop_token: e.target.value })}
                    placeholder="Bearer token from the shop's admin login"
                  />
                  <p className="text-xs text-muted-foreground">
                    Stored encrypted and never shown again — the same rule as the signing secret.
                    The shop must be linked to a vendor above: everything read belongs to exactly
                    one of them.
                  </p>
                </div>

                <div className="space-y-2">
                  <Label>What to read</Label>
                  <div className="flex flex-wrap gap-2">
                    {shopDatasets.map((d) => (
                      <button
                        key={d.key}
                        type="button"
                        onClick={() => toggleFormDataset(d.key)}
                        className={`tap rounded-full border px-3 py-1 text-xs transition-colors ${
                          form.shop_pull_datasets.includes(d.key)
                            ? 'bg-primary text-primary-foreground border-primary'
                            : 'bg-background text-muted-foreground'
                        }`}
                      >
                        {d.label}
                      </button>
                    ))}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    None selected reads all of them.
                  </p>
                </div>
              </div>

              {form.webhook_enabled && (
                <div className="space-y-2">
                  <Label>Events to send</Label>
                  <div className="flex flex-wrap gap-2">
                    {WEBHOOK_EVENTS.map((ev) => (
                      <button
                        key={ev.key}
                        type="button"
                        onClick={() =>
                          setForm({
                            ...form,
                            webhook_events: form.webhook_events.includes(ev.key)
                              ? form.webhook_events.filter((k) => k !== ev.key)
                              : [...form.webhook_events, ev.key],
                          })
                        }
                        className={`tap rounded-full border px-3 py-1 text-xs transition-colors ${
                          form.webhook_events.includes(ev.key)
                            ? 'bg-primary text-primary-foreground border-primary'
                            : 'bg-background text-muted-foreground'
                        }`}
                      >
                        {ev.label}
                      </button>
                    ))}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    None selected sends all five. Each one posts a signed notification the shop
                    turns into a journal entry — so pick only what their books should react to.
                  </p>
                </div>
              )}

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
                {conn.vendor_name && (
                  <Badge variant="outline">Shop: {conn.vendor_name}</Badge>
                )}
              </CardTitle>
              <p className="text-xs text-muted-foreground mt-1">
                {conn.target_url || 'No target URL — inbound only'}
                {conn.last_push_at && ` · last push ${formatDate(conn.last_push_at)}`}
                {conn.last_pull_at && ` · last pull ${formatDate(conn.last_pull_at)}`}
                {conn.last_shop_pull_at && ` · last shop read ${formatDate(conn.last_shop_pull_at)}`}
                {conn.last_webhook_at && ` · last notified ${formatDate(conn.last_webhook_at)}`}
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={
                  pulling === conn.id ||
                  !conn.is_active ||
                  // Either pull counts. A shop connection commonly has the
                  // module sync off and still has plenty to read.
                  (!conn.pull_enabled && !!conn.shop_pull_blocked_reason)
                }
                onClick={() => pullNow(conn)}
              >
                {pulling === conn.id ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <RefreshCcw className="h-4 w-4" />
                )}
                <span className="ml-1">Pull now</span>
              </Button>
              <Button size="sm" variant="outline" onClick={() => setupLink(conn)}>
                <LinkIcon className="h-4 w-4 mr-1" /> Setup link
              </Button>
              <Button size="sm" variant="outline" onClick={() => rotate(conn)}>
                <KeyRound className="h-4 w-4 mr-1" /> Rotate
              </Button>
              <Button aria-label="Delete" size="sm" variant="ghost" onClick={() => remove(conn)}>
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-2">
              <Label>Inbound webhook URL — give this to them</Label>
              <div className="flex gap-2">
                <Input readOnly value={conn.inbound_url} className="font-mono text-xs" />
                <Button aria-label="Copy webhook address" variant="outline" onClick={() => copy(conn.inbound_url, 'Webhook URL')}>
                  <Copy className="h-4 w-4" />
                </Button>
              </div>
              <p className="text-xs text-muted-foreground">
                They POST <code>{'{ module, action, record }'}</code> here. The URL identifies this
                connection, so treat it as a credential.
              </p>
            </div>

            {conn.vendor_id && (
              <div className="space-y-2 rounded-md border p-3">
                <div className="flex items-center justify-between gap-2">
                  <Label>Outbound — we notify their shop</Label>
                  <label className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={conn.webhook_enabled}
                      onChange={(e) => toggle(conn, { webhook_enabled: e.target.checked })}
                    />
                    On
                  </label>
                </div>
                <Input
                  readOnly
                  value={conn.webhook_url_effective || 'No URL — set their base or receiver URL'}
                  className="font-mono text-xs"
                />
                {conn.webhook_enabled && !conn.has_signing_secret && (
                  <p className="text-xs text-destructive">
                    No signing secret. Their receiver refuses unsigned calls, so nothing will be
                    delivered — issue a setup link or rotate to make one.
                  </p>
                )}
                <div className="flex flex-wrap gap-2">
                  {WEBHOOK_EVENTS.map((ev) => {
                    const selected = conn.webhook_events ?? [];
                    const on = selected.length === 0 || selected.includes(ev.key);

                    return (
                      <button
                        key={ev.key}
                        type="button"
                        disabled={!conn.webhook_enabled}
                        onClick={() => {
                          // An empty list means "all five", so the first click
                          // has to start from all five and remove one — not
                          // from nothing and add one, which would silently
                          // switch four events off.
                          const base = selected.length === 0 ? WEBHOOK_EVENTS.map((e) => e.key) : selected;
                          const next = base.includes(ev.key)
                            ? base.filter((k) => k !== ev.key)
                            : [...base, ev.key];
                          toggle(conn, { webhook_events: next });
                        }}
                        className={`tap rounded-full border px-3 py-1 text-xs transition-colors disabled:opacity-40 ${
                          on && conn.webhook_enabled
                            ? 'bg-primary text-primary-foreground border-primary'
                            : 'bg-background text-muted-foreground'
                        }`}
                      >
                        {ev.label}
                      </button>
                    );
                  })}
                </div>
                <p className="text-xs text-muted-foreground">
                  Signed with HMAC-SHA256 in <code>X-Packrs-Signature</code> and queued, not sent
                  inline — a shop that is down still gets told, on a backoff, once it is back.
                </p>
              </div>
            )}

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

            {conn.vendor_id && (
              <div className="space-y-3 rounded-md border p-3">
                <div className="flex flex-wrap items-center gap-3">
                  <label className="flex items-center gap-2 text-sm font-medium">
                    <input
                      type="checkbox"
                      checked={conn.shop_pull_enabled}
                      onChange={(e) => toggle(conn, { shop_pull_enabled: e.target.checked })}
                    />
                    Read {conn.vendor_name ?? 'this vendor'}'s shop hourly
                  </label>
                  <Badge variant={conn.has_shop_token ? 'outline' : 'secondary'}>
                    {conn.has_shop_token ? 'Token stored' : 'No token'}
                  </Badge>
                </div>

                {/*
                  Said out loud rather than left to be discovered. A connection
                  switched on with no token reads as working right up until
                  somebody asks where the data is.
                */}
                {conn.shop_pull_enabled && conn.shop_pull_blocked_reason && (
                  <p className="text-xs text-amber-600">{conn.shop_pull_blocked_reason}</p>
                )}

                <div className="flex flex-wrap items-center gap-2">
                  <Input
                    type="password"
                    autoComplete="off"
                    className="max-w-xs"
                    value={tokenDraft[conn.id] ?? ''}
                    onChange={(e) => setTokenDraft({ ...tokenDraft, [conn.id]: e.target.value })}
                    placeholder={conn.has_shop_token ? 'Replace the stored token' : "The shop's staff token"}
                  />
                  <Button size="sm" variant="outline" onClick={() => saveShopToken(conn)}>
                    {(tokenDraft[conn.id] ?? '').trim() ? 'Store token' : 'Clear token'}
                  </Button>
                </div>

                <div className="flex flex-wrap gap-2">
                  {shopDatasets.map((d) => {
                    // Empty means all of them, so nothing chosen shows as
                    // everything on rather than everything off.
                    const on = !conn.shop_pull_datasets?.length || conn.shop_pull_datasets.includes(d.key);
                    return (
                      <button
                        key={d.key}
                        type="button"
                        onClick={() => toggleConnDataset(conn, d.key)}
                        className={`tap rounded-full border px-3 py-1 text-xs transition-colors ${
                          on ? 'bg-primary text-primary-foreground border-primary' : 'bg-background text-muted-foreground'
                        }`}
                      >
                        {d.label}
                      </button>
                    );
                  })}
                </div>
                <p className="text-xs text-muted-foreground">
                  Reference data only — purchases, suppliers, stock and the shop's own ledger are
                  stored for reconciliation and never posted to the books. The shop stays the book
                  of record for its own sales.
                </p>
              </div>
            )}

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
