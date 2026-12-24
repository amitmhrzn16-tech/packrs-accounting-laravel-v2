import { useEffect, useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { RefreshCw, Route as RouteIcon } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import {
  CALL_LABELS, RESULT_LABELS, loads, type CallResult, type SortedParcel, type SortResult,
} from '@/lib/parcelSorting';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { FillAreas } from '@/components/dashboard/FillAreas';
import { Pagination } from '@/components/dashboard/Pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Settings {
  enabled: boolean;
  max_per_rider: number;
  slack_enabled: boolean;
  slack_channel_id: string | null;
  slack_at: string;
  dispatch_mode: 'off' | 'practice';
  dispatch_sure: number;
  dispatch_daily_limit: number;
  ncm_mode: 'off' | 'practice';
  ncm_daily_limit: number;
  run_requested: boolean;
  last_run_at: string | null;
  last_run_note: string | null;
}

interface Payload {
  date: string;
  settings: Settings;
  riders: Record<string, string>;
  away: string[];
  areas: number;
  agreement: { checked: number; same: number };
  dispatch: {
    picked: number;
    checked: number;
    same: number;
    different: Array<{ tracking: string; day: string; area: string | null; ours: string | null; theirs: string | null }>;
  };
  ncm: {
    picked: number;
    checked: number;
    same: number;
    different: Array<{ tracking: string; day: string; vendor: string | null; town: string }>;
    note: string | null;
  };
  parcels: SortedParcel[];
}

const RESULT_STYLE: Record<SortResult, 'default' | 'secondary' | 'outline' | 'destructive'> = {
  home: 'secondary', cover: 'default', wait: 'outline', person: 'destructive',
};

export default function ParcelSortingPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('dms_sync', 'edit');

  const [data, setData] = useState<Payload | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [show, setShow] = useState('all');
  const [rider, setRider] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);

  useEffect(() => { load(); }, [companyId]);
  useEffect(() => { setPage(1); }, [show, rider, perPage]);

  async function load() {
    try {
      setLoading(true);
      const res = await api.get(`/companies/${companyId}/parcel-sorting`);
      setData(res.data);
      setSettings(res.data.settings);
    } catch {
      toast.error('Failed to load the sorted parcels');
    } finally {
      setLoading(false);
    }
  }

  async function save(change: Partial<Settings>) {
    try {
      setSaving(true);
      const res = await api.put(`/companies/${companyId}/parcel-sorting/settings`, change);
      setSettings(res.data);
      toast.success('Saved');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  async function runNow() {
    try {
      const res = await api.post(`/companies/${companyId}/parcel-sorting/run`);
      setSettings(res.data);
      toast.success('Sorting again within five minutes');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to start');
    }
  }

  async function change(parcel: SortedParcel, path: string, method: 'put' | 'post', body: object) {
    try {
      const res = await api[method](`/companies/${companyId}/parcel-sorting/parcels/${parcel.id}${path}`, body);
      setData((d) => d && { ...d, parcels: d.parcels.map((p) => (p.id === parcel.id ? { ...p, ...res.data } : p)) });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    }
  }

  const parcels = data?.parcels ?? [];
  const perRider = useMemo(() => loads(parcels), [parcels]);
  const filtered = useMemo(() => parcels.filter((p) =>
    (show === 'all' || p.result === show) && (rider === 'all' || p.staff_id === rider)), [parcels, show, rider]);
  const rows = filtered.slice((page - 1) * perPage, page * perPage);
  const count = (r: SortResult) => parcels.filter((p) => p.result === r).length;
  const riderOptions = [
    { value: 'none', label: 'Nobody yet' },
    ...Object.entries(data?.riders ?? {}).map(([value, label]) => ({ value, label })),
  ];

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Parcel Sorting</h1>
          <p className="text-sm text-muted-foreground">
            New inside-valley parcels, the rider each one goes to and why. Nothing here changes the DMS.
          </p>
        </div>
        {canEdit && settings?.enabled && (
          <Button variant="outline" onClick={runNow} disabled={settings.run_requested}>
            <RefreshCw className="mr-2 h-4 w-4" /> {settings.run_requested ? 'Sorting soon' : 'Sort again now'}
          </Button>
        )}
      </div>

      {settings && canEdit && (
        <Card>
          <CardContent className="flex flex-wrap items-end gap-4 pt-6">
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={settings.enabled} disabled={saving}
                onChange={(e) => save({ enabled: e.target.checked })} />
              Sort new parcels every hour
            </label>
            <div className="space-y-1">
              <Label>Most parcels per rider a day</Label>
              <Input type="number" min={5} max={100} className="w-28" value={settings.max_per_rider}
                onChange={(e) => setSettings({ ...settings, max_per_rider: Number(e.target.value) })}
                onBlur={() => settings.max_per_rider !== data?.settings.max_per_rider && save({ max_per_rider: settings.max_per_rider })} />
            </div>
            <div className="space-y-1">
              <Label>Slack channel id</Label>
              <Input className="w-40" placeholder="C04GKNVFP2R" value={settings.slack_channel_id ?? ''}
                onChange={(e) => setSettings({ ...settings, slack_channel_id: e.target.value })}
                onBlur={() => (settings.slack_channel_id || null) !== data?.settings.slack_channel_id && save({ slack_channel_id: settings.slack_channel_id || null })} />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={settings.slack_enabled} disabled={saving}
                onChange={(e) => save({ slack_enabled: e.target.checked })} />
              Ask the team in Slack at {settings.slack_at}
            </label>
          </CardContent>
        </Card>
      )}

      {settings && data && (canEdit || settings.dispatch_mode === 'practice') && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Automatic rider dispatch: practice</CardTitle>
            <p className="text-sm text-muted-foreground">
              Marks the parcels the app would give to a rider by itself, then checks them against the rider your
              team chose. It changes nothing in the DMS.
            </p>
          </CardHeader>
          <CardContent className="space-y-4">
            {canEdit && (
              <div className="flex flex-wrap items-end gap-4">
                <label className="flex items-center gap-2 text-sm">
                  <input type="checkbox" checked={settings.dispatch_mode === 'practice'} disabled={saving || !settings.enabled}
                    onChange={(e) => save({ dispatch_mode: e.target.checked ? 'practice' : 'off' })} />
                  Practise{!settings.enabled && ' (needs hourly sorting)'}
                </label>
                <div className="space-y-1">
                  <Label htmlFor="dispatch-sure">How sure, in 100</Label>
                  <Input id="dispatch-sure" type="number" min={80} max={100} className="w-28"
                    key={settings.dispatch_sure} defaultValue={Math.round(settings.dispatch_sure * 100)}
                    onBlur={(e) => {
                      const sure = Number(e.target.value) / 100;
                      if (sure !== data.settings.dispatch_sure) save({ dispatch_sure: sure });
                    }} />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="dispatch-limit">Most a day</Label>
                  <Input id="dispatch-limit" type="number" min={1} max={300} className="w-28"
                    key={settings.dispatch_daily_limit} defaultValue={settings.dispatch_daily_limit}
                    onBlur={(e) => {
                      const limit = Number(e.target.value);
                      if (limit !== data.settings.dispatch_daily_limit) save({ dispatch_daily_limit: limit });
                    }} />
                </div>
              </div>
            )}
            {data.dispatch.picked > 0 && (
              <p className="text-sm">
                In 14 days it picked {data.dispatch.picked} parcels. Of {data.dispatch.checked} your team has handed
                out since, {data.dispatch.same} went to the same rider.
              </p>
            )}
            {data.dispatch.different.length > 0 && (
              <ul className="divide-y rounded-md border text-sm">
                {data.dispatch.different.map((d) => (
                  <li key={d.tracking} className="flex flex-wrap gap-x-3 gap-y-1 px-3 py-2">
                    <span className="font-medium">{d.tracking}</span>
                    <span className="text-muted-foreground">{formatDate(d.day)}{d.area ? `, ${d.area}` : ''}</span>
                    <span>The app: {d.ours ?? 'nobody'}. Your team: {d.theirs ?? 'nobody'}.</span>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      )}

      {settings && data && (canEdit || settings.ncm_mode === 'practice') && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Automatic NCM dispatch: practice</CardTitle>
            <p className="text-sm text-muted-foreground">
              Marks the outside-valley parcels the app would send with NCM by itself, then checks them against what
              your team did. It sends nothing to NCM and changes nothing in the DMS. Clients set to another way on
              WhatsApp Labels are left out.
            </p>
          </CardHeader>
          <CardContent className="space-y-4">
            {canEdit && (
              <div className="flex flex-wrap items-end gap-4">
                <label className="flex items-center gap-2 text-sm">
                  <input type="checkbox" checked={settings.ncm_mode === 'practice'} disabled={saving || !settings.enabled}
                    onChange={(e) => save({ ncm_mode: e.target.checked ? 'practice' : 'off' })} />
                  Practise NCM{!settings.enabled && ' (needs hourly sorting)'}
                </label>
                <div className="space-y-1">
                  <Label htmlFor="ncm-limit">Most a day</Label>
                  <Input id="ncm-limit" type="number" min={1} max={300} className="w-28"
                    key={settings.ncm_daily_limit} defaultValue={settings.ncm_daily_limit}
                    onBlur={(e) => {
                      const limit = Number(e.target.value);
                      if (limit !== data.settings.ncm_daily_limit) save({ ncm_daily_limit: limit });
                    }} />
                </div>
              </div>
            )}
            {data.ncm.picked > 0 && (
              <p className="text-sm">
                In 14 days it picked {data.ncm.picked} parcels. Of {data.ncm.checked} that have left since,{' '}
                {data.ncm.same} went with NCM.
              </p>
            )}
            {data.ncm.note && <p className="text-sm text-muted-foreground">Last run: {data.ncm.note}</p>}
            {data.ncm.different.length > 0 && (
              <ul className="divide-y rounded-md border text-sm">
                {data.ncm.different.map((d) => (
                  <li key={d.tracking} className="flex flex-wrap gap-x-3 gap-y-1 px-3 py-2">
                    <span className="font-medium">{d.tracking}</span>
                    <span className="text-muted-foreground">{formatDate(d.day)}, {d.town}</span>
                    <span>{d.vendor ?? 'No client'}: did not go with NCM.</span>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      )}

      {can('staff', 'edit') && data && <FillAreas companyId={companyId} none={data.areas === 0} onFilled={load} />}

      <div className="grid gap-4 md:grid-cols-3">
        <Card className="md:col-span-2">
          <CardHeader><CardTitle className="text-base">Each rider, {data ? formatDate(data.date) : ''}</CardTitle></CardHeader>
          <CardContent>
            {perRider.length === 0 ? (
              <p className="text-sm text-muted-foreground">
                Nothing sorted yet. Riders need an area on the{' '}
                <Link className="underline" to={`/dashboard/companies/${companyId}/delivery-areas`}>Delivery Areas</Link> page first.
              </p>
            ) : (
              <div className="flex flex-wrap gap-2">
                {perRider.map((r) => (
                  <button key={r.key} type="button" onClick={() => setRider(rider === r.key ? 'all' : r.key)}
                    className={`rounded-md border px-3 py-2 text-left text-sm ${rider === r.key ? 'border-primary' : ''}`}>
                    <span className="font-medium">{r.name}</span>
                    <span className="ml-2 tabular-nums">{r.total}</span>
                    {r.cover > 0 && <span className="ml-1 text-xs text-muted-foreground">({r.cover} covering)</span>}
                  </button>
                ))}
              </div>
            )}
          </CardContent>
        </Card>
        <Card>
          <CardContent className="space-y-1 pt-6 text-sm">
            <p>Away: {data?.away.length ? data.away.join(', ') : 'nobody'}</p>
            <p>Waiting a day: {count('wait')}</p>
            <p>To pick by hand: {count('person')}</p>
            {!!data?.agreement.checked && (
              <p className="text-muted-foreground">
                In 14 days the DMS shows the same rider for {data.agreement.same} of {data.agreement.checked} parcels.
              </p>
            )}
            {settings?.last_run_note && <p className="text-muted-foreground">Last run: {settings.last_run_note}</p>}
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
          <CardTitle className="flex items-center gap-2 text-base"><RouteIcon className="h-4 w-4" /> Parcels</CardTitle>
          <div className="w-48">
            <Combobox value={show} onChange={setShow} options={[
              { value: 'all', label: 'All' },
              ...(Object.keys(RESULT_LABELS) as SortResult[]).map((r) => ({ value: r, label: `${RESULT_LABELS[r]} (${count(r)})` })),
            ]} />
          </div>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">{[1, 2, 3].map((i) => <div key={i} className="h-12 animate-pulse rounded bg-muted" />)}</div>
          ) : filtered.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No parcels.</p>
          ) : (
            <>
              <div className="space-y-3">
                {rows.map((p) => (
                  <div key={p.id} className="grid gap-3 rounded-lg border p-3 text-sm md:grid-cols-[1.2fr_1.6fr_1fr_1fr]">
                    <div className="min-w-0">
                      <p className="font-medium">{p.tracking}</p>
                      <p className="break-words text-muted-foreground">{p.customer_address || 'No address'}</p>
                      <p className="text-xs text-muted-foreground">{p.vendor_name} · {p.dms_status}</p>
                    </div>
                    <div className="min-w-0 space-y-1">
                      <Badge variant={RESULT_STYLE[p.result]}>{p.chosen ? 'Picked by hand' : RESULT_LABELS[p.result]}</Badge>
                      <p className="break-words text-muted-foreground">{p.reason}</p>
                      {p.days_waited > 0 && <p className="text-xs">Waited {p.days_waited} day{p.days_waited > 1 ? 's' : ''}</p>}
                    </div>
                    <div>
                      {canEdit ? (
                        <Combobox
                          value={p.staff_id ?? 'none'}
                          onChange={(v) => v !== (p.staff_id ?? 'none') && change(p, '', 'put', { staff_id: v === 'none' ? null : v })}
                          options={p.staff_id && !data?.riders[p.staff_id]
                            ? [{ value: p.staff_id, label: p.rider ?? 'Unknown' }, ...riderOptions] : riderOptions}
                        />
                      ) : (p.rider ?? 'Nobody yet')}
                    </div>
                    <div className="space-y-1">
                      {canEdit ? (
                        <>
                          <p className="text-muted-foreground">
                            {p.customer_name}{' '}
                            {p.customer_phone && <a className="underline" href={`tel:${p.customer_phone}`}>{p.customer_phone}</a>}
                          </p>
                          <Combobox
                            value={p.call_result ?? 'none'}
                            onChange={(v) => v !== 'none' && change(p, '/call', 'post', { call_result: v })}
                            options={[
                              { value: 'none', label: 'Not called' },
                              ...(Object.keys(CALL_LABELS) as CallResult[]).map((r) => ({ value: r, label: CALL_LABELS[r] })),
                            ]}
                          />
                        </>
                      ) : (
                        <span className="text-muted-foreground">{p.call_result ? CALL_LABELS[p.call_result] : 'Not called'}</span>
                      )}
                      {p.call_note && <p className="break-words text-xs text-muted-foreground">{p.call_note}</p>}
                    </div>
                  </div>
                ))}
              </div>
              <Pagination page={page} perPage={perPage} total={filtered.length} onPageChange={setPage} onPerPageChange={setPerPage} />
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
