import { Fragment, useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Database, RefreshCcw, Save, Loader2, PlugZap } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { ABANDONED_RUN_REASON, isAbandonedRun } from '@/lib/syncLogState';
import { formatDate } from '@/lib/utils';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import TrackingLink from '@/components/dms/TrackingLink';

interface Provider {
  key: string;
  label: string;
  description: string;
  base_url_hint: string;
  auth_mode: string | null;
  credential: 'api_key' | 'either';
  credential_hint: string;
  paths: Record<string, string | null>;
  extra_checks: Record<string, string>;
}

/**
 * What is known about the sign-in before anything is sent.
 *
 * Computed from stored configuration, so it arrives with the page and is
 * there even when the DMS is unreachable — which is exactly when nobody can
 * otherwise find out whose login the sync would have used.
 */
interface CredentialCheck {
  source: string | null;
  identifier: string | null;
  vendor_account_id: string | null;
  has_password: boolean;
  problems: string[];
  notes: string[];
}

interface DmsConfig {
  credential?: CredentialCheck;
  id?: number;
  company_id?: number;
  /** Which delivery system this points at. Drives the path defaults. */
  provider?: string;
  driver?: 'api' | 'scrape' | null;
  dms_base_url?: string;
  dms_login_path?: string;
  dms_fetch_path?: string;
  dms_username?: string;
  /**
   * Write-only. The server never sends the stored password back, so this only
   * ever holds what the user just typed; `has_password` says whether one is
   * saved. Leaving it blank on save keeps the existing credential.
   */
  dms_password?: string;
  has_password?: boolean;
  /**
   * Write-only, same contract as the password. Some DMS installs issue a static
   * key instead of a login; when one is set it replaces the username/password
   * entirely.
   */
  dms_api_key?: string;
  has_api_key?: boolean;
  dms_packages_path?: string;
  dms_vendors_path?: string;
  auth_mode?: 'master' | 'vendor_key' | 'master_per_vendor';
  perspective?: 'courier' | 'vendor';
  sync_cod_cashouts?: boolean;
  cashout_sync_mode?: 'pending' | 'auto_approve' | 'notify';
  /** Which money bucket vendor-side COD income and courier charges post into. */
  cod_payment_method?: string;
  /** Where a vendor's COD income lands in their own chart of accounts. */
  records_own_sales?: boolean | null;
  cod_category_id?: string | null;
  /** And where the courier's delivery charges land as their expense. */
  charge_category_id?: string | null;
  payment_methods?: { key: string; label: string }[];
  branch_id?: string;
  sync_enabled?: boolean;
}

interface CategoryOption {
  id: string;
  name: string;
  type: string;
}

/** Result of a dry-run connection test — nothing is written by it. */
interface DmsTestResult {
  ok: boolean;
  message?: string;
  driver?: string;
  credential?: string;
  auth_mode?: string;
  perspective?: string;
  vendors_found?: number;
  vendor_names?: string[];
  packages_found?: number;
  /** The window actually searched — the test looks back, not at one day. */
  from_date?: string;
  days?: number;
  vendor_scope?: { id: string; vendor_name: string; dms_vendor_ref: string } | null;
  searches?: { bucket: string; query: Record<string, unknown>; rows: number; kept: number }[];
  /** Null for a courier, which owns every row the login can see. */
  packages_for_this_company?: number | null;
  delivered?: number;
  cod_total?: number;
  warning?: string | null;
  provider?: string;
  /** What the failed attempt actually used — the detail that identifies the fault. */
  checked?: {
    driver?: string;
    base_url?: string;
    login_path?: string;
    packages_path?: string;
    vendors_path?: string;
    auth_mode?: string;
    credential?: string;
  };
  /** Endpoints this provider serves beyond the DMS contract. */
  extra_checks?: Array<{
    label: string;
    path: string;
    ok: boolean;
    status: number | null;
    message: string | null;
  }>;
  mapping?: {
    mapped: Record<string, unknown>;
    missing_fields: string[];
    unmapped_keys: Record<string, string>;
    raw_keys: string[];
  } | null;
}

/**
 * A sync log row, in the fields the table actually has.
 *
 * The page was reading `message`, `records_processed` and `created_at`, and
 * dms_sync_logs has none of them — it has error_message, a set of per-phase
 * counts, started_at and completed_at, and no timestamps() at all. So every
 * row rendered a broken date, a dash for the message and zero for the count,
 * including the failed ones whose reason was in error_message the whole time.
 * A sync could fail every hour and the log would say nothing about why.
 */
interface DmsLog {
  id: string;
  status: string;
  sync_type?: string;
  sync_date?: string;
  error_message?: string | null;
  started_at?: string | null;
  completed_at?: string | null;
  package_count?: number;
  vendor_count?: number;
  posted_count?: number;
  matched_count?: number;
  new_count?: number;
}

function logTime(l: DmsLog): string {
  const at = l.completed_at || l.started_at;
  if (!at) return '—';
  const d = new Date(at);
  if (Number.isNaN(d.getTime())) return String(at);
  return d.toLocaleString(undefined, {
    year: 'numeric', month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit',
  });
}

/** What a run achieved, for the rows that did not fail. */
function logResult(l: DmsLog): string {
  if (isAbandonedRun(l)) {
    return 'Cut off before it finished — the process ended while it was still working';
  }
  if (l.status === 'running') return 'Running…';
  const parts: string[] = [];
  if (l.package_count) parts.push(`${l.package_count} package(s)`);
  if (l.vendor_count) parts.push(`${l.vendor_count} vendor(s)`);
  if (l.posted_count) parts.push(`${l.posted_count} posted`);
  if (l.matched_count) parts.push(`${l.matched_count} matched`);
  // A completed run that found nothing is a real outcome and worth saying so
  // rather than leaving a dash that reads like a missing value.
  return parts.length > 0 ? parts.join(' · ') : 'Nothing to bring in for that date';
}

export default function DmsSyncPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [config, setConfig] = useState<DmsConfig>({});
  const [providers, setProviders] = useState<Provider[]>([]);
  const [categories, setCategories] = useState<CategoryOption[]>([]);
  const [logs, setLogs] = useState<DmsLog[]>([]);
  /*
   | Why the sync would not even start, kept on the page.
   |
   | Three of the four ways Run Sync can be refused never reach the sync at
   | all — live sync switched off in the server .env, no saved password, no
   | connection configured — so no log row is written and the failure banner
   | below has nothing to show. Those refusals were a toast and nothing else,
   | which is "the button does nothing" to anyone who looked away.
   */
  const [refusal, setRefusal] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [running, setRunning] = useState(false);
  const [testing, setTesting] = useState(false);
  const [testResult, setTestResult] = useState<DmsTestResult | null>(null);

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

      // The vendor picks where their COD income and the courier's charges land,
      // so the page needs their own chart of accounts to offer.
      try {
        const catRes = await api.get(`/companies/${companyId}/categories`);
        const list = catRes.data?.data ?? catRes.data;
        setCategories(Array.isArray(list) ? list : []);
      } catch {
        // Not fatal — the rest of the page still configures the sync.
      }

      try {
        const { data } = await api.get(`/companies/${companyId}/dms-sync/providers`);
        setProviders(data.data ?? []);
      } catch {
        // Also not fatal: without the catalogue the form still works, it
        // just cannot offer to fill the paths in.
      }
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
        provider: config.provider || 'custom',
        driver: config.driver ?? null,
        // The old hardcoded defaults belong to a generic DMS and are wrong for
        // anything else, so they only apply when no provider was chosen. A
        // named provider's paths come from the server, which is the one place
        // that knows them.
        dms_login_path:
          config.dms_login_path || (config.provider && config.provider !== 'custom' ? '' : '/dmsadmin/login'),
        dms_fetch_path:
          config.dms_fetch_path ||
          (config.provider && config.provider !== 'custom' ? '' : '/dmsadmin/package/deliveries'),
        dms_packages_path: config.dms_packages_path || '',
        dms_vendors_path: config.dms_vendors_path || '',
        dms_username: config.dms_username || '',
        // Blank means "keep the saved one" — the server can't send it back for
        // us to round-trip, so an empty field must not clear it. Same for the
        // API key.
        dms_password: config.dms_password || '',
        dms_api_key: config.dms_api_key || '',
        auth_mode: config.auth_mode || 'master',
        perspective: config.perspective || 'courier',
        sync_cod_cashouts: Boolean(config.sync_cod_cashouts),
        cashout_sync_mode: config.cashout_sync_mode || 'pending',
        cod_payment_method: config.cod_payment_method || 'cash',
        records_own_sales: config.records_own_sales ?? null,
        cod_category_id: config.cod_category_id || null,
        charge_category_id: config.charge_category_id || null,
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

  // Test Connection scope: which shop, over how many days. Both default to
  // what the connection would do on its own.
  const [testVendorId, setTestVendorId] = useState<string>('');
  const [testDays, setTestDays] = useState<number>(30);
  const [testVendors, setTestVendors] = useState<{ id: string; name: string; ref: string; followed: boolean }[]>(
    [],
  );
  const [following, setFollowing] = useState(false);

  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}/dms-sync/vendors`, { params: { per_page: 100 } })
      .then((res) => {
        const rows = Array.isArray(res.data) ? res.data : (res.data?.data ?? []);
        setTestVendors(
          rows.map((v: any) => ({
            id: String(v.id),
            name: String(v.vendor_name ?? ''),
            ref: String(v.dms_vendor_ref ?? ''),
            followed: Boolean(v.track_parcels),
          })),
        );
      })
      // No vendors yet is an ordinary state — discovery has not run.
      .catch(() => setTestVendors([]));
  }, [companyId]);

  // Whether every parcel of this shop is read twice a day, for its order sheet.
  async function follow(name: string, followed: boolean) {
    try {
      setFollowing(true);
      await api.post(`/companies/${companyId}/dms-sync/followed-shops`, { vendor_name: name, followed });
      setTestVendors((all) => all.map((v) => (v.name === name ? { ...v, followed } : v)));
      toast.success(followed ? 'Parcel statuses will be read from the next run' : 'Parcel statuses are no longer read');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save that');
    } finally {
      setFollowing(false);
    }
  }

  /**
   * Dry-run the connection. Writes nothing, so it is safe to press repeatedly
   * while working out the right paths and credentials.
   */
  async function handleTestConnection() {
    try {
      setTesting(true);
      setTestResult(null);
      const res = await api.post(`/companies/${companyId}/dms-sync/test-connection`, {
        days: testDays,
        // Empty means "whoever the connection resolves to", which is what it
        // did before there was anything to choose.
        ...(testVendorId ? { vendor_account_id: testVendorId } : {}),
      });
      setTestResult(res.data);
      toast.success(
        `Connected — ${res.data.packages_found ?? 0} package(s), ${res.data.vendors_found ?? 0} vendor(s)`,
      );
    } catch (err: any) {
      // A bad path or credential comes back 422 with the reason; show it rather
      // than a generic failure, since diagnosing that is the whole point.
      const data = err?.response?.data;
      setTestResult(data?.ok === false ? data : { ok: false, message: data?.message || 'Connection failed' });
      toast.error(data?.message || 'Connection failed');
    } finally {
      setTesting(false);
    }
  }

  async function handleRunSync() {
    try {
      setRunning(true);
      // The sync runs inline and returns its finished log, so report what
      // actually happened. An unreachable DMS comes back as a `failed` log with
      // 200 rather than an exception.
      const res = await api.post(`/companies/${companyId}/dms-sync/run`);
      setRefusal(null);
      const log = res.data ?? {};
      if (log.status === 'failed') {
        // Twelve seconds, and the banner below keeps it after that. These
        // messages name an IP to allow or a path to correct; four seconds is
        // not long enough to read one, let alone copy it.
        toast.error(log.error_message || 'Sync failed', { duration: 12_000 });
      } else {
        const pulled = log.dms_synced_transactions?.length ?? 0;
        toast.success(
          pulled > 0
            ? `Sync complete — ${pulled} deliver${pulled === 1 ? 'y' : 'ies'} pulled`
            : 'Sync complete — nothing to pull for that date',
        );
      }
      await load();
    } catch (err: any) {
      // A refused or crashed request writes no log, so the page has to keep
      // the reason itself or it is lost with the toast.
      const why =
        err?.response?.data?.message ||
        (err?.response?.status
          ? `The server answered HTTP ${err.response.status} and the sync did not run.`
          : 'The request did not reach the server.');
      setRefusal(why);
      toast.error(why, { duration: 12_000 });
    } finally {
      setRunning(false);
    }
  }

  /** 'completed' is what a successful run writes, not 'success'. */
  function statusBadge(log: DmsLog) {
    // "running" on a run that died is a lie the row tells about itself, and the
    // one status a reader most needs to be able to disbelieve.
    if (isAbandonedRun(log)) {
      return <Badge variant="destructive">interrupted</Badge>;
    }

    const variant =
      log.status === 'completed' || log.status === 'success'
        ? 'default'
        : log.status === 'failed' || log.status === 'error'
          ? 'destructive'
          : 'secondary';

    return <Badge variant={variant}>{log.status}</Badge>;
  }
  /*
   | The most recent failure, kept on the page.
   |
   | The reason was only ever a toast, which is gone by the time somebody
   | wonders why the sync is not working — and the log table was reading a
   | column that does not exist, so it showed a dash. Between them, a sync
   | could fail every hour and the page would never say why.
   */
  // An interrupted run counts as a failure here, with the reason the row
  // cannot carry: it was killed before anything could write one.
  const lastFailure =
    logs.find((l) => (l.status === 'failed' && l.error_message) || isAbandonedRun(l)) ?? null;
  const lastFailureWhy = lastFailure
    ? (isAbandonedRun(lastFailure) ? ABANDONED_RUN_REASON : lastFailure.error_message) ?? ABANDONED_RUN_REASON
    : null;
  const lastSuccessAt = logs.find((l) => l.status === 'completed')?.completed_at ?? null;
  const failureIsCurrent =
    !!lastFailure &&
    (!lastSuccessAt ||
      new Date(lastFailure.completed_at ?? lastFailure.started_at ?? 0) > new Date(lastSuccessAt));


  return (
    <div className="max-w-4xl space-y-6">
      {/* Until a run succeeds. A sync that has been failing since Tuesday is
          visible to whoever is wondering why, rather than only to whoever
          happened to be watching when the toast appeared. */}
      {refusal && (
        <Card className="border-amber-300 bg-amber-50/70">
          <CardContent className="space-y-1 py-3 text-sm text-amber-900">
            <p className="font-semibold">The sync did not run.</p>
            <p className="whitespace-pre-wrap break-words">{refusal}</p>
          </CardContent>
        </Card>
      )}
      {/* Before the failure banner, because this needs no DMS and no attempt:
          it is what the stored configuration already says. A connection that
          cannot reach the panel at all still gets an answer here. */}
      {config.credential && (config.credential.problems.length > 0 || config.credential.notes.length > 0) && (
        <Card className={config.credential.problems.length > 0 ? 'border-red-300 bg-red-50/60' : 'border-amber-300 bg-amber-50/60'}>
          <CardContent className="space-y-2 py-3 text-sm">
            <p className="font-semibold">
              {config.credential.problems.length > 0
                ? 'This sign-in cannot work as saved.'
                : 'Worth checking about this sign-in.'}
            </p>
            {config.credential.source && (
              <p className="text-xs">
                The sync signs in as{' '}
                <span className="font-mono">{config.credential.identifier}</span>, using{' '}
                {config.credential.source}.
              </p>
            )}
            <ul className="list-disc space-y-1 pl-5">
              {config.credential.problems.map((p, i) => (
                <li key={`p${i}`} className="text-red-900">{p}</li>
              ))}
              {config.credential.notes.map((n, i) => (
                <li key={`n${i}`} className="text-amber-900">{n}</li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
      {failureIsCurrent && lastFailure && (
        <Card className="border-red-300 bg-red-50/60">
          <CardContent className="space-y-1 py-3 text-sm text-red-900">
            <p className="font-semibold">The last DMS sync failed.</p>
            <p className="whitespace-pre-wrap break-words">{lastFailureWhy}</p>
            <p className="text-xs">
              {logTime(lastFailure)}
              {lastSuccessAt ? ` · last succeeded ${logTime({ id: '', status: 'completed', completed_at: lastSuccessAt })}` : ' · no successful run recorded'}
            </p>
          </CardContent>
        </Card>
      )}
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
              {providers.length > 0 && (
                <div className="space-y-2">
                  <Label htmlFor="provider">Delivery system</Label>
                  <select
                    id="provider"
                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                    value={config.provider || 'custom'}
                    onChange={(e) => {
                      const chosen = providers.find((p) => p.key === e.target.value);

                      // Applying the preset here rather than only on save, so
                      // the operator can see what they are about to store and
                      // correct it — a form that silently rewrites itself on
                      // submit is one nobody trusts twice.
                      setConfig({
                        ...config,
                        provider: e.target.value,
                        ...(chosen
                          ? Object.fromEntries(
                              Object.entries(chosen.paths)
                                .filter(([, path]) => path)
                                .map(([field, path]) => [field, path]),
                            )
                          : {}),
                        ...(chosen?.auth_mode ? { auth_mode: chosen.auth_mode as DmsConfig['auth_mode'] } : {}),
                      });
                    }}
                    disabled={saving}
                  >
                    {providers.map((p) => (
                      <option key={p.key} value={p.key}>
                        {p.label}
                      </option>
                    ))}
                  </select>
                  {(() => {
                    const chosen = providers.find((p) => p.key === (config.provider || 'custom'));
                    return chosen ? (
                      <p className="text-xs text-muted-foreground">
                        {chosen.description} {chosen.credential_hint}
                      </p>
                    ) : null;
                  })()}

                  <div className="space-y-2 pt-3">
                    <Label htmlFor="driver">How it is read</Label>
                    <select
                      id="driver"
                      className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                      value={config.driver ?? ''}
                      onChange={(e) =>
                        setConfig({
                          ...config,
                          driver: (e.target.value || null) as DmsConfig['driver'],
                        })
                      }
                      disabled={saving}
                    >
                      <option value="">Decide from the delivery system</option>
                      <option value="api">Its JSON API — paths like /api/…</option>
                      <option value="scrape">Its web admin — log in and read the pages</option>
                    </select>
                    <p className="text-xs text-muted-foreground">
                      The two are read in completely different ways: one posts to an endpoint and
                      reads JSON, the other fetches the login form, submits it and parses the
                      pages. Set this when the paths below are API endpoints but the delivery
                      system is not one we know by name — otherwise the login form is fetched from
                      an API path and the sync fails with a 404.
                    </p>
                  </div>
                </div>
              )}

              <div className="space-y-2">
                <Label htmlFor="dms_base_url">Base URL</Label>
                <Input
                  id="dms_base_url"
                  type="url"
                  placeholder={
                    providers.find((p) => p.key === (config.provider || 'custom'))?.base_url_hint ||
                    'https://dms.example.com'
                  }
                  value={config.dms_base_url || ''}
                  onChange={(e) => setConfig({ ...config, dms_base_url: e.target.value })}
                  disabled={saving}
                  required
                />
              </div>
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="dms_username">Username</Label>
                  <Input
                    id="dms_username"
                    value={config.dms_username || ''}
                    onChange={(e) => setConfig({ ...config, dms_username: e.target.value })}
                    disabled={saving}
                    required={!config.has_api_key && !config.dms_api_key}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="dms_password">Password</Label>
                  <Input
                    id="dms_password"
                    type="password"
                    placeholder={config.has_password ? 'Saved — leave blank to keep' : ''}
                    value={config.dms_password || ''}
                    onChange={(e) => setConfig({ ...config, dms_password: e.target.value })}
                    disabled={saving}
                    required={!config.has_password && !config.has_api_key && !config.dms_api_key}
                  />
                  {config.has_password && (
                    <p className="text-xs text-muted-foreground">
                      Stored encrypted and never shown again. Type a new one only to change it.
                    </p>
                  )}
                </div>
              </div>

              <div className="space-y-2">
                <Label htmlFor="dms_api_key">API key</Label>
                <Input
                  id="dms_api_key"
                  type="password"
                  placeholder={config.has_api_key ? 'Saved — leave blank to keep' : 'Optional'}
                  value={config.dms_api_key || ''}
                  onChange={(e) => setConfig({ ...config, dms_api_key: e.target.value })}
                  disabled={saving}
                />
                <p className="text-xs text-muted-foreground">
                  For a DMS that issues a static key instead of a login. When set it replaces the
                  username and password — the sync skips the login step entirely and sends the key
                  as both a bearer token and an <code>X-API-KEY</code> header. Stored encrypted.
                </p>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="auth_mode">Vendor access</Label>
                  <select
                    id="auth_mode"
                    value={config.auth_mode || 'master'}
                    onChange={(e) => setConfig({ ...config, auth_mode: e.target.value as DmsConfig['auth_mode'] })}
                    disabled={saving}
                    className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                  >
                    <option value="master">One credential, all vendors</option>
                    <option value="master_per_vendor">One credential, fetched per vendor</option>
                    <option value="vendor_key">Each vendor has its own key</option>
                  </select>
                  <p className="text-xs text-muted-foreground">
                    The last two fetch once per vendor account, so run vendor discovery first.
                  </p>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="perspective">This company is the</Label>
                  <select
                    id="perspective"
                    value={config.perspective || 'courier'}
                    onChange={(e) => setConfig({ ...config, perspective: e.target.value as DmsConfig['perspective'] })}
                    disabled={saving}
                    className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                  >
                    <option value="courier">Courier — we deliver for vendors</option>
                    <option value="vendor">Vendor shop — a courier delivers for us</option>
                  </select>
                  <p className="text-xs text-muted-foreground">
                    {config.perspective === 'vendor'
                      ? 'COD held is money owed to you, and commission posts as an expense. Rider reconciliation is skipped.'
                      : 'COD held is money you owe the vendor, and commission posts as income. Rider collections are reconciled.'}
                  </p>
                </div>
              </div>
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="dms_login_path">Login path</Label>
                  <Input
                    id="dms_login_path"
                    placeholder="/dmsadmin/login"
                    value={config.dms_login_path || ''}
                    onChange={(e) => setConfig({ ...config, dms_login_path: e.target.value })}
                    disabled={saving}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="dms_fetch_path">Deliveries path</Label>
                  <Input
                    id="dms_fetch_path"
                    placeholder="/dmsadmin/package/deliveries"
                    value={config.dms_fetch_path || ''}
                    onChange={(e) => setConfig({ ...config, dms_fetch_path: e.target.value })}
                    disabled={saving}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="dms_packages_path">Packages path</Label>
                  <Input
                    id="dms_packages_path"
                    placeholder="Defaults to the deliveries path"
                    value={config.dms_packages_path || ''}
                    onChange={(e) => setConfig({ ...config, dms_packages_path: e.target.value })}
                    disabled={saving}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="dms_vendors_path">Vendors path</Label>
                  <Input
                    id="dms_vendors_path"
                    placeholder="/dmsadmin/vendor/lists"
                    value={config.dms_vendors_path || ''}
                    onChange={(e) => setConfig({ ...config, dms_vendors_path: e.target.value })}
                    disabled={saving}
                  />
                </div>
                <p className="col-span-2 text-xs text-muted-foreground">
                  Appended to the base URL. On a DMS with no JSON API the sync signs in through the
                  login form (carrying its CSRF token) and reads the Deliveries report. The packages
                  and vendors paths are used by the JSON driver. Change these only if the DMS moves
                  those endpoints.
                </p>
              </div>
              <div className="grid gap-3 sm:grid-cols-2">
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
                  <Label htmlFor="cod_payment_method">COD posts into</Label>
                  <select
                    id="cod_payment_method"
                    value={config.cod_payment_method || 'cash'}
                    onChange={(e) => setConfig({ ...config, cod_payment_method: e.target.value })}
                    disabled={saving}
                    className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                  >
                    {(config.payment_methods?.length
                      ? config.payment_methods
                      : [{ key: 'cash', label: 'Cash' }]
                    ).map((m) => (
                      <option key={m.key} value={m.key}>{m.label}</option>
                    ))}
                  </select>
                  <p className="text-xs text-muted-foreground">
                    {config.perspective === 'vendor'
                      ? 'Which bucket your COD income and the courier’s delivery charges land in. Usually Bank — the customer paid the rider in cash, but the courier settles with you by transfer, so booking it as Cash would overstate your till and leave the bank reconciliation unable to match it.'
                      : 'Which bucket the commission posts into.'}
                  </p>
                </div>

                {config.perspective === 'vendor' && (
                  <div className="space-y-2">
                    <Label htmlFor="records_own_sales">Do you record your own sales?</Label>
                    <select
                      id="records_own_sales"
                      value={config.records_own_sales === null || config.records_own_sales === undefined ? '' : String(config.records_own_sales)}
                      onChange={(e) =>
                        setConfig({
                          ...config,
                          records_own_sales: e.target.value === '' ? null : e.target.value === 'true',
                        })
                      }
                      disabled={saving}
                      className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                    >
                      <option value="">Work it out from my books</option>
                      <option value="false">No — the courier's settlement is my record of the sale</option>
                      <option value="true">Yes — I enter my own sales</option>
                    </select>
                    <p className="text-xs text-muted-foreground">
                      This decides one thing: whether the courier's payment is income here. If you
                      already enter each sale, that payment is settling money you have booked, so
                      counting it again would state your revenue at about twice what you earned —
                      pick Yes and it stops posting as income. Either way the courier's charges
                      still post as your expense.
                    </p>
                  </div>
                )}

                {config.perspective === 'vendor' && (
                  <div className="space-y-2">
                    <Label htmlFor="cod_category_id">COD income goes to</Label>
                    <select
                      id="cod_category_id"
                      value={config.cod_category_id || ''}
                      onChange={(e) => setConfig({ ...config, cod_category_id: e.target.value || null })}
                      disabled={saving}
                      className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                    >
                      <option value="">Uncategorised</option>
                      {categories.filter((c) => c.type === 'income').map((c) => (
                        <option key={c.id} value={c.id}>{c.name}</option>
                      ))}
                    </select>
                    <p className="text-xs text-muted-foreground">
                      The COD the courier collects is your sales revenue, so it posts as income
                      here. Pick the account you want it to show under.
                    </p>
                  </div>
                )}

                {config.perspective === 'vendor' && (
                  <div className="space-y-2">
                    <Label htmlFor="charge_category_id">Delivery charges go to</Label>
                    <select
                      id="charge_category_id"
                      value={config.charge_category_id || ''}
                      onChange={(e) => setConfig({ ...config, charge_category_id: e.target.value || null })}
                      disabled={saving}
                      className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                    >
                      <option value="">Same account as COD income</option>
                      {categories.filter((c) => c.type === 'expense').map((c) => (
                        <option key={c.id} value={c.id}>{c.name}</option>
                      ))}
                    </select>
                    <p className="text-xs text-muted-foreground">
                      What the courier keeps out of each settlement is your cost of getting the
                      goods to the customer, so it posts as an expense. Keep it separate from the
                      income account or your delivery cost never shows up in the P&amp;L.
                    </p>
                  </div>
                )}

                {config.perspective === 'vendor' && (
                  <div className="space-y-2">
                    <Label htmlFor="cashout_sync_mode">When the courier settles a cashout</Label>
                    <select
                      id="cashout_sync_mode"
                      value={config.cashout_sync_mode || 'pending'}
                      onChange={(e) =>
                        setConfig({ ...config, cashout_sync_mode: e.target.value as DmsConfig['cashout_sync_mode'] })
                      }
                      disabled={saving}
                      className="h-10 w-full rounded-md border border-input bg-background px-3 text-sm"
                    >
                      <option value="pending">Record it for me to review</option>
                      <option value="auto_approve">Record and approve it automatically</option>
                      <option value="notify">Don’t record it — I’ll enter it myself</option>
                    </select>
                    <p className="text-xs text-muted-foreground">
                      Your choice, not the courier’s. A receipt you have already approved is never
                      changed or removed if the courier later edits their own record.
                    </p>
                  </div>
                )}

                <div className="space-y-2">
                  <Label>Draft COD cashouts</Label>
                  <div className="flex items-center gap-2 h-10">
                    <input
                      id="sync_cod_cashouts"
                      type="checkbox"
                      checked={Boolean(config.sync_cod_cashouts)}
                      onChange={(e) => setConfig({ ...config, sync_cod_cashouts: e.target.checked })}
                      disabled={saving || config.perspective === 'vendor'}
                      className="h-4 w-4 rounded border-input"
                    />
                    <Label htmlFor="sync_cod_cashouts" className="text-sm text-muted-foreground cursor-pointer">
                      Create a pending cashout per vendor per day
                    </Label>
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Fills in what the DMS says was collected and our commission. What was actually
                    paid, and completing the settlement, stay manual — and a cashout you have
                    already completed is never rewritten. None are made while COD Cashout fills
                    itself from the DMS invoices, so the same COD never comes in twice.
                  </p>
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
              <div className="flex flex-wrap items-end justify-end gap-2">
                {/* What to test, so "0 packages" stops being a question about
                    which vendor and which window it was even asking for. */}
                <div className="mr-auto flex flex-wrap items-end gap-2">
                  <div className="space-y-1">
                    <Label className="text-xs text-muted-foreground" htmlFor="test_vendor">
                      Test vendor
                    </Label>
                    <select
                      id="test_vendor"
                      className="h-9 w-56 rounded-md border border-input bg-background px-3 text-sm"
                      value={testVendorId}
                      onChange={(e) => setTestVendorId(e.target.value)}
                    >
                      <option value="">
                        {testVendors.length ? 'This connection’s own vendor' : 'No vendors discovered yet'}
                      </option>
                      {testVendors.map((v) => (
                        <option key={v.id} value={v.id}>
                          {v.name}
                          {v.ref ? ` (${v.ref})` : ''}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div className="space-y-1">
                    <Label className="text-xs text-muted-foreground" htmlFor="test_days">
                      Days back
                    </Label>
                    <Input
                      id="test_days"
                      type="number"
                      min={1}
                      max={365}
                      className="w-24"
                      value={testDays}
                      onChange={(e) => setTestDays(Math.max(1, Math.min(365, Number(e.target.value) || 1)))}
                    />
                  </div>
                </div>
                <Button
                  type="button"
                  variant="outline"
                  onClick={handleTestConnection}
                  disabled={testing || saving || !config.id}
                  title={config.id ? 'Save first, then test the saved settings' : 'Save the configuration first'}
                >
                  {testing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <PlugZap className="mr-2 h-4 w-4" />}
                  {testing ? 'Testing...' : 'Test Connection'}
                </Button>
                <Button type="submit" disabled={saving}>
                  <Save className="mr-2 h-4 w-4" />
                  {saving ? 'Saving...' : 'Save Configuration'}
                </Button>
              </div>
            </form>
          )}

          {testResult && (
            <div
              className={`mt-4 rounded-md border p-3 text-sm ${
                testResult.ok ? 'border-emerald-500/40 bg-emerald-500/5' : 'border-destructive/40 bg-destructive/5'
              }`}
            >
              {testResult.ok ? (
                <>
                  <p className="font-medium">
                    Connected via {testResult.driver} · {testResult.credential} · {testResult.auth_mode}
                  </p>
                  <p className="mt-1 text-muted-foreground">
                    {testResult.vendors_found} vendor(s) ·{' '}
                    {/* Two numbers when they differ: what the credential opens,
                        and what the sync would take. One number for both would
                        promise packages the sync then drops. */}
                    {testResult.packages_for_this_company != null &&
                    testResult.packages_for_this_company !== testResult.packages_found
                      ? `${testResult.packages_for_this_company} of ${testResult.packages_found} package(s) are this company's`
                      : `${testResult.packages_found} package(s)`}{' '}
                    · {testResult.delivered} delivered · COD{' '}
                    {Number(testResult.cod_total ?? 0).toLocaleString()}
                  </p>

                  {testResult.packages_found === 0 && (
                    // It used to point at the unmapped keys below, which cannot
                    // exist here: those come from a sample package, and there is
                    // no sample when nothing came back. A report that was read
                    // but not understood now fails outright with what it saw, so
                    // reaching this line means the date really was empty.
                    <p className="mt-2 text-amber-600">
                      Connected and the report was read — there were simply no packages
                      {testResult.days ? ` in the last ${testResult.days} days` : ' on this date'}.
                    </p>
                  )}

                  {/* Reported per endpoint, because a feed whose vendor list
                      works and whose financials 404 is a specific problem —
                      and one that would otherwise only surface at month end. */}
                  {testResult.extra_checks && testResult.extra_checks.length > 0 && (
                    <div className="mt-3 space-y-1">
                      {testResult.extra_checks.map((check) => (
                        <p
                          key={check.path}
                          className={check.ok ? 'text-muted-foreground' : 'text-amber-600'}
                        >
                          {check.ok ? '✓' : '✗'} {check.label}
                          {check.message ? ` — ${check.message}` : ''}
                        </p>
                      ))}
                    </div>
                  )}

                  {/* The point of the whole panel: what we read, and what we
                      ignored. An unmapped key with a real value is usually the
                      one that should have been in the field map. */}
                  {testResult.mapping && (
                    <div className="mt-3 space-y-2">
                      {testResult.mapping.missing_fields.length > 0 && (
                        <p className="text-xs">
                          <span className="font-medium">Fields we couldn&apos;t fill:</span>{' '}
                          <code className="text-amber-600">
                            {testResult.mapping.missing_fields.join(', ')}
                          </code>
                        </p>
                      )}
                      {Object.keys(testResult.mapping.unmapped_keys).length > 0 && (
                        <p className="text-xs">
                          <span className="font-medium">Keys the DMS sent that we ignored:</span>{' '}
                          <code className="text-amber-600">
                            {Object.entries(testResult.mapping.unmapped_keys)
                              .map(([k, v]) => `${k}=${v}`)
                              .join(', ')}
                          </code>
                        </p>
                      )}
                      <details className="text-xs">
                        <summary className="cursor-pointer text-muted-foreground">
                          Sample package as we mapped it
                        </summary>
                        <pre className="mt-2 overflow-x-auto rounded bg-muted p-2">
                          {JSON.stringify(testResult.mapping.mapped, null, 2)}
                        </pre>
                      </details>
                    </div>
                  )}

                  {testResult.warning && (
                    <p className="mt-2 text-amber-600">{testResult.warning}</p>
                  )}

                  {/* What each search actually asked, and what came back. The
                      probe and the fetch kept disagreeing about the same query
                      with no way to see both. */}
                  {!!testResult.searches?.length && (
                    <details className="mt-3">
                      <summary className="cursor-pointer text-xs text-muted-foreground">
                        What each search asked for
                      </summary>
                      <div className="mt-2 space-y-2">
                        {testResult.searches.map((s, i) => (
                          <div key={i} className="rounded bg-muted p-2 text-xs">
                            <div className="font-medium">
                              {s.bucket} — {s.rows} row(s) read, {s.kept} kept
                            </div>
                            <pre className="mt-1 overflow-x-auto">
                              {Object.entries(s.query)
                                .map(([k, v]) => `${k}=${Array.isArray(v) ? v.join(',') : v}`)
                                .join('  ')}
                            </pre>
                          </div>
                        ))}
                      </div>
                    </details>
                  )}
                </>
              ) : (
                <>
                  <p className="font-medium text-destructive">{testResult.message}</p>
                  {testResult.checked && (
                    // The message says what went wrong; this says what it was
                    // asked of. A 404 is a wrong path, a wrong base URL or the
                    // wrong kind of client, and only these lines tell them apart.
                    <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
                      {[
                        ['Read as', testResult.checked.driver],
                        ['Base URL', testResult.checked.base_url],
                        ['Login path', testResult.checked.login_path],
                        ['Packages path', testResult.checked.packages_path],
                        ['Vendors path', testResult.checked.vendors_path],
                        ['Auth mode', testResult.checked.auth_mode],
                        ['Credential', testResult.checked.credential],
                      ]
                        .filter(([, value]) => value)
                        .map(([label, value]) => (
                          <Fragment key={label as string}>
                            <dt className="text-muted-foreground">{label}</dt>
                            <dd className="break-all font-mono">{value}</dd>
                          </Fragment>
                        ))}
                    </dl>
                  )}
                </>
              )}
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Shops whose parcels are followed</CardTitle>
        </CardHeader>
        <CardContent className="space-y-3">
          <p className="text-sm text-muted-foreground">
            At 9:35 AM and at 1:35, 7:35 and 9:35 PM the status of every parcel of these shops is read, prepaid and
            returned ones too, so an order sheet can be kept up to date. It never touches the books.
          </p>
          <ul className="space-y-2">
            {testVendors
              .filter((v) => v.followed)
              .map((v) => (
                <li key={v.name} className="flex items-center justify-between gap-3 rounded-md border px-3 py-2 text-sm">
                  <span className="min-w-0 break-words">{v.name}</span>
                  <Button type="button" variant="outline" size="sm" disabled={following} onClick={() => follow(v.name, false)}>
                    Stop
                  </Button>
                </li>
              ))}
          </ul>
          <select
            aria-label="Follow a shop"
            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm sm:w-72"
            value=""
            disabled={following}
            onChange={(e) => e.target.value && follow(e.target.value, true)}
          >
            <option value="">Follow a shop…</option>
            {testVendors
              .filter((v) => !v.followed)
              .map((v) => (
                <option key={v.name} value={v.name}>
                  {v.name}
                </option>
              ))}
          </select>
        </CardContent>
      </Card>

      <TrackingLink companyId={companyId} />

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
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Reason / result</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Packages</th>
                  </tr>
                </thead>
                <tbody>
                  {logs.map((l) => (
                    <tr key={l.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 whitespace-nowrap text-muted-foreground">{logTime(l)}</td>
                      <td className="py-3 px-3">{statusBadge(l)}</td>
                      {/* error_message, not `message`. This column read a
                          field the table does not have, so every row showed a
                          dash — including the failed ones, whose reason was
                          sitting in error_message the whole time. */}
                      <td className="py-3 px-3 text-muted-foreground">
                        {l.error_message ? (
                          <span className="whitespace-pre-wrap break-words text-red-700">{l.error_message}</span>
                        ) : (
                          logResult(l)
                        )}
                      </td>
                      <td className="py-3 px-3 text-right tabular-nums">{l.package_count ?? 0}</td>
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
                      <p className="break-words font-medium">
                        {l.error_message ? (
                          <span className="text-red-700">{l.error_message}</span>
                        ) : (
                          logResult(l)
                        )}
                      </p>
                      <p className="text-xs text-muted-foreground">{logTime(l)}</p>
                    </div>
                    <p className="shrink-0 text-right font-semibold tabular-nums">{l.package_count ?? 0}</p>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span className="flex items-center gap-1">Status: {statusBadge(l)}</span>
                    <span>Packages: {l.package_count ?? 0}</span>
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
