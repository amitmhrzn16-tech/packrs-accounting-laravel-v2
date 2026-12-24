import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Check, MessageSquare, RefreshCw, Square } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import {
  DELIVERY_LABELS, STATE_LABELS, comparedLine, liveQuestion, practiceLine, wayLine,
  type LabelClient, type LabelParcel, type LabelState, type Mode, type Practice,
} from '@/lib/labelEntry';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Pagination } from '@/components/dashboard/Pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Settings {
  mode: Mode;
  branch_id: string | null;
  from_location_id: string | null;
  max_per_run: number;
  run_requested: boolean;
  last_run_at: string | null;
  last_run_note: string | null;
  last_photo_at: string | null;
}

interface Payload {
  date: string;
  settings: Settings;
  choices: Record<'vendors' | 'branches' | 'from', Record<string, string>>;
  practice: Practice;
  parcels: LabelParcel[];
  clients: LabelClient[];
  suggested: Record<string, { id: string; name: string; why: string }>;
}

const STATE_STYLE: Record<LabelState, 'default' | 'secondary' | 'outline' | 'destructive'> = {
  staff: 'destructive', entered: 'default', already: 'secondary', would: 'default',
  repeat: 'outline', ready: 'outline', sending: 'outline', new: 'outline', done: 'secondary',
};

const options = (list: Record<string, string> | undefined) =>
  Object.entries(list ?? {}).map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label));

const time = (iso: string | null) =>
  iso ? new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true }) : 'never';

export default function LabelEntryPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('dms_sync', 'edit');

  const [data, setData] = useState<Payload | null>(null);
  const [saving, setSaving] = useState(false);
  const [show, setShow] = useState<string>('staff');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);

  useEffect(() => { load(); }, [companyId]);
  useEffect(() => { setPage(1); }, [show, perPage]);

  const base = `/companies/${companyId}/label-entry`;
  const failed = (err: any, words: string) => toast.error(err?.response?.data?.message || words);

  async function load() {
    try {
      setData((await api.get(base)).data);
    } catch (err) {
      failed(err, 'Failed to load the labels');
    }
  }

  async function save(change: Partial<Settings>) {
    try {
      setSaving(true);
      const res = await api.put(`${base}/settings`, change);
      setData((d) => d && { ...d, settings: res.data });
      toast.success('Saved');
    } catch (err) {
      failed(err, 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  function switchTo(mode: Mode) {
    if (!data || (mode === 'live' && !confirm(liveQuestion(data.practice)))) return;
    save({ mode });
  }

  async function runNow() {
    try {
      const res = await api.post(`${base}/run`);
      setData((d) => d && { ...d, settings: res.data });
      toast.success('It runs within five minutes');
    } catch (err) {
      failed(err, 'Failed to start');
    }
  }

  async function changeClient(client: LabelClient, change: Partial<LabelClient>) {
    try {
      const res = await api.put(`${base}/clients/${client.id}`, change);
      setData((d) => d && { ...d, clients: d.clients.map((c) => (c.id === client.id ? { ...c, ...res.data } : c)) });
    } catch (err) {
      failed(err, 'Failed to save');
    }
  }

  async function handled(parcel: LabelParcel, done: boolean) {
    try {
      const res = await api.put(`${base}/parcels/${parcel.id}`, { done });
      setData((d) => d && { ...d, parcels: d.parcels.map((p) => (p.id === parcel.id ? res.data : p)) });
    } catch (err) {
      failed(err, 'Failed to save');
    }
  }

  const parcels = data?.parcels ?? [];
  const filtered = useMemo(() => parcels.filter((p) => show === 'all' || p.state === show), [parcels, show]);
  const rows = filtered.slice((page - 1) * perPage, page * perPage);
  const count = (s: LabelState) => parcels.filter((p) => p.state === s).length;
  const settings = data?.settings;

  if (!data || !settings) {
    return <div className="space-y-2">{[1, 2, 3].map((i) => <div key={i} className="h-16 animate-pulse rounded bg-muted" />)}</div>;
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">WhatsApp Labels</h1>
          <p className="text-sm text-muted-foreground">
            Labels clients post in WhatsApp, entered in the DMS. Only the certain ones: the rest wait here with the reason.
          </p>
        </div>
        {canEdit && settings.mode !== 'off' && (
          <div className="flex gap-2">
            <Button variant="outline" onClick={runNow} disabled={settings.run_requested}>
              <RefreshCw className="mr-2 h-4 w-4" /> {settings.run_requested ? 'Running soon' : 'Run now'}
            </Button>
            <Button variant="destructive" onClick={() => save({ mode: 'off' })} disabled={saving}>
              <Square className="mr-2 h-4 w-4" /> Stop
            </Button>
          </div>
        )}
      </div>

      <Card>
        <CardContent className="space-y-4 pt-6">
          <div className="flex flex-wrap items-end gap-4">
            <div className="space-y-1">
              <Label>Now</Label>
              <div className="flex gap-1">
                {([['off', 'Off'], ['practice', 'Practice'], ['live', 'Live']] as [Mode, string][]).map(([mode, label]) => (
                  <Button key={mode} size="sm" variant={settings.mode === mode ? 'default' : 'outline'}
                    disabled={!canEdit || saving || settings.mode === mode} onClick={() => switchTo(mode)}>
                    {label}
                  </Button>
                ))}
              </div>
            </div>
            {canEdit && (
              <>
                <div className="w-52 space-y-1">
                  <Label>Branch</Label>
                  <Combobox value={settings.branch_id ?? ''} placeholder="Choose" options={options(data.choices.branches)}
                    emptyText="Filled by the first practice run" onChange={(v) => save({ branch_id: v })} />
                </div>
                <div className="w-52 space-y-1">
                  <Label>Parcels leave from</Label>
                  <Combobox value={settings.from_location_id ?? ''} placeholder="Choose" options={options(data.choices.from)}
                    emptyText="Filled by the first practice run" onChange={(v) => save({ from_location_id: v })} />
                </div>
                <div className="space-y-1">
                  <Label>Most in one run</Label>
                  <Input type="number" min={1} max={100} className="w-24" defaultValue={settings.max_per_run}
                    onBlur={(e) => Number(e.target.value) !== settings.max_per_run && save({ max_per_run: Number(e.target.value) })} />
                </div>
              </>
            )}
          </div>
          <div className="space-y-1 text-sm text-muted-foreground">
            <p>{{
              off: 'Off. Nothing is read or entered.',
              practice: 'Practice. Labels are read and decided, and nothing is entered.',
              live: 'Live. Certain labels are entered every half hour.',
            }[settings.mode]}</p>
            <p>Practice so far: {practiceLine(data.practice)}</p>
            <p>Newest photo read: {time(settings.last_photo_at)}. Last run: {time(settings.last_run_at)}. {settings.last_run_note}</p>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
          <CardTitle className="flex items-center gap-2 text-base"><MessageSquare className="h-4 w-4" /> Labels</CardTitle>
          <div className="w-56">
            <Combobox value={show} onChange={setShow} options={[
              { value: 'all', label: `All (${parcels.length})` },
              ...(Object.keys(STATE_LABELS) as LabelState[]).map((s) => ({ value: s, label: `${STATE_LABELS[s]} (${count(s)})` })),
            ]} />
          </div>
        </CardHeader>
        <CardContent>
          {filtered.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">No labels here.</p>
          ) : (
            <>
              <div className="space-y-3">
                {rows.map((p) => (
                  <div key={p.id} className="grid gap-3 rounded-lg border p-3 text-sm md:grid-cols-[1.2fr_1.6fr_1.6fr_auto]">
                    <div className="min-w-0">
                      <p className="font-medium">{p.client ?? p.group}</p>
                      <p className="text-xs text-muted-foreground">
                        {p.group} · {p.posted_at}{(p.bags ?? 1) > 1 && ` · label ${p.bag} of ${p.bags}`}
                      </p>
                    </div>
                    <div className="min-w-0">
                      <p>{p.customer_name || 'No name'} · {[p.phone, p.second_phone].filter(Boolean).join(', ') || 'no phone'}</p>
                      <p className="break-words text-muted-foreground">{p.address || 'No address'}</p>
                      <p className="tabular-nums">{p.amount === null ? 'No amount' : `Rs ${p.amount.toLocaleString('en-IN')}`}</p>
                    </div>
                    <div className="min-w-0 space-y-1">
                      <Badge variant={STATE_STYLE[p.state]}>{STATE_LABELS[p.state]}</Badge>
                      {p.package_number && <span className="ml-2 font-medium">{p.package_number}</span>}
                      {p.reason && <p className="break-words">{p.reason}</p>}
                      <p className="text-muted-foreground">{wayLine(p)}</p>
                      {p.state === 'would' && <p className="text-muted-foreground">{comparedLine(p)}</p>}
                    </div>
                    <div>
                      {canEdit && p.state === 'staff' && (
                        <Button size="sm" variant="outline" onClick={() => handled(p, true)}>
                          <Check className="mr-1 h-4 w-4" /> Handled
                        </Button>
                      )}
                      {canEdit && p.state === 'done' && (
                        <Button size="sm" variant="ghost" onClick={() => handled(p, false)}>Not yet</Button>
                      )}
                    </div>
                  </div>
                ))}
              </div>
              <Pagination page={page} perPage={perPage} total={filtered.length} onPageChange={setPage} onPerPageChange={setPerPage} />
            </>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Clients and how their parcels go</CardTitle>
          <p className="text-sm text-muted-foreground">
            Everybody starts with two ways: Packrs inside the valley, NCM outside it. Untick one for a client that sends
            those another way, and staff get them. A group with no labels in it can be left out of the reading.
          </p>
        </CardHeader>
        <CardContent className="space-y-3">
          {data.clients.length === 0 && <p className="text-sm text-muted-foreground">Groups show here once a label was read in them.</p>}
          {data.clients.map((c) => {
            const offer = !c.dms_vendor_id ? data.suggested[c.id] : undefined;
            return (
              <div key={c.id} className="grid gap-3 rounded-lg border p-3 text-sm md:grid-cols-[1.2fr_1.4fr_2.4fr]">
                <div className="min-w-0">
                  <p className="break-words font-medium">{c.chat_name || 'A group without a name'}</p>
                  <p className="text-xs text-muted-foreground">{c.labels ? `${c.labels} labels in ${c.photos} photos` : `No label in ${c.photos} photos`}</p>
                </div>
                <fieldset disabled={!canEdit} className="space-y-1">
                  <Combobox value={c.dms_vendor_id ?? ''} placeholder="Which DMS client is it?" options={options(data.choices.vendors)}
                    emptyText="Filled by the first practice run" onChange={(v) => canEdit && changeClient(c, { dms_vendor_id: v })} />
                  {offer && canEdit && (
                    <Button size="sm" variant="secondary" title={offer.why} onClick={() => changeClient(c, { dms_vendor_id: offer.id })}>
                      It is {offer.name}
                    </Button>
                  )}
                </fieldset>
                <fieldset disabled={!canEdit} className="flex flex-wrap items-center gap-x-4 gap-y-2">
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={c.inside_by_packrs} onChange={(e) => changeClient(c, { inside_by_packrs: e.target.checked })} />
                    Inside: Packrs
                  </label>
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={c.outside_by_ncm} onChange={(e) => changeClient(c, { outside_by_ncm: e.target.checked })} />
                    Outside: NCM
                  </label>
                  <select value={c.outside_delivery ?? ''} aria-label="Delivery outside the valley when the label doesn't say"
                    onChange={(e) => changeClient(c, { outside_delivery: (e.target.value || null) as LabelClient['outside_delivery'] })}
                    className="h-9 rounded-md border border-input bg-background px-2">
                    <option value="">Label doesn't say: ask staff</option>
                    {Object.entries(DELIVERY_LABELS).map(([v, l]) => <option key={v} value={v}>Label doesn't say: {l}</option>)}
                  </select>
                  <label className="flex items-center gap-2">
                    "+ charge" adds Rs
                    <Input type="number" min={0} max={2000} className="h-9 w-20" defaultValue={c.charge ?? ''}
                      onBlur={(e) => {
                        const charge = e.target.value === '' ? null : Number(e.target.value);
                        if (charge !== c.charge) changeClient(c, { charge });
                      }} />
                  </label>
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={c.by_hand} onChange={(e) => changeClient(c, { by_hand: e.target.checked })} />
                    By hand, don't read
                  </label>
                </fieldset>
              </div>
            );
          })}
        </CardContent>
      </Card>
    </div>
  );
}
