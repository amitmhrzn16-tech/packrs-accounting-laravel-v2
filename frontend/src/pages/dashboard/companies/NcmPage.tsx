import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Ban,
  Truck,
  RefreshCcw,
  Save,
  Loader2,
  PlugZap,
  Wallet,
  Clock,
  CheckCircle2,
  AlertTriangle,
  FileSpreadsheet,
  Printer,
  Receipt,
} from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import NcmCodTransferPrint, {
  type PrintableTransfer,
} from '@/components/NcmCodTransferPrint';
import NcmTransfersInBooks from '@/components/ncm/NcmTransfersInBooks';
import { StatCard } from '@/components/dashboard/StatCard';
import NcmBalanceLink from '@/components/ncm/NcmBalanceLink';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface NcmConfig {
  id?: string;
  environment?: 'demo' | 'production';
  base_url?: string;
  orders_path?: string;
  /** Query parameter names for the orders date range (NCM's API is strict). */
  orders_from_param?: string;
  orders_to_param?: string;
  order_detail_path?: string;
  statuses_path?: string;
  branches_path?: string;
  /**
   * Write-only. The server never sends the stored token back, so this only ever
   * holds what the user just typed; `has_token` says whether one is saved.
   * Leaving it blank on save keeps the existing token.
   */
  api_token?: string;
  has_token?: boolean;
  /** Vendor-portal login — the only source of historical orders. */
  portal_email?: string;
  portal_password?: string;
  has_portal_password?: boolean;
  /** Why the last COD settlement fetch failed; null once one succeeds. */
  cod_last_error?: string | null;
  cod_last_attempted_at?: string | null;
  cod_release_threshold?: number | string;
  cod_release_auto_ticket?: boolean;
  /**
   * Callback URL to hand to NCM. Contains the per-company secret — NCM sends
   * no signature, so the URL itself is the credential.
   */
  webhook_url?: string | null;
  webhook_last_received_at?: string | null;
  vendor_email?: string;
  sync_enabled?: boolean;
  sync_frequency?: 'hourly' | 'daily';
  last_sync_at?: string | null;
  effective_base_url?: string;
  effective_paths?: Record<string, string>;
}

interface BucketTotals {
  orders: number;
  cod_amount: number;
  payable_amount: number;
}

interface Summary {
  in_transit: BucketTotals;
  cod_pending: BucketTotals;
  released: BucketTotals;
  cancelled: BucketTotals;
  /** The cancelled bucket in two: orders called off, and parcels sent back. */
  called_off?: { orders: number; cod_amount: number };
  returned?: { orders: number; cod_amount: number };
  unknown: BucketTotals;
  reconciliation: {
    matched: { orders: number; payable_amount: number };
    mismatched: { orders: number; payable_amount: number };
    no_cashout: { orders: number; payable_amount: number };
  };
  /** Whether anything can move an order out of "pending release". */
  release_feed?: { active: boolean; released_orders: number; warning: string | null };
  cod_release?: {
    threshold: number;
    pending: number;
    reached: boolean;
    blocked: boolean;
    /** 'ncm' = read from NCM's own COD Pending report; 'derived' = local guess. */
    source?: 'ncm' | 'derived';
    fetched_at?: string | null;
    auto_ticket: boolean;
    reason: string | null;
  } | null;
}

interface NcmOrder {
  id: string;
  ncm_order_id: string;
  vendor_order_ref?: string | null;
  customer_name?: string | null;
  customer_phone?: string | null;
  destination_branch?: string | null;
  cod_amount: number | string;
  delivery_charge: number | string;
  payable_amount: number | string;
  ncm_status?: string | null;
  payment_bucket: string;
  match_status: string;
  order_date?: string | null;
  released_at?: string | null;
}

/** One COD settlement NCM has paid out. */
interface CodTransfer {
  id: string;
  cod_id: string;
  transfer_date: string | null;
  orders_count: number;
  amount: number | string;
  details_synced_at: string | null;
}

interface ReconciliationRow {
  date: string;
  ncm_orders: number;
  ncm_released: number;
  cashout_count: number;
  cashout_total: number;
  gap: number;
  status: 'matched' | 'mismatched' | 'no_cashout';
}

interface SyncLog {
  id: string;
  sync_type: string;
  status: string;
  from_date?: string | null;
  to_date?: string | null;
  fetched_count: number;
  created_count: number;
  updated_count: number;
  matched_count: number;
  error_message?: string | null;
  started_at: string;
}

const BUCKET_LABELS: Record<string, string> = {
  in_transit: 'In transit',
  cod_pending: 'COD pending release',
  released: 'Released',
  cancelled: 'Cancelled / returned',
  unknown: 'Unclassified',
};

const MATCH_LABELS: Record<string, string> = {
  matched: 'Matched',
  mismatched: 'Mismatched',
  no_cashout: 'No cashout',
  unmatched: 'Not reconciled',
};

const EMPTY_BUCKET: BucketTotals = { orders: 0, cod_amount: 0, payable_amount: 0 };

function today() {
  return new Date().toISOString().split('T')[0];
}

function daysAgo(n: number) {
  const d = new Date();
  d.setDate(d.getDate() - n);
  return d.toISOString().split('T')[0];
}

export default function NcmPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, modules } = useCompanyFeatures(companyId);
  const canEdit = can('ncm', 'edit');

  const [config, setConfig] = useState<NcmConfig>({});
  const [summary, setSummary] = useState<Summary | null>(null);
  const [orders, setOrders] = useState<NcmOrder[]>([]);
  const [reconciliation, setReconciliation] = useState<ReconciliationRow[]>([]);
  const [logs, setLogs] = useState<SyncLog[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [running, setRunning] = useState(false);
  const [testing, setTesting] = useState(false);
  const [range, setRange] = useState({ from: daysAgo(30), to: today() });
  const [bucket, setBucket] = useState('all');
  const [transfers, setTransfers] = useState<CodTransfer[]>([]);
  const [transferTotals, setTransferTotals] = useState({ transfers: 0, amount: 0, orders: 0 });
  /*
   * The settlements have their own date range, and it starts empty — meaning
   * all of them.
   *
   * They used to borrow the order range above, which opens on the last thirty
   * days. But the sync stores every settlement NCM has ever paid, with no date
   * bound at all, so a payout from six weeks ago was in the database and
   * invisible on the screen — and looked exactly like nothing having been
   * fetched. Settlements are counted in hundreds where orders run to tens of
   * thousands, so there is no reason to window them by default.
   */
  const [transferRange, setTransferRange] = useState({ from: '', to: '' });
  /** How many exist in total, so an empty filter result cannot read as empty data. */
  const [transfersEverCount, setTransfersEverCount] = useState<number | null>(null);
  const [printing, setPrinting] = useState<PrintableTransfer | null>(null);
  const [printTotals, setPrintTotals] =
    useState<{ cod: number; charge: number; net: number; count: number } | null>(null);
  const [openingStatement, setOpeningStatement] = useState<string | null>(null);
  const [printCompany, setPrintCompany] = useState<string | null>(null);

  useEffect(() => {
    if (!modules) return;
    load();
  }, [companyId, modules, range.from, range.to, bucket, transferRange.from, transferRange.to]);

  /**
   * Fetch one settlement's statement and open it for printing.
   *
   * Loaded on demand rather than with the list: a company has hundreds of
   * settlements and each carries dozens of order lines, so pulling every line
   * to render a table of totals would be most of a megabyte nobody reads.
   */
  async function openStatement(transfer: CodTransfer) {
    try {
      setOpeningStatement(transfer.id);
      const res = await api.get(`/companies/${companyId}/ncm/cod-transfers/${transfer.id}`);
      setPrintTotals(res.data?.line_totals ?? null);
      setPrintCompany(res.data?.company_name ?? null);
      setPrinting(res.data?.data ?? null);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not open that statement');
    } finally {
      setOpeningStatement(null);
    }
  }

  /**
   * Download through the API client rather than a bare link, so the request
   * carries the session the rest of the page uses. A plain href would arrive
   * unauthenticated and hand somebody a login page saved as .xlsx.
   */
  async function downloadExcel(transferId?: string) {
    try {
      const res = await api.get(`/companies/${companyId}/ncm/cod-transfers/export`, {
        params: transferId
          ? { transfer: transferId }
          : { from: range.from, to: range.to },
        responseType: 'blob',
      });
      const url = URL.createObjectURL(new Blob([res.data]));
      const a = document.createElement('a');
      a.href = url;
      a.download = transferId ? `NCM-settlement-${transferId}.xlsx` : 'NCM-cod-settlements.xlsx';
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } catch {
      toast.error('Could not download the spreadsheet');
    }
  }

  async function load() {
    try {
      setIsLoading(true);
      const params: Record<string, string> = { from: range.from, to: range.to };
      const orderParams = bucket === 'all' ? params : { ...params, bucket };

      const [cfgRes, summaryRes, ordersRes, reconRes, logsRes, transfersRes, everRes] = await Promise.all([
        api.get(`/companies/${companyId}/ncm/config`),
        api.get(`/companies/${companyId}/ncm/summary`, { params }),
        api.get(`/companies/${companyId}/ncm/orders`, { params: orderParams }),
        api.get(`/companies/${companyId}/ncm/reconciliation`, { params }),
        api.get(`/companies/${companyId}/ncm/logs`),
        api.get(`/companies/${companyId}/ncm/cod-transfers`, {
          params: {
            ...(transferRange.from ? { from: transferRange.from } : {}),
            ...(transferRange.to ? { to: transferRange.to } : {}),
            per_page: 200,
          },
        }),
        // One row, read only for its total: the count of every settlement held,
        // whatever its date. This is what lets the empty state tell the truth
        // about which kind of empty it is.
        api.get(`/companies/${companyId}/ncm/cod-transfers`, { params: { per_page: 1 } })
          .catch(() => null),
      ]);

      const cfg = cfgRes.data?.data ?? cfgRes.data;
      setConfig(cfg && typeof cfg === 'object' && !Array.isArray(cfg) ? cfg : {});
      setSummary(summaryRes.data ?? null);
      setOrders(ordersRes.data?.data ?? []);
      setReconciliation(reconRes.data?.data ?? []);
      setLogs(logsRes.data?.data ?? []);
      setTransfers(transfersRes.data?.data ?? []);
      setTransferTotals(
        transfersRes.data?.totals ?? { transfers: 0, amount: 0, orders: 0 },
      );
      setTransfersEverCount(everRes?.data?.totals?.transfers ?? null);
    } catch {
      toast.error('Failed to load NCM data');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleSaveConfig(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      await api.put(`/companies/${companyId}/ncm/config`, {
        environment: config.environment || 'production',
        base_url: config.base_url || '',
        orders_path: config.orders_path || '',
        cod_release_threshold: config.cod_release_threshold ?? 500000,
        cod_release_auto_ticket: Boolean(config.cod_release_auto_ticket),
        portal_email: config.portal_email || '',
        portal_password: config.portal_password || '',
        orders_from_param: config.orders_from_param || '',
        orders_to_param: config.orders_to_param || '',
        order_detail_path: config.order_detail_path || '',
        statuses_path: config.statuses_path || '',
        branches_path: config.branches_path || '',
        // Blank means "keep the saved one" — the server can't send it back for
        // us to round-trip, so an empty field must not clear it.
        api_token: config.api_token || '',
        vendor_email: config.vendor_email || '',
        sync_enabled: Boolean(config.sync_enabled),
        sync_frequency: config.sync_frequency || 'hourly',
      });
      toast.success('NCM settings saved');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save NCM settings');
    } finally {
      setSaving(false);
    }
  }

  async function handleTestConnection() {
    try {
      setTesting(true);
      const res = await api.post(`/companies/${companyId}/ncm/test-connection`);
      const result = res.data ?? {};
      if (result.ok) {
        toast.success(result.message || 'Connected to NCM');
      } else {
        toast.error(result.message || 'NCM rejected the connection');
      }
      // The connection can be fine while syncing is switched off in the server
      // environment — surface that separately so a green tick isn't mistaken
      // for "data will now flow".
      if (result.warning) {
        toast.warning(result.warning, { duration: 10000 });
      }
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not reach NCM');
    } finally {
      setTesting(false);
    }
  }

  async function handleRunSync() {
    try {
      setRunning(true);
      // The sync runs inline and returns its finished log, so report what
      // actually happened rather than an optimistic "triggered".
      const res = await api.post(`/companies/${companyId}/ncm/sync`, {
        from: range.from,
        to: range.to,
      });
      const log = res.data ?? {};
      if (log.status === 'failed') {
        toast.error(log.error_message || 'Sync failed');
      } else {
        toast.success(
          `Sync complete — ${log.fetched_count ?? 0} order(s) pulled, ${log.created_count ?? 0} new`,
        );
      }
      // The COD feed is a separate request to the portal and can fail on its
      // own — a blocked IP, a rejected login, a changed page. It used to fail
      // into a server log, so the orders reported success and the settlements
      // silently never arrived. Held on screen, because it ends in something
      // to do.
      if (log.cod_error) {
        toast.error(`COD settlements not fetched: ${log.cod_error}`, { duration: 15_000 });
      }
      await load();
    } catch (err: any) {
      const data = err?.response?.data;
      toast.error(data?.error_message || data?.message || 'Failed to run sync');
    } finally {
      setRunning(false);
    }
  }

  const codPending = summary?.cod_pending ?? EMPTY_BUCKET;
  /**
   * NCM's own pending figure, when the COD position has been pulled. Until
   * then the local derivation counts every delivered order, including COD
   * already paid — on this account that was 13.7x the real number — so the
   * amount is withheld rather than shown with a caveat.
   */
  const codFromNcm = summary?.cod_release?.source === 'ncm';
  const releaseFeedActive = codFromNcm || summary?.release_feed?.active === true;
  const released = summary?.released ?? EMPTY_BUCKET;
  const inTransit = summary?.in_transit ?? EMPTY_BUCKET;
  const unknown = summary?.unknown ?? EMPTY_BUCKET;
  const gapRows = reconciliation.filter((r) => r.status !== 'matched');

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">NCM (Nepal Can Move)</h1>
          <p className="text-sm text-muted-foreground">
            Pull vendor orders and reconcile released COD against your cashouts
          </p>
        </div>
        <div className="flex gap-2">
          {canEdit && (
            <Button variant="outline" onClick={handleTestConnection} disabled={testing || !config.has_token}>
              {testing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <PlugZap className="mr-2 h-4 w-4" />}
              {testing ? 'Testing...' : 'Test Connection'}
            </Button>
          )}
          {canEdit && (
            <Button onClick={handleRunSync} disabled={running || !config.sync_enabled || !config.has_token}>
              {running ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCcw className="mr-2 h-4 w-4" />}
              {running ? 'Syncing...' : 'Sync Now'}
            </Button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-4">
        {/* While nothing tracks releases, this figure is every order ever
            delivered — it includes COD NCM has already paid out. A caveat under
            a real-looking number still anchors people to it, so the number is
            withheld rather than qualified. `delivered` is what the data can
            honestly support: a count, not a claim about what is owed. */}
        {releaseFeedActive ? (
          <StatCard
            title="COD pending release"
            value={formatCurrency(
              codFromNcm ? (summary?.cod_release?.pending ?? 0) : codPending.payable_amount,
            )}
            icon={<Clock className="h-4 w-4 text-amber-500" />}
            subtitle={codFromNcm ? "NCM's outstanding COD, net of returns and charges" : `${codPending.orders} order(s) delivered, not paid out`}
          />
        ) : (
          <StatCard
            title="COD delivered"
            value={`${codPending.orders} order(s)`}
            icon={<Clock className="h-4 w-4 text-amber-500" />}
            subtitle="Amount owed unavailable — releases untracked"
          />
        )}
        {releaseFeedActive ? (
          <StatCard
            title="Released by NCM"
            value={formatCurrency(released.payable_amount)}
            icon={<Wallet className="h-4 w-4 text-emerald-500" />}
            subtitle={`${released.orders} order(s)`}
          />
        ) : (
          <StatCard
            title="Released by NCM"
            value="—"
            icon={<Wallet className="h-4 w-4 text-emerald-500" />}
            subtitle="No release data source connected"
          />
        )}
        <StatCard
          title="In transit"
          value={formatCurrency(inTransit.cod_amount)}
          icon={<Truck className="h-4 w-4 text-blue-500" />}
          subtitle={`${inTransit.orders} order(s) not yet delivered`}
        />
        <StatCard
          title="Cancelled"
          value={formatCurrency(summary?.called_off?.cod_amount ?? 0)}
          icon={<Ban className="h-4 w-4 text-gray-500" />}
          subtitle={`${summary?.called_off?.orders ?? 0} order(s) cancelled. Returned: ${summary?.returned?.orders ?? 0}, not in this figure`}
        />
        <StatCard
          title="Unreconciled gap"
          // Reconciliation runs over released orders. With none, a zero here
          // would read as "nothing wrong" when in fact nothing was checked.
          value={releaseFeedActive ? formatCurrency(gapRows.reduce((s, r) => s + Math.abs(r.gap), 0)) : '—'}
          icon={<AlertTriangle className="h-4 w-4 text-red-500" />}
          subtitle={
            releaseFeedActive
              ? `${gapRows.length} settlement date(s)`
              : 'Nothing checked — no releases to reconcile'
          }
        />
      </div>

      {config.webhook_url && (
        <Card className="border-primary/40">
          <CardHeader>
            <CardTitle className="text-base">Delivery status webhook</CardTitle>
            <p className="text-sm text-muted-foreground">
              NCM has no endpoint that lists orders by date, so status and COD updates arrive here
              instead. Give this URL to NCM and they will POST each change as it happens.
            </p>
          </CardHeader>
          <CardContent className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              <code className="min-w-0 flex-1 break-all rounded border bg-muted px-3 py-2 text-xs">
                {config.webhook_url}
              </code>
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  navigator.clipboard?.writeText(config.webhook_url || '');
                  toast.success('Webhook URL copied');
                }}
              >
                Copy
              </Button>
            </div>
            <p className="text-xs text-muted-foreground">
              Treat this like a password: the secret in the path is what proves a callback is really
              for this company. Anyone holding it can post status updates.
            </p>
            <p className="text-xs text-muted-foreground">
              {config.webhook_last_received_at
                ? 'Last callback received ' + formatDate(config.webhook_last_received_at) + '.'
                : 'No callback received yet.'}
            </p>
          </CardContent>
        </Card>
      )}

      {config.has_portal_password && (
        <NcmBalanceLink companyId={companyId} canEdit={canEdit} syncedAt={config.cod_last_attempted_at} />
      )}

      {summary?.release_feed && !summary.release_feed.active && (
        <Card className="border-red-300 bg-red-50/40">
          <CardContent className="flex items-start gap-3 pt-6 text-sm text-red-900">
            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
            <div>
              <p className="font-medium">&ldquo;COD pending release&rdquo; is not a reconciled figure.</p>
              <p className="mt-1">{summary.release_feed.warning}</p>
            </div>
          </CardContent>
        </Card>
      )}

      {summary?.cod_release && !summary.cod_release.blocked && summary.cod_release.threshold > 0 && (
        <Card className={summary.cod_release.reached ? 'border-amber-400 bg-amber-50/40' : undefined}>
          <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6 text-sm">
            <div>
              <p className="font-medium">
                {summary.cod_release.reached
                  ? 'COD release threshold reached'
                  : 'COD below release threshold'}
              </p>
              <p className="text-muted-foreground">
                {formatCurrency(summary.cod_release.pending)} pending of{' '}
                {formatCurrency(summary.cod_release.threshold)}
              </p>
            </div>
            {summary.cod_release.reached && (
              <Badge variant="secondary">Worth requesting a release from NCM</Badge>
            )}
          </CardContent>
        </Card>
      )}

      {unknown.orders > 0 && (
        <Card className="border-amber-300 bg-amber-50/40">
          <CardContent className="flex items-start gap-3 pt-6 text-sm text-amber-900">
            <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
            <p>
              {unknown.orders} order(s) carry an NCM status this system doesn't recognise, so they are
              excluded from the pending and released totals. Their raw status is shown in the table below —
              add the wording to the status map to classify them.
            </p>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div className="space-y-2">
              <Label>From</Label>
              <Input
                type="date"
                value={range.from}
                onChange={(e) => setRange({ ...range, from: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>To</Label>
              <Input
                type="date"
                value={range.to}
                min={range.from || undefined}
                onChange={(e) => setRange({ ...range, to: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Bucket</Label>
              <Select value={bucket} onValueChange={setBucket}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All orders</SelectItem>
                  {Object.entries(BUCKET_LABELS).map(([key, label]) => (
                    <SelectItem key={key} value={key}>
                      {label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
        </CardContent>
      </Card>

      {config.has_portal_password && can('expenses', 'view') && (
        <NcmTransfersInBooks
          companyId={companyId}
          canPull={canEdit}
          canEnter={canEdit && can('daily_cash', 'add') && can('expenses', 'add')}
          canRemove={canEdit && can('daily_cash', 'delete') && can('expenses', 'delete')}
          onChanged={load}
        />
      )}

      {/* What NCM has actually paid, batch by batch — read from the portal's
          COD Transfers report. The reconciliation card below compares these
          against our own cashouts; this one is the raw record. */}
      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <CardTitle className="flex items-center gap-2 text-base">
              <Receipt className="h-4 w-4" /> COD settlements from NCM
            </CardTitle>
            <p className="mt-1 text-xs text-muted-foreground">
              {transferTotals.transfers} settlement{transferTotals.transfers === 1 ? '' : 's'} ·{' '}
              {formatCurrency(transferTotals.amount)} over {transferTotals.orders} order
              {transferTotals.orders === 1 ? '' : 's'} in this range
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {/* Its own range, separate from the order range above, and empty by
                default so every settlement held is shown. */}
            <Input
              type="date"
              value={transferRange.from}
              max={transferRange.to || undefined}
              onChange={(e) => setTransferRange({ ...transferRange, from: e.target.value })}
              className="w-[150px]"
              aria-label="Settlements from"
            />
            <span className="text-xs text-muted-foreground">to</span>
            <Input
              type="date"
              value={transferRange.to}
              min={transferRange.from || undefined}
              onChange={(e) => setTransferRange({ ...transferRange, to: e.target.value })}
              className="w-[150px]"
              aria-label="Settlements to"
            />
            {(transferRange.from || transferRange.to) && (
              <Button
                variant="ghost"
                size="sm"
                title="Show every settlement"
                onClick={() => setTransferRange({ from: '', to: '' })}
              >
                Clear
              </Button>
            )}
            {transfers.length > 0 && (
              <Button variant="outline" size="sm" onClick={() => downloadExcel()}>
                <FileSpreadsheet className="mr-1 h-4 w-4" /> Excel
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent>
          {/* Why the last attempt failed, if it did. Kept on the config rather
              than only in a toast, so an hourly run that has been failing for
              weeks is visible on the screen where somebody is wondering why
              there is nothing here. */}
          {config?.cod_last_error && (
            <div className="mb-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm">
              <p className="font-medium text-red-900">
                The last attempt to fetch COD settlements failed
              </p>
              <p className="mt-1 text-xs text-red-800">{config.cod_last_error}</p>
              {config.cod_last_attempted_at && (
                <p className="mt-1 text-[11px] text-red-700">
                  Last tried {formatDate(config.cod_last_attempted_at)}
                </p>
              )}
            </div>
          )}

          {transfers.length === 0 ? (
            <div className="space-y-1 py-8 text-center">
              {/* Two different emptinesses, and conflating them is what made a
                  working sync look like a broken one. */}
              {transfersEverCount && transfersEverCount > 0 ? (
                <>
                  <p className="text-sm text-muted-foreground">
                    No settlements in the dates above — but {transfersEverCount}{' '}
                    {transfersEverCount === 1 ? 'is' : 'are'} held in total.
                  </p>
                  <Button
                    variant="outline"
                    size="sm"
                    className="mt-2"
                    onClick={() => setTransferRange({ from: '', to: '' })}
                  >
                    Show all {transfersEverCount}
                  </Button>
                </>
              ) : (
              <>
              <p className="text-sm text-muted-foreground">
                No COD settlements have been pulled yet.
              </p>
              {config?.has_portal_password === false ? (
                <p className="text-xs text-amber-700">
                  No NCM portal password is saved, so there is no way to read the COD Transfers
                  report. Add the portal email and password above, then press Run Sync.
                </p>
              ) : (
                <p className="text-xs text-muted-foreground">
                  These come from the portal&rsquo;s COD Transfers report. Press Run Sync to fetch
                  them now; the hourly sync keeps them current.
                </p>
              )}
              </>
              )}
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b text-left text-xs uppercase text-muted-foreground">
                    <th className="px-2 py-2">COD ID</th>
                    <th className="px-2 py-2">Transfer date</th>
                    <th className="px-2 py-2 text-right">Orders</th>
                    <th className="px-2 py-2 text-right">Amount</th>
                    <th className="px-2 py-2">Statement</th>
                    <th className="px-2 py-2 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {transfers.map((t) => (
                    <tr key={t.id} className="border-b last:border-0 hover:bg-muted/30">
                      <td className="px-2 py-2 font-mono text-xs">{t.cod_id}</td>
                      <td className="px-2 py-2 whitespace-nowrap">
                        {t.transfer_date ? formatDate(t.transfer_date) : '—'}
                      </td>
                      <td className="px-2 py-2 text-right tabular-nums">{t.orders_count}</td>
                      <td className="px-2 py-2 text-right font-medium tabular-nums">
                        {formatCurrency(Number(t.amount))}
                      </td>
                      <td className="px-2 py-2">
                        {t.details_synced_at ? (
                          <Badge variant="outline" className="border-emerald-200 bg-emerald-100 text-emerald-800">
                            pulled
                          </Badge>
                        ) : (
                          <Badge variant="outline" title="Arrives with a later sync — they are fetched a batch at a time">
                            pending
                          </Badge>
                        )}
                      </td>
                      <td className="px-2 py-2">
                        <div className="flex items-center justify-end gap-1">
                          <Button
                            variant="ghost"
                            size="sm"
                            title="View / print the statement as PDF"
                            disabled={openingStatement === t.id}
                            onClick={() => openStatement(t)}
                          >
                            <Printer className="h-4 w-4" />
                          </Button>
                          <Button
                            variant="ghost"
                            size="sm"
                            title="Download this statement as Excel"
                            onClick={() => downloadExcel(t.id)}
                          >
                            <FileSpreadsheet className="h-4 w-4" />
                          </Button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Wallet className="h-4 w-4" /> COD reconciliation by settlement date
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 animate-pulse rounded bg-muted" />
              ))}
            </div>
          ) : reconciliation.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              Nothing released by NCM in this range yet
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Orders</th>
                    <th className="px-3 py-2 text-right font-semibold text-muted-foreground">NCM released</th>
                    <th className="px-3 py-2 text-right font-semibold text-muted-foreground">COD cashouts</th>
                    <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Gap</th>
                    <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {reconciliation.map((r) => (
                    <tr key={r.date} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="px-3 py-3 font-medium">{formatDate(r.date)}</td>
                      <td className="px-3 py-3 text-right tabular-nums">{r.ncm_orders}</td>
                      <td className="px-3 py-3 text-right tabular-nums">{formatCurrency(r.ncm_released)}</td>
                      <td className="px-3 py-3 text-right tabular-nums">
                        {formatCurrency(r.cashout_total)}
                        <span className="ml-1 text-xs text-muted-foreground">({r.cashout_count})</span>
                      </td>
                      <td
                        className={`px-3 py-3 text-right font-semibold tabular-nums ${
                          Math.abs(r.gap) < 0.01 ? 'text-muted-foreground' : 'text-red-600'
                        }`}
                      >
                        {formatCurrency(r.gap)}
                      </td>
                      <td className="px-3 py-3">
                        {r.status === 'matched' ? (
                          <Badge variant="default">
                            <CheckCircle2 className="mr-1 h-3 w-3" /> Matched
                          </Badge>
                        ) : r.status === 'no_cashout' ? (
                          <Badge variant="secondary">No cashout recorded</Badge>
                        ) : (
                          <Badge variant="destructive">Mismatched</Badge>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Truck className="h-4 w-4" /> Orders
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 animate-pulse rounded bg-muted" />
              ))}
            </div>
          ) : orders.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No NCM orders pulled for this range
            </p>
          ) : (
            <>
              <div className="hidden overflow-x-auto sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Order</th>
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Customer</th>
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Destination</th>
                      <th className="px-3 py-2 text-right font-semibold text-muted-foreground">COD</th>
                      <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Charges</th>
                      <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Payable</th>
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">NCM status</th>
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Bucket</th>
                      <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Reconciled</th>
                    </tr>
                  </thead>
                  <tbody>
                    {orders.map((o) => (
                      <tr key={o.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="px-3 py-3">
                          <div className="font-medium">{o.ncm_order_id}</div>
                          {o.vendor_order_ref && (
                            <div className="text-xs text-muted-foreground">{o.vendor_order_ref}</div>
                          )}
                        </td>
                        <td className="px-3 py-3">
                          <div>{o.customer_name ?? '—'}</div>
                          {o.customer_phone && (
                            <div className="text-xs text-muted-foreground">{o.customer_phone}</div>
                          )}
                        </td>
                        <td className="px-3 py-3 text-muted-foreground">{o.destination_branch ?? '—'}</td>
                        <td className="px-3 py-3 text-right tabular-nums">
                          {formatCurrency(Number(o.cod_amount))}
                        </td>
                        <td className="px-3 py-3 text-right tabular-nums text-red-600">
                          {formatCurrency(Number(o.delivery_charge))}
                        </td>
                        <td className="px-3 py-3 text-right font-semibold tabular-nums">
                          {formatCurrency(Number(o.payable_amount))}
                        </td>
                        <td className="px-3 py-3 text-muted-foreground">{o.ncm_status ?? '—'}</td>
                        <td className="px-3 py-3">
                          <Badge variant={o.payment_bucket === 'released' ? 'default' : 'secondary'}>
                            {BUCKET_LABELS[o.payment_bucket] ?? o.payment_bucket}
                          </Badge>
                        </td>
                        <td className="px-3 py-3 text-xs text-muted-foreground">
                          {MATCH_LABELS[o.match_status] ?? o.match_status}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              <div className="space-y-3 sm:hidden">
                {orders.map((o) => (
                  <div key={o.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{o.ncm_order_id}</p>
                        <p className="text-xs text-muted-foreground">
                          {o.customer_name ?? '—'} · {o.destination_branch ?? '—'}
                        </p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">
                        {formatCurrency(Number(o.payable_amount))}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>COD: {formatCurrency(Number(o.cod_amount))}</span>
                      <span className="text-red-600">
                        Charges: {formatCurrency(Number(o.delivery_charge))}
                      </span>
                      <Badge variant={o.payment_bucket === 'released' ? 'default' : 'secondary'}>
                        {BUCKET_LABELS[o.payment_bucket] ?? o.payment_bucket}
                      </Badge>
                      <span>{o.ncm_status ?? '—'}</span>
                    </div>
                  </div>
                ))}
              </div>
            </>
          )}
        </CardContent>
      </Card>

      {canEdit && (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-base">
              <Save className="h-4 w-4" /> NCM API settings
            </CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSaveConfig} className="space-y-4">
              <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div className="space-y-2">
                  <Label>Environment</Label>
                  <Select
                    value={config.environment || 'production'}
                    onValueChange={(v) =>
                      setConfig({ ...config, environment: v as 'demo' | 'production', base_url: '' })
                    }
                  >
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="demo">Demo (test data)</SelectItem>
                      <SelectItem value="production">Production (live)</SelectItem>
                    </SelectContent>
                  </Select>
                  <p className="text-xs text-muted-foreground">
                    Switching this resets the base URL to NCM's host for that environment.
                  </p>
                </div>
                <div className="space-y-2">
                  <Label>Vendor email (optional)</Label>
                  <Input
                    type="email"
                    value={config.vendor_email ?? ''}
                    onChange={(e) => setConfig({ ...config, vendor_email: e.target.value })}
                    placeholder="vendor@example.com"
                  />
                </div>
              </div>

              <div className="space-y-2">
                <Label>API token {config.has_token && <Badge variant="secondary">saved</Badge>}</Label>
                <Input
                  type="password"
                  autoComplete="new-password"
                  value={config.api_token ?? ''}
                  onChange={(e) => setConfig({ ...config, api_token: e.target.value })}
                  placeholder={config.has_token ? 'Leave blank to keep the saved token' : 'Paste the NCM API token'}
                />
                <p className="text-xs text-muted-foreground">
                  Stored encrypted and never sent back to the browser.
                </p>
              </div>

              <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div className="space-y-2">
                  <Label>Base URL</Label>
                  <Input
                    value={config.base_url ?? ''}
                    onChange={(e) => setConfig({ ...config, base_url: e.target.value })}
                    placeholder={config.effective_base_url || 'https://portal.nepalcanmove.com'}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Orders path</Label>
                  <Input
                    value={config.orders_path ?? ''}
                    onChange={(e) => setConfig({ ...config, orders_path: e.target.value })}
                    placeholder={config.effective_paths?.orders || '/api/v1/order'}
                  />
                </div>
                <div className="col-span-2 rounded-md border border-primary/40 p-3">
                  <p className="text-sm font-medium">Vendor portal login (for order history)</p>
                  <p className="mt-1 text-xs text-muted-foreground">
                    NCM&rsquo;s API has no endpoint that lists orders, so past orders can only be read
                    from the vendor portal. Without these, Sync can only refresh orders already held.
                  </p>
                  <div className="mt-3 grid grid-cols-2 gap-3">
                    <div className="space-y-2">
                      <Label htmlFor="portal_email">Portal email</Label>
                      <Input
                        id="portal_email"
                        value={config.portal_email ?? ''}
                        onChange={(e) => setConfig({ ...config, portal_email: e.target.value })}
                        placeholder="the login you use at portal.nepalcanmove.com"
                      />
                    </div>
                    <div className="space-y-2">
                      <Label htmlFor="portal_password">Portal password</Label>
                      <Input
                        id="portal_password"
                        type="password"
                        value={config.portal_password ?? ''}
                        onChange={(e) => setConfig({ ...config, portal_password: e.target.value })}
                        placeholder={config.has_portal_password ? 'Saved — leave blank to keep' : ''}
                      />
                    </div>
                  </div>
                  {config.has_portal_password && (
                    <p className="mt-2 text-xs text-muted-foreground">
                      Stored encrypted and never shown again. Type a new one only to change it.
                    </p>
                  )}
                </div>

                <div className="col-span-2 space-y-2">
                  <Label htmlFor="cod_release_threshold">COD release threshold</Label>
                  <Input
                    id="cod_release_threshold"
                    type="number"
                    min="0"
                    step="1000"
                    value={String(config.cod_release_threshold ?? '')}
                    onChange={(e) =>
                      setConfig({ ...config, cod_release_threshold: e.target.value })
                    }
                    placeholder="500000"
                  />
                  <p className="text-xs text-muted-foreground">
                    Flag when unreleased COD reaches this much. Not evaluated while releases are
                    untracked — see the banner above.
                  </p>
                </div>

                <div className="space-y-2">
                  <Label>Orders date params</Label>
                  <div className="flex gap-2">
                    <Input
                      value={config.orders_from_param ?? ''}
                      onChange={(e) => setConfig({ ...config, orders_from_param: e.target.value })}
                      placeholder="from"
                    />
                    <Input
                      value={config.orders_to_param ?? ''}
                      onChange={(e) => setConfig({ ...config, orders_to_param: e.target.value })}
                      placeholder="to"
                    />
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Query names NCM expects for the date range. If a sync fails with HTTP 400, the
                    error now quotes NCM's own reason — set these to the names it asks for.
                  </p>
                </div>
                <div className="space-y-2">
                  <Label>Order detail path</Label>
                  <Input
                    value={config.order_detail_path ?? ''}
                    onChange={(e) => setConfig({ ...config, order_detail_path: e.target.value })}
                    placeholder={config.effective_paths?.order_detail || '/api/v1/order/get'}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Branch list path (used by Test Connection)</Label>
                  <Input
                    value={config.branches_path ?? ''}
                    onChange={(e) => setConfig({ ...config, branches_path: e.target.value })}
                    placeholder={config.effective_paths?.branches || '/api/v1/branchlist'}
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div className="space-y-2">
                  <Label>Scheduled sync</Label>
                  <Select
                    value={config.sync_enabled ? 'on' : 'off'}
                    onValueChange={(v) => setConfig({ ...config, sync_enabled: v === 'on' })}
                  >
                    <SelectTrigger>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="on">Enabled</SelectItem>
                      <SelectItem value="off">Disabled (manual only)</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label>Last sync</Label>
                  <p className="pt-2 text-sm text-muted-foreground">
                    {config.last_sync_at ? formatDate(config.last_sync_at) : 'Never'}
                  </p>
                </div>
              </div>

              <div className="flex justify-end">
                <Button type="submit" disabled={saving}>
                  {saving ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}
                  {saving ? 'Saving...' : 'Save settings'}
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Sync history</CardTitle>
        </CardHeader>
        <CardContent>
          {logs.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No syncs run yet</p>
          ) : (
            <div className="space-y-2">
              {logs.slice(0, 10).map((log) => (
                <div
                  key={log.id}
                  className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3 text-sm"
                >
                  <div className="min-w-0">
                    <p className="font-medium">
                      {log.from_date || log.to_date ? (
                        <>
                          {log.from_date ? formatDate(log.from_date) : '—'} →{' '}
                          {log.to_date ? formatDate(log.to_date) : '—'}
                        </>
                      ) : (
                        // A per-id refresh has no date range. Rendering it as
                        // "— → —" made a successful no-op look like a broken
                        // pull, which is how it read next to the old failures.
                        'Refresh of open orders'
                      )}
                      <span className="ml-2 text-xs text-muted-foreground">{log.sync_type}</span>
                    </p>
                    <p className="text-xs text-muted-foreground">
                      {log.error_message
                        ? log.error_message
                        : log.from_date || log.to_date
                          ? `${log.fetched_count} fetched · ${log.created_count} new · ${log.updated_count} updated · ${log.matched_count} matched`
                          : log.fetched_count === 0
                            ? 'Nothing open to refresh — new orders arrive via the webhook'
                            : `${log.fetched_count} checked · ${log.updated_count} updated`}
                    </p>
                  </div>
                  <Badge variant={log.status === 'completed' ? 'default' : log.status === 'failed' ? 'destructive' : 'secondary'}>
                    {log.status}
                  </Badge>
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
      {printing && (
        <NcmCodTransferPrint
          transfer={printing}
          companyName={printCompany}
          lineTotals={printTotals}
          onClose={() => {
            setPrinting(null);
            setPrintTotals(null);
          }}
        />
      )}
    </div>
  );
}
