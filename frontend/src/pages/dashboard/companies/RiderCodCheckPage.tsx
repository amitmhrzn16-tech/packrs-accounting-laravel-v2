import { Fragment, useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Banknote, ChevronDown, ChevronRight, HandCoins, Loader2, RefreshCcw, TrendingDown, Users } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import {
  type GroupSum,
  type OtherRider,
  type RiderSettlement,
  type TakenBack,
  groupsWithParcels,
  needsRecheck,
  sortForChecking,
  statusCounts,
  statusLabel,
  statusTone,
  submittedText,
} from '@/lib/riderCod';
import LoweredNote from '@/components/LoweredNote';
import RiderCodMonth from '@/components/RiderCodMonth';

interface Totals {
  riders: number;
  delivered_count: number;
  delivered_cod: number;
  handed_total: number;
  difference: number;
  short: number;
  not_handed_in: number;
  unknown_rider: number;
  riders_without_row?: number;
  submitted?: number;
  parcels_total?: number;
  lowered?: number;
  groups?: Record<string, GroupSum>;
}

interface StaffChoice {
  id: string;
  name: string;
  is_rider: boolean;
}

interface Parcel {
  id: string;
  package_number: string;
  vendor_name: string | null;
  customer_name: string | null;
  customer_phone: string | null;
  customer_address: string | null;
  package_type: string | null;
  branch: string | null;
  status: string | null;
  cod_amount: number | string;
  is_delivered: boolean;
  created_date: string | null;
  delivery_date: string | null;
  previous_rider_name: string | null;
  cod_group: string | null;
  group_label?: string;
  taken_back_on: string | null;
}

const DAY_GROUPS = ['cancelled', 'online_pay', 'online_pay_vendor'];
const OPEN_GROUPS = ['ready_to_deliver', 'postponed', 'call_not_received', 'location_change'];
const GROUP_LABELS: Record<string, string> = {
  cash: 'Delivered',
  cancelled: 'Cancelled',
  online_pay: 'Online Pay',
  online_pay_vendor: 'Online Pay (Vendor)',
  ready_to_deliver: 'Ready to Deliver',
  postponed: 'Postponed',
  call_not_received: 'Call Not Received',
  location_change: 'Location Change',
};

/** One line per group with parcels in it: "Postponed 2 · Rs 1,500". */
function GroupLines({ groups, order }: { groups?: Record<string, GroupSum>; order: string[] }) {
  const shown = groupsWithParcels(groups, order);
  if (shown.length === 0) return <span className="text-muted-foreground">—</span>;
  return (
    <div className="space-y-0.5 text-xs">
      {shown.map((g) => (
        <div key={g} className="whitespace-nowrap">
          {GROUP_LABELS[g] ?? g} {groups![g].count} · {amount(groups![g].amount)}
        </div>
      ))}
    </div>
  );
}

function TakenBackNote({ items }: { items?: TakenBack[] }) {
  if (!items || items.length === 0) return null;
  return (
    <div className="mt-1 text-xs text-amber-700">
      Delivered, then moved back: {items.map((t) => `${t.package_number} (${t.status ?? '—'}, ${amount(t.cod_amount)})`).join(', ')}
    </div>
  );
}

function day(value?: string | null) {
  return value ? String(value).slice(0, 10) : '—';
}

function today(): string {
  return new Date().toLocaleDateString('en-CA');
}

function amount(value?: number | string | null) {
  if (value === null || value === undefined || value === '') return '—';
  return formatCurrency(Number(value));
}

/**
 * Each rider's day: the parcels the DMS shows them delivering, the COD on
 * those parcels, and the cash and Fonepay they handed in from their daily
 * collection, with the difference.
 *
 * Read from what the hourly rider sync stored, so opening the page never logs
 * in to the DMS. "Fetch from DMS" does, for the chosen day only.
 */
export default function RiderCodCheckPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, canApproveAdvancesHere, loading: featuresLoading } = useCompanyFeatures(companyId!);
  const isAdmin = canApproveAdvancesHere();
  const canEdit = can('rider_cod_check', 'edit');

  const [date, setDate] = useState(today());
  const [view, setView] = useState<'day' | 'month'>('day');
  const [rows, setRows] = useState<RiderSettlement[]>([]);
  const [totals, setTotals] = useState<Totals | null>(null);
  const [matchFrom, setMatchFrom] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [fetching, setFetching] = useState(false);
  const [onlyProblems, setOnlyProblems] = useState(false);
  const [open, setOpen] = useState<string | null>(null);
  const [parcels, setParcels] = useState<Record<string, Parcel[] | 'loading'>>({});
  const [withoutRow, setWithoutRow] = useState<Array<{ staff_id: string; name: string }>>([]);
  const [others, setOthers] = useState<OtherRider[]>([]);
  const [staffChoices, setStaffChoices] = useState<StaffChoice[]>([]);
  const [linking, setLinking] = useState<string | null>(null);

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading, date]);

  async function loadData() {
    try {
      setIsLoading(true);
      setOpen(null);
      setParcels({});
      const res = await api.get(`/companies/${companyId}/dms-sync/rider-settlements`, {
        params: { from: date, to: date },
      });
      setRows(res.data?.data ?? []);
      setTotals(res.data?.totals ?? null);
      setMatchFrom(res.data?.match_from ?? null);
      setWithoutRow(res.data?.riders_without_row ?? []);
      setOthers(res.data?.others ?? []);
      setStaffChoices(res.data?.staff_choices ?? []);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not load the rider COD check');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleMatch(on: boolean) {
    try {
      const res = await api.put(`/companies/${companyId}/dms-sync/collection-match`, { on });
      setMatchFrom(res.data?.match_from ?? null);
      toast.success(on ? 'On. Riders’ collections have to match from today.' : 'Off.');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not change this');
    }
  }

  async function handleFetch() {
    try {
      setFetching(true);
      const res = await api.post(`/companies/${companyId}/dms-sync/riders/run`, { from: date, to: date });
      // Reading every rider's parcels takes the DMS a few minutes, so the
      // server does it in the background and this only says it has started.
      toast.success(res.data?.message || 'Asked the DMS for this day. Refresh in a few minutes.', {
        duration: 10_000,
      });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'The DMS fetch failed', { duration: 12_000 });
    } finally {
      setFetching(false);
    }
  }

  async function toggle(row: RiderSettlement) {
    if (open === row.id) {
      setOpen(null);
      return;
    }
    setOpen(row.id);
    if (parcels[row.id]) return;

    setParcels((p) => ({ ...p, [row.id]: 'loading' }));
    try {
      const res = await api.get(`/companies/${companyId}/dms-sync/rider-assignments`, {
        // By person where the name is matched, so a rider the DMS spells two
        // ways shows every parcel.
        params: row.staff_id
          ? { date, staff_id: row.staff_id, per_page: 200 }
          : { date, rider_key: row.rider_key, per_page: 200 },
      });
      setParcels((p) => ({ ...p, [row.id]: res.data?.data ?? [] }));
    } catch (err: any) {
      setParcels((p) => ({ ...p, [row.id]: [] }));
      toast.error(err?.response?.data?.message || 'Could not load the parcels');
    }
  }

  async function link(row: RiderSettlement, staffId: string | null) {
    try {
      setLinking(row.id);
      const res = await api.post(`/companies/${companyId}/dms-sync/rider-links`, {
        rider_name: row.rider_name,
        staff_id: staffId,
      });
      const days = res.data?.days_rebuilt ?? 0;
      toast.success(
        staffId
          ? `Linked ${row.rider_name}. ${days} day(s) worked out again.`
          : `Unlinked ${row.rider_name}. ${days} day(s) worked out again.`
      );
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save the link');
    } finally {
      setLinking(null);
    }
  }

  const shown = useMemo(() => {
    const sorted = sortForChecking(rows);
    return onlyProblems ? sorted.filter((r) => r.status !== 'matched' || needsRecheck(r)) : sorted;
  }, [rows, onlyProblems]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold">Rider COD check</h1>
          <p className="text-sm text-muted-foreground">
            Parcels each rider delivered, from the DMS, against the cash and Fonepay they handed in.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant={view === 'day' ? 'default' : 'outline'} onClick={() => setView('day')}>Day</Button>
          <Button variant={view === 'month' ? 'default' : 'outline'} onClick={() => setView('month')}>Month</Button>
        {view === 'day' && canEdit && (
          <Button variant="outline" onClick={handleFetch} disabled={fetching}>
            {fetching ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCcw className="mr-2 h-4 w-4" />}
            {fetching ? 'Asking…' : 'Fetch from DMS'}
          </Button>
        )}
        </div>
      </div>

      {view === 'month' && (
        <RiderCodMonth
          companyId={companyId!}
          canEdit={canEdit}
          onDay={(d) => {
            setDate(d);
            setView('day');
          }}
        />
      )}

      {view === 'day' && (
      <>
      <Card>
        <CardContent className="flex flex-wrap items-end gap-4 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Day</Label>
            <Input type="date" value={date} onChange={(e) => setDate(e.target.value)} className="w-40" />
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={onlyProblems}
              onChange={(e) => setOnlyProblems(e.target.checked)}
            />
            Only riders that don’t match
          </label>
          <label className="flex max-w-md items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-1"
              checked={matchFrom !== null}
              disabled={!isAdmin || !canEdit}
              onChange={(e) => handleMatch(e.target.checked)}
            />
            <span>
              Riders’ collections have to match the DMS
              <span className="block text-xs text-muted-foreground">
                {matchFrom
                  ? `On for collections from ${matchFrom}. A different amount needs a reason and an admin.`
                  : 'Off. Riders can hand in any amount.'}
              </span>
            </span>
          </label>
        </CardContent>
      </Card>

      <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
        <StatCard
          title="Riders"
          value={String(totals?.riders ?? 0)}
          icon={<Users className="h-4 w-4 text-blue-500" />}
        />
        <StatCard
          title={`COD delivered (${totals?.submitted ?? 0} of ${totals?.parcels_total ?? 0} parcels submitted)`}
          value={amount(totals?.delivered_cod ?? 0)}
          icon={<Banknote className="h-4 w-4 text-emerald-500" />}
        />
        <StatCard
          title="Handed in"
          value={amount(totals?.handed_total ?? 0)}
          icon={<HandCoins className="h-4 w-4 text-purple-500" />}
        />
        <StatCard
          title={`Difference (${(totals?.short ?? 0) + (totals?.not_handed_in ?? 0)} short)`}
          value={amount(totals?.difference ?? 0)}
          icon={<TrendingDown className="h-4 w-4 text-red-500" />}
        />
      </div>

      {groupsWithParcels(totals?.groups, [...DAY_GROUPS, ...OPEN_GROUPS]).length > 0 && (
        <Card>
          <CardContent className="grid gap-4 pt-6 text-sm md:grid-cols-2">
            <div>
              <p className="font-medium">Not counted as cash on {date}</p>
              <GroupLines groups={totals?.groups} order={DAY_GROUPS} />
            </div>
            <div>
              <p className="font-medium">Put in these statuses on {date}, still in them</p>
              <GroupLines groups={totals?.groups} order={OPEN_GROUPS} />
              <p className="mt-1 text-xs text-muted-foreground">
                Each parcel shows on the day the DMS last changed it, until somebody changes its
                status again. The DMS keeps no record of what was pending on a past day once the
                status has moved on.
              </p>
            </div>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Riders on {date}</CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="flex justify-center py-10">
              <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
            </div>
          ) : shown.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              {rows.length > 0
                ? 'Every rider matches for this day.'
                : canEdit
                  ? 'Nothing has been read from the DMS for this day yet. Press “Fetch from DMS”.'
                  : 'Nothing has been read from the DMS for this day yet.'}
            </p>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40">
                    <th className="w-8 px-2 py-2" />
                    <th className="px-3 py-2 text-left font-semibold">Rider</th>
                    <th className="px-3 py-2 text-left font-semibold">Parcels submitted</th>
                    <th className="px-3 py-2 text-right font-semibold">Delivered</th>
                    <th className="px-3 py-2 text-right font-semibold">COD delivered</th>
                    <th className="px-3 py-2 text-right font-semibold">Cash</th>
                    <th className="px-3 py-2 text-right font-semibold">Fonepay</th>
                    <th className="px-3 py-2 text-right font-semibold">Difference</th>
                    <th className="px-3 py-2 text-left font-semibold">Status</th>
                    <th className="px-3 py-2 text-left font-semibold">Not cash</th>
                    <th className="px-3 py-2 text-left font-semibold">Still out</th>
                  </tr>
                </thead>
                <tbody>
                  {shown.map((r) => {
                    const list = parcels[r.id];
                    return (
                      <Fragment key={r.id}>
                        <tr className="cursor-pointer border-b hover:bg-muted/30" onClick={() => toggle(r)}>
                          <td className="px-2 py-2 text-muted-foreground">
                            {open === r.id ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
                          </td>
                          <td className="px-3 py-2">
                            <div className="font-medium">{r.rider_name}</div>
                            {r.staff_id && r.staff_name && r.staff_name.toLowerCase() !== r.rider_name.toLowerCase() && (
                              <div className="text-xs text-muted-foreground">
                                Staff: {r.staff_name}
                                {r.linked ? ' (linked by hand)' : ''}
                              </div>
                            )}
                            {canEdit && r.linked && (
                              <button
                                type="button"
                                className="tap-text text-xs text-blue-600 underline"
                                disabled={linking === r.id}
                                onClick={(e) => {
                                  e.stopPropagation();
                                  link(r, null);
                                }}
                              >
                                Unlink
                              </button>
                            )}
                            {canEdit && !r.staff_id && (
                              <select
                                className="mt-1 w-full max-w-56 rounded border bg-background px-1 py-0.5 text-xs"
                                value=""
                                disabled={linking === r.id}
                                onClick={(e) => e.stopPropagation()}
                                onChange={(e) => {
                                  if (e.target.value) link(r, e.target.value);
                                }}
                              >
                                <option value="">{linking === r.id ? 'Saving…' : 'Link to staff…'}</option>
                                {(r.candidates ?? []).length > 0 && (
                                  <optgroup label="Same name">
                                    {(r.candidates ?? []).map((c) => (
                                      <option key={`c-${c.id}`} value={c.id}>
                                        {c.name}
                                      </option>
                                    ))}
                                  </optgroup>
                                )}
                                <optgroup label="Riders">
                                  {staffChoices.filter((s) => s.is_rider).map((s) => (
                                    <option key={s.id} value={s.id}>
                                      {s.name}
                                    </option>
                                  ))}
                                </optgroup>
                                <optgroup label="Other staff">
                                  {staffChoices.filter((s) => !s.is_rider).map((s) => (
                                    <option key={s.id} value={s.id}>
                                      {s.name}
                                    </option>
                                  ))}
                                </optgroup>
                              </select>
                            )}
                          </td>
                          <td className="px-3 py-2">
                            <div
                              className={`whitespace-nowrap ${
                                r.submitted && r.submitted.total !== r.parcels_total ? 'font-medium text-amber-700' : ''
                              }`}
                            >
                              {submittedText(r.submitted?.total, r.parcels_total ?? 0)}
                            </div>
                            <div className="text-xs text-muted-foreground">{statusCounts(r.by_status)}</div>
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">{r.delivered_count}</td>
                          <td className="px-3 py-2 text-right tabular-nums">{amount(r.delivered_cod)}</td>
                          <td className="px-3 py-2 text-right tabular-nums">{amount(r.handed_cash)}</td>
                          <td className="px-3 py-2 text-right tabular-nums">{amount(r.handed_fonepay)}</td>
                          <td
                            className={`px-3 py-2 text-right tabular-nums font-medium ${
                              Number(r.difference) < 0 ? 'text-red-600' : ''
                            }`}
                          >
                            {amount(r.difference)}
                          </td>
                          <td className="px-3 py-2">
                            <Badge variant={statusTone(r.status)}>{statusLabel(r.status)}</Badge>
                            <LoweredNote row={r} />
                          </td>
                          <td className="px-3 py-2">
                            <GroupLines groups={r.groups} order={DAY_GROUPS} />
                            <TakenBackNote items={r.taken_back} />
                          </td>
                          <td className="px-3 py-2">
                            <GroupLines groups={r.groups} order={OPEN_GROUPS} />
                          </td>
                        </tr>
                        {open === r.id && (
                          <tr className="border-b bg-muted/20">
                            <td />
                            <td colSpan={10} className="px-3 py-3">
                              {list === 'loading' || list === undefined ? (
                                <Loader2 className="h-4 w-4 animate-spin text-muted-foreground" />
                              ) : list.length === 0 ? (
                                <p className="text-xs text-muted-foreground">No parcels stored for this rider on this day.</p>
                              ) : (
                                <div className="overflow-x-auto">
                                  <table className="w-full text-xs">
                                    <thead>
                                      <tr className="text-muted-foreground">
                                        <th className="py-1 pr-3 text-left font-medium">Package</th>
                                        <th className="py-1 pr-3 text-left font-medium">Vendor</th>
                                        <th className="py-1 pr-3 text-left font-medium">Customer</th>
                                        <th className="py-1 pr-3 text-left font-medium">Phone</th>
                                        <th className="py-1 pr-3 text-left font-medium">Address</th>
                                        <th className="py-1 pr-3 text-left font-medium">Type</th>
                                        <th className="py-1 pr-3 text-left font-medium">Status</th>
                                        <th className="py-1 pr-3 text-left font-medium">Created</th>
                                        <th className="py-1 pr-3 text-left font-medium">Delivered</th>
                                        <th className="py-1 text-right font-medium">COD</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      {list.map((p) => (
                                        <tr key={p.id} className={`align-top ${p.is_delivered ? '' : 'text-muted-foreground'}`}>
                                          <td className="py-1 pr-3 font-mono whitespace-nowrap">
                                            {p.package_number}
                                            {p.previous_rider_name ? ` (was ${p.previous_rider_name})` : ''}
                                          </td>
                                          <td className="py-1 pr-3">{p.vendor_name || '—'}</td>
                                          <td className="py-1 pr-3">{p.customer_name || '—'}</td>
                                          <td className="py-1 pr-3 whitespace-nowrap">
                                            {p.customer_phone ? <a href={`tel:${p.customer_phone}`} className="underline">{p.customer_phone}</a> : '—'}
                                          </td>
                                          <td className="max-w-64 py-1 pr-3">{p.customer_address || '—'}</td>
                                          <td className="py-1 pr-3 whitespace-nowrap">{p.package_type || '—'}</td>
                                          <td className="py-1 pr-3 whitespace-nowrap">
                                            {p.status || '—'}
                                            {p.cod_group && p.cod_group !== 'cash' && (
                                              <Badge variant="outline" className="ml-1">
                                                {OPEN_GROUPS.includes(p.cod_group) ? 'Still out' : 'Not cash'}
                                              </Badge>
                                            )}
                                            {p.taken_back_on && (
                                              <span className="ml-1 text-amber-700">delivered {day(p.taken_back_on)}, moved back</span>
                                            )}
                                          </td>
                                          <td className="py-1 pr-3 whitespace-nowrap">{day(p.created_date)}</td>
                                          <td className="py-1 pr-3 whitespace-nowrap">{day(p.delivery_date)}</td>
                                          <td className="py-1 text-right tabular-nums">{amount(p.cod_amount)}</td>
                                        </tr>
                                      ))}
                                    </tbody>
                                  </table>
                                  {list.some((p) => !p.customer_name && !p.customer_phone) && (
                                    <p className="mt-1 text-xs text-muted-foreground">
                                      Customer details show once the day is read from the DMS again (Fetch from DMS).
                                    </p>
                                  )}
                                </div>
                              )}
                            </td>
                          </tr>
                        )}
                      </Fragment>
                    );
                  })}
                </tbody>
              </table>
              <p className="px-3 py-2 text-xs text-muted-foreground">
                “Submitted” is the number of parcels the rider entered, out of the parcels the DMS has as
                Delivered, Online Pay, Online Pay (Vendor), Cancelled or paid before. Parcels still out
                are not in it. “Check again” means the DMS lowered a parcel’s amount after it was counted
                as the rider’s cash. Delivered parcels count as COD the rider holds, also once the office has verified or
                invoiced them. Cancelled, Online Pay and Online Pay (Vendor) are shown apart and are not
                cash the rider owes. Cash and Fonepay come from the
                rider’s daily collection for the day. “No staff match” means the DMS name fits no
                staff record, or fits more than one: pick the person with “Link to staff”, once, and
                every day for that name follows.
              </p>
            </div>
          )}
          {!isLoading && others.length > 0 && (
            <div className="mt-4 overflow-x-auto rounded-md border">
              <p className="px-3 pt-3 text-sm font-medium">
                {others.length} rider(s) with no cash for {date} but parcels shown apart
              </p>
              <table className="mt-2 w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40">
                    <th className="px-3 py-2 text-left font-semibold">Rider</th>
                    <th className="px-3 py-2 text-left font-semibold">Not cash</th>
                    <th className="px-3 py-2 text-left font-semibold">Still out</th>
                  </tr>
                </thead>
                <tbody>
                  {others.map((o) => (
                    <tr key={o.staff_id ?? o.rider_key} className="border-b align-top">
                      <td className="px-3 py-2">
                        <div className="font-medium">{o.staff_name ?? o.rider_name}</div>
                        {o.staff_name && o.staff_name.toLowerCase() !== o.rider_name.toLowerCase() && (
                          <div className="text-xs text-muted-foreground">DMS: {o.rider_name}</div>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <GroupLines groups={o.groups} order={DAY_GROUPS} />
                        <TakenBackNote items={o.taken_back} />
                      </td>
                      <td className="px-3 py-2">
                        <GroupLines groups={o.groups} order={OPEN_GROUPS} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {!isLoading && withoutRow.length > 0 && (
            <div className="mt-4 rounded-md border border-dashed p-3 text-sm">
              <p className="font-medium">
                {withoutRow.length} active rider(s) with no parcels and nothing handed in on {date}
              </p>
              <p className="mt-1 text-muted-foreground">{withoutRow.map((r) => r.name).join(', ')}</p>
              <p className="mt-1 text-xs text-muted-foreground">
                If one of them did deliver, their DMS name is probably among the “No staff match” rows above.
              </p>
            </div>
          )}
        </CardContent>
      </Card>
      </>
      )}
    </div>
  );
}
