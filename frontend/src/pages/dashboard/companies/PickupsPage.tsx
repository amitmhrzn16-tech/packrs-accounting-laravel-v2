import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCheck, Copy, MessageCircleQuestion, PackageCheck, UserX } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import {
  ASK_TEXT, PICKUP_TEXT, asksInOrder, dayFigures, dmsText, rounds, slotText, type Ask, type Pickup, type Slot,
} from '@/lib/pickups';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Pagination } from '@/components/dashboard/Pagination';
import { StatCard } from '@/components/dashboard/StatCard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LoadingRows } from '@/components/ui/loading-rows';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';

interface Settings {
  enabled: boolean;
  send_by: 'link' | 'whatsapp' | 'sms';
  ask_again: boolean;
  confirm_on: boolean;
  saturdays: boolean;
  ask_at: string;
  again_at: string;
  list_at: string;
  close_at: string;
  slack_enabled: boolean;
  slack_channel_id: string | null;
  last_note: string | null;
  dms_mode: 'off' | 'practice' | 'live';
  dms_note: string | null;
  messages_mode: 'practice' | 'test' | 'live' | null;
}

interface Rider { id: string; name: string; away: boolean }

interface Day {
  date: string;
  today: string;
  settings: Settings;
  riders: Rider[];
  asks: Ask[];
  pickups: Pickup[];
}

interface VendorRow {
  id: string;
  name: string;
  has_phone: boolean;
  ask: 'ask' | 'always' | 'never';
  slot: Slot;
  rider_id: string | null;
  backup_id: string | null;
  area_id: string | null;
  link: string | null;
}

interface AreaRow { id: string; name: string; delivers: string[]; rider_id: string | null; backup_id: string | null }

const NOBODY = 'none';
const failed = (err: any, words: string) => toast.error(err?.response?.data?.message || words);

export default function PickupsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('dms_sync', 'edit');
  const url = `/companies/${companyId}/pickups`;
  const [day, setDay] = useState<Day | null>(null);

  useEffect(() => { load(); }, [companyId]);

  async function load(date?: string) {
    try {
      setDay((await api.get(url, { params: date ? { date } : {} })).data);
    } catch (err) {
      failed(err, 'Failed to load the pickups');
    }
  }

  if (!day) return <LoadingRows rows={5} />;

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Pickups</h1>
          <p className="text-sm text-muted-foreground">Who said yes this morning, and which rider goes.</p>
        </div>
        <Input type="date" aria-label="Day" className="w-44" value={day.date} max={day.today} onChange={(e) => e.target.value && load(e.target.value)} />
      </div>
      <Tabs defaultValue="day">
        <TabsList>
          <TabsTrigger value="day">The day</TabsTrigger>
          <TabsTrigger value="riders">Riders and backups</TabsTrigger>
          {canEdit && <TabsTrigger value="settings">Settings</TabsTrigger>}
        </TabsList>
        <TabsContent value="day"><DayView url={url} day={day} setDay={setDay} canEdit={canEdit} /></TabsContent>
        <TabsContent value="riders"><Setup url={url} riders={day.riders} canEdit={canEdit} /></TabsContent>
        {canEdit && (
          <TabsContent value="settings">
            <SettingsView url={url} settings={day.settings} onSaved={(settings) => setDay({ ...day, settings })} />
          </TabsContent>
        )}
      </Tabs>
    </div>
  );
}

function DayView({ url, day, setDay, canEdit }: { url: string; day: Day; setDay: (d: Day) => void; canEdit: boolean }) {
  const f = dayFigures(day.asks, day.pickups);
  const isToday = day.date === day.today;
  const options = [
    { value: NOBODY, label: 'No rider yet' },
    ...day.riders.map((r) => ({ value: r.id, label: r.away ? `${r.name} (away)` : r.name })),
  ];

  async function answer(ask: Ask, body: object) {
    try {
      setDay((await api.put(`${url}/answers/${ask.vendor_id}`, body)).data);
    } catch (err) {
      failed(err, 'Failed to save the answer');
    }
  }

  async function change(p: Pickup, body: object) {
    try {
      const { data } = await api.put(`${url}/${p.id}`, body);
      setDay({ ...day, pickups: day.pickups.map((x) => (x.id === p.id ? data : x)) });
    } catch (err) {
      failed(err, 'Failed to save the pickup');
    }
  }

  const away = day.riders.filter((r) => r.away);

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <StatCard title="Pickups" value={String(f.pickups)} icon={<PackageCheck />} subtitle={`${f.done} done, ${f.parcels} parcels`} />
        <StatCard title="Awaiting a rider" value={String(f.noRider)} icon={<UserX />} />
        <StatCard title="Awaiting an answer" value={String(f.quiet)} icon={<MessageCircleQuestion />} />
        <StatCard title="Pending answers to read" value={String(f.toRead)} icon={<CheckCheck />} />
      </div>
      {away.length > 0 && <p className="text-sm">Away: {away.map((r) => r.name).join(', ')}.</p>}

      <Card>
        <CardHeader><CardTitle className="text-base">Riders and their pickups</CardTitle></CardHeader>
        <CardContent>
          {f.pickups === 0 && <EmptyState title="No pickups yet">Each vendor who says yes shows here with a rider.</EmptyState>}
          <div className="divide-y">
            {rounds(day.pickups).map((r) => (
              <section key={r.key} className="py-4 first:pt-0 last:pb-0">
                <h2 className="mb-2 text-sm font-semibold">
                  {r.name} <span className="font-normal text-muted-foreground">{r.left > 0 ? `${r.left} of ${r.pickups.length} left` : 'all done'}</span>
                </h2>
                <div className="space-y-3">
                  {r.pickups.map((p) => (
                    <div key={p.id} className="grid items-center gap-x-4 gap-y-2 text-sm md:grid-cols-[1.4fr_1.4fr_1.4fr_auto]">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{p.vendor}</p>
                        <p className="text-muted-foreground">
                          <span className="inline-block first-letter:uppercase">{p.slot}</span>{p.expected !== null && `, about ${p.expected} parcels`}
                        </p>
                      </div>
                      {canEdit && isToday && p.status === 'scheduled'
                        ? <Combobox value={p.rider_id ?? NOBODY} options={options}
                            onChange={(v) => v !== (p.rider_id ?? NOBODY) && change(p, { rider_id: v === NOBODY ? null : v })} />
                        : <span>{p.rider ?? 'No rider'}</span>}
                      <p className="break-words text-muted-foreground">
                        {p.status === 'picked' ? `${p.inside ?? 0} inside, ${p.outside ?? 0} outside the valley` : p.note || p.rider_why}
                        {dmsText(p) && <span className={`block text-xs ${p.dms_state === 'person' ? 'text-destructive' : ''}`}>{dmsText(p)}</span>}
                      </p>
                      <div className="flex items-center gap-2">
                        <Badge variant={p.status === 'missed' ? 'destructive' : p.status === 'picked' ? 'success' : 'outline'}>{PICKUP_TEXT[p.status]}</Badge>
                        {p.verified_by && <span className="text-xs text-muted-foreground">Checked by {p.verified_by}</span>}
                        {canEdit && p.status === 'picked' && !p.verified_by && (
                          <Button size="sm" variant="outline" onClick={() => change(p, { verified: true })}>Check</Button>
                        )}
                      </div>
                    </div>
                  ))}
                </div>
              </section>
            ))}
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle className="text-base">What vendors said</CardTitle></CardHeader>
        <CardContent>
          {day.asks.length === 0 && (
            <EmptyState title="Nobody was asked on this day">Choose the vendors to ask under Riders and backups, then switch it on under Settings.</EmptyState>
          )}
          <div className="divide-y">
            {asksInOrder(day.asks).map((a) => (
              <div key={a.id} className="grid items-center gap-x-4 gap-y-2 py-3 text-sm md:grid-cols-[1.4fr_1fr_1.8fr_auto]">
                <p className="break-words font-medium">{a.vendor}</p>
                <div>
                  <Badge variant={a.status === 'unclear' ? 'warning' : a.status === 'yes' ? 'success' : 'outline'}>
                    {ASK_TEXT[a.status]}{a.slots.length > 0 && `, ${slotText(a.slots)}`}
                  </Badge>
                </div>
                <p className="break-words text-muted-foreground">
                  {a.answer ? `"${a.answer}"` : a.note || (a.asked_again_at ? 'Asked twice' : a.asked_at ? 'Asked once' : '')}
                </p>
                {canEdit && isToday && (
                  <div className="flex flex-wrap gap-1.5">
                    <Button size="sm" variant="outline" onClick={() => answer(a, { answer: 'yes', slots: ['morning'] })}>Morning</Button>
                    <Button size="sm" variant="outline" onClick={() => answer(a, { answer: 'yes', slots: ['afternoon'] })}>Afternoon</Button>
                    <Button size="sm" variant="outline" onClick={() => answer(a, { answer: 'yes', slots: ['morning', 'afternoon'] })}>Both</Button>
                    <Button size="sm" variant="ghost" onClick={() => answer(a, { answer: 'no' })}>No</Button>
                  </div>
                )}
              </div>
            ))}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}

function Setup({ url, riders, canEdit }: { url: string; riders: Rider[]; canEdit: boolean }) {
  const [vendors, setVendors] = useState<VendorRow[] | null>(null);
  const [areas, setAreas] = useState<AreaRow[]>([]);
  const [search, setSearch] = useState('');
  const [show, setShow] = useState('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);
  const [paste, setPaste] = useState('');
  const [problems, setProblems] = useState<string[]>([]);

  useEffect(() => { load(); }, [url]);
  useEffect(() => { setPage(1); }, [search, show, perPage]);

  async function load() {
    try {
      const { data } = await api.get(`${url}/setup`);
      setVendors(data.vendors);
      setAreas(data.areas);
    } catch (err) {
      failed(err, 'Failed to load the riders and backups');
    }
  }

  async function putVendor(v: VendorRow, change: Partial<VendorRow>) {
    try {
      const { data } = await api.put(`${url}/vendors/${v.id}`, change);
      setVendors((all) => all && all.map((x) => (x.id === v.id ? data : x)));
    } catch (err) {
      failed(err, 'Failed to save the vendor');
    }
  }

  async function putArea(a: AreaRow, change: Partial<AreaRow>) {
    try {
      const { data } = await api.put(`${url}/areas/${a.id}`, change);
      setAreas((all) => all.map((x) => (x.id === a.id ? { ...x, ...data } : x)));
    } catch (err) {
      failed(err, 'Failed to save the area');
    }
  }

  async function sendPaste() {
    try {
      const { data } = await api.post(`${url}/paste`, { text: paste });
      toast.success(`${data.set} vendors set`);
      setProblems(data.problems);
      if (data.problems.length === 0) setPaste('');
      load();
    } catch (err) {
      failed(err, 'Failed to read the list');
    }
  }

  const rows = useMemo(() => (vendors ?? []).filter((v) =>
    v.name.toLowerCase().includes(search.trim().toLowerCase())
    && (show === 'all' || (show === 'asked' ? v.ask !== 'never' : v.ask !== 'never' && !v.rider_id && !v.area_id))), [vendors, search, show]);
  const people = [{ value: NOBODY, label: 'Nobody' }, ...riders.map((r) => ({ value: r.id, label: r.name }))];
  const place = [{ value: NOBODY, label: 'No area' }, ...areas.map((a) => ({ value: a.id, label: a.name }))];
  const pick = (value: string | null, options: { value: string; label: string }[], label: string, onPick: (v: string | null) => void) => (
    <div className="space-y-1">
      <Label className="md:sr-only">{label}</Label>
      {canEdit
        ? <Combobox value={value ?? NOBODY} options={options} onChange={(v) => v !== (value ?? NOBODY) && onPick(v === NOBODY ? null : v)} />
        : <p>{options.find((o) => o.value === (value ?? NOBODY))?.label}</p>}
    </div>
  );

  if (!vendors) return <LoadingRows rows={6} />;

  return (
    <div className="space-y-6">
      {canEdit && (
        <Card>
          <CardHeader>
            <CardTitle className="text-base">Paste a list</CardTitle>
            <p className="text-sm text-muted-foreground">One vendor on each line: vendor, rider, backup, area. Leave out what you don&apos;t know. It changes only the vendors in the list.</p>
          </CardHeader>
          <CardContent className="space-y-3">
            <Textarea aria-label="Vendors with their riders" rows={4} value={paste} onChange={(e) => setPaste(e.target.value)} placeholder="Sample shoes, Asha, Bina, Imadol" />
            <Button variant="outline" disabled={!paste.trim()} onClick={sendPaste}>Use this list</Button>
            {problems.length > 0 && (
              <ul className="space-y-1 text-sm text-destructive">{problems.map((p) => <li key={p} className="break-words">{p}</li>)}</ul>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Vendors</CardTitle>
          <p className="text-sm text-muted-foreground">
            The rider goes first. When they are on leave, absent or on their day off, the vendor&apos;s backup goes, then the area&apos;s rider and backup.
          </p>
          <div className="flex flex-wrap gap-2 pt-2">
            <Input className="w-64" placeholder="Find a vendor" value={search} onChange={(e) => setSearch(e.target.value)} />
            <div className="w-56">
              <Combobox value={show} onChange={setShow} options={[
                { value: 'all', label: `All (${vendors.length})` },
                { value: 'asked', label: `Asked (${vendors.filter((v) => v.ask !== 'never').length})` },
                { value: 'open', label: 'Asked, with no rider or area' },
              ]} />
            </div>
          </div>
        </CardHeader>
        <CardContent>
          {rows.length === 0 && <EmptyState title="No vendors">Try another name, or read the vendors on the DMS Sync page.</EmptyState>}
          <div className="divide-y text-sm">
            {rows.slice((page - 1) * perPage, page * perPage).map((v) => (
              <div key={v.id} className="grid items-center gap-x-3 gap-y-2 py-3 md:grid-cols-[1.4fr_1.1fr_1.2fr_1.2fr_1.2fr_auto]">
                <p className="min-w-0 break-words font-medium">{v.name}</p>
                {pick(v.ask, [
                  { value: 'ask', label: 'Ask each morning' }, { value: 'always', label: 'Pickup every day' }, { value: 'never', label: "Don't ask" },
                ], 'Asking', (ask) => ask && putVendor(v, { ask: ask as VendorRow['ask'] }))}
                {pick(v.rider_id, people, 'Rider', (rider_id) => putVendor(v, { rider_id }))}
                {pick(v.backup_id, people, 'Backup', (backup_id) => putVendor(v, { backup_id }))}
                {pick(v.area_id, place, 'Area', (area_id) => putVendor(v, { area_id }))}
                <Button size="icon" variant="ghost" aria-label={`Copy the answer link of ${v.name}`} title="Copy their answer link" disabled={!v.link}
                  onClick={() => navigator.clipboard.writeText(v.link ?? '').then(() => toast.success('Link copied'), () => toast.error('Could not copy the link'))}>
                  <Copy className="h-4 w-4" />
                </Button>
              </div>
            ))}
          </div>
          <Pagination page={page} perPage={perPage} total={rows.length} onPageChange={setPage} onPerPageChange={setPerPage} />
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle className="text-base">Areas</CardTitle></CardHeader>
        <CardContent>
          {areas.length === 0 && <EmptyState title="No areas yet">Make them on the Delivery Areas page.</EmptyState>}
          <div className="divide-y text-sm">
            {areas.map((a) => (
              <div key={a.id} className="grid items-center gap-x-3 gap-y-2 py-3 md:grid-cols-[1.4fr_1.6fr_1.2fr_1.2fr]">
                <p className="font-medium">{a.name}</p>
                <p className="text-muted-foreground">{a.delivers.length > 0 ? `Delivers: ${a.delivers.join(', ')}` : 'Nobody delivers here'}</p>
                {pick(a.rider_id, people, 'Pickup rider', (rider_id) => putArea(a, { rider_id }))}
                {pick(a.backup_id, people, 'Backup', (backup_id) => putArea(a, { backup_id }))}
              </div>
            ))}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}

const TIMES: { key: 'ask_at' | 'again_at' | 'list_at' | 'close_at'; label: string }[] = [
  { key: 'ask_at', label: 'First message' }, { key: 'again_at', label: 'Second message' },
  { key: 'list_at', label: 'List to the scheduler' }, { key: 'close_at', label: 'Closing time' },
];

function SettingsView({ url, settings, onSaved }: { url: string; settings: Settings; onSaved: (s: Settings) => void }) {
  const [draft, setDraft] = useState(settings);
  const [saving, setSaving] = useState(false);
  const set = (change: Partial<Settings>) => setDraft({ ...draft, ...change });

  async function save(change: Partial<Settings> = {}) {
    const { last_note, messages_mode, dms_note, ...all } = { ...draft, ...change };
    try {
      setSaving(true);
      const { data } = await api.put(`${url}/settings`, all);
      setDraft(data);
      onSaved(data);
      toast.success('Saved');
    } catch (err) {
      failed(err, 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  const check = (key: 'ask_again' | 'confirm_on' | 'saturdays' | 'slack_enabled', label: string) => (
    <label className="flex min-h-10 items-center gap-2 text-sm">
      <input type="checkbox" checked={draft[key]} onChange={(e) => set({ [key]: e.target.checked })} /> {label}
    </label>
  );

  return (
    <Card>
      <CardHeader className="flex-row flex-wrap items-center justify-between gap-3">
        <div>
          <CardTitle className="text-base">{settings.enabled ? 'Pickups are on' : 'Pickups are off'}</CardTitle>
          <p className="text-sm text-muted-foreground">
            {settings.send_by === 'link' ? 'The app sends no messages. Vendors answer on their own link.'
              : settings.messages_mode === 'live' ? 'Messages reach vendors.' : 'Messages to vendors are in practice or test mode, so none reach them.'}
          </p>
        </div>
        <Button variant="outline" disabled={saving} onClick={() => save({ enabled: !settings.enabled })}>{settings.enabled ? 'Switch off' : 'Switch on'}</Button>
      </CardHeader>
      <CardContent className="space-y-5">
        {settings.last_note && <p className="text-sm text-destructive">{settings.last_note}</p>}
        <div className="max-w-md space-y-1">
          <Label>How vendors are asked</Label>
          <Combobox value={draft.send_by} onChange={(v) => set({ send_by: v as Settings['send_by'] })} options={[
            { value: 'link', label: 'Their own link, in the group they have now (free)' },
            { value: 'whatsapp', label: 'A WhatsApp message each, with buttons' },
            { value: 'sms', label: 'An SMS each, with their link' },
          ]} />
        </div>
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
          {TIMES.map((t) => (
            <div key={t.key} className="space-y-1">
              <Label htmlFor={t.key}>{t.label}</Label>
              <Input id={t.key} type="time" value={draft[t.key]} onChange={(e) => set({ [t.key]: e.target.value })} />
            </div>
          ))}
        </div>
        <div>
          {check('ask_again', 'Ask once more when there is no answer')}
          {check('confirm_on', 'Thank each vendor who answers on WhatsApp')}
          {check('saturdays', 'Ask on Saturdays too')}
          {check('slack_enabled', 'Post the list for the pickup scheduler in Slack')}
        </div>
        {draft.slack_enabled && (
          <div className="max-w-xs space-y-1">
            <Label htmlFor="pickup-channel">Slack channel id</Label>
            <Input id="pickup-channel" placeholder="C04GKNVFP2R" value={draft.slack_channel_id ?? ''} onChange={(e) => set({ slack_channel_id: e.target.value || null })} />
          </div>
        )}
        <div className="max-w-md space-y-1">
          <Label>Vendor Pickup in the DMS</Label>
          <Combobox value={draft.dms_mode} onChange={(v) => set({ dms_mode: v as Settings['dms_mode'] })} options={[
            { value: 'off', label: 'Off' },
            { value: 'practice', label: 'Practice: look everything up, write nothing' },
            { value: 'live', label: 'Write each checked pickup into the DMS' },
          ]} />
          <p className="text-sm text-muted-foreground">Check a pickup on the same day: the DMS takes only today&apos;s, and shows no way to correct one.</p>
          {settings.dms_note && <p className="text-sm text-destructive">{settings.dms_note}</p>}
        </div>
        <Button disabled={saving} onClick={() => save()}>Save</Button>
      </CardContent>
    </Card>
  );
}
