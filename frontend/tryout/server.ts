/**
 * A made-up accounting server that lives in the page, for trying the pickup
 * screens. It follows PickupController, PickupDay, RiderPicker and PickupsToDms.
 * Every name is invented. Nothing is saved and nothing leaves the page.
 */
import type { Ask, Pickup, Slot } from '@/lib/pickups';

interface Rider { id: string; name: string; away: boolean }
interface Vendor { id: string; name: string; ask: 'ask' | 'always' | 'never'; slot: Slot; rider_id: string | null; backup_id: string | null; area_id: string | null }
interface Area { id: string; name: string; delivers: string[]; rider_id: string | null; backup_id: string | null }
export interface DmsRow { id: string; vendor: string; slot: Slot; rider: string; inside: number; outside: number; written: boolean }
type Flag = 'picked' | 'corrected' | 'missed' | 'checked' | 'dms' | 'away';

const now = () => new Date().toISOString();
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kathmandu' }).format(new Date());
export const COMPANY = 'sample';
export const OFFICE = 'Sample Admin';

function fresh() {
  const riders: Rider[] = [['asha', 'Asha'], ['bina', 'Bina'], ['chet', 'Chet']].map(([id, name]) => ({ id, name, away: false }));
  const areas: Area[] = [
    { id: 'north', name: 'North side', delivers: ['Bina'], rider_id: 'bina', backup_id: 'chet' },
    { id: 'south', name: 'South side', delivers: ['Chet'], rider_id: 'chet', backup_id: 'asha' },
  ];
  const v = (id: string, name: string, rider_id: string | null, backup_id: string | null, area_id: string | null, slot: Slot = 'morning'): Vendor =>
    ({ id, name, ask: 'ask', slot, rider_id, backup_id, area_id });
  const vendors = [
    v('shoes', 'Sample Shoes', 'asha', 'bina', 'north'), v('toys', 'Test Toys', 'asha', 'chet', 'south', 'afternoon'),
    v('books', 'Example Books', 'bina', 'asha', 'north'), v('tea', 'Trial Tea House', 'chet', 'bina', 'south'),
    v('plants', 'Pretend Plants', null, null, 'south'), v('bags', 'Demo Bags', null, null, null),
  ];
  const asks: Ask[] = vendors.map((x) => ({
    id: `ask-${x.id}`, vendor_id: x.id, vendor: x.name, status: 'waiting', slots: [], answer: null, answered_by: null,
    asked_at: now(), asked_again_at: null, answered_at: null, note: null,
  }));
  return {
    riders, areas, vendors, asks, pickups: [] as Pickup[], dms: [] as DmsRow[], flags: {} as Partial<Record<Flag, boolean>>, next: 1,
    settings: {
      enabled: true, send_by: 'link', ask_again: true, confirm_on: true, saturdays: false, ask_at: '07:30', again_at: '09:00', list_at: '10:00',
      close_at: '17:30', slack_enabled: false, slack_channel_id: null as string | null, last_note: null as string | null,
      dms_mode: 'practice' as 'off' | 'practice' | 'live', dms_note: null as string | null, messages_mode: 'practice',
    },
  };
}
export type Db = ReturnType<typeof fresh>;
export let db: Db = fresh();

type Side = 'rider' | 'office' | 'vendor' | 'outside';
const listeners = new Set<(side: Side) => void>();
export const onChange = (f: (side: Side) => void) => { listeners.add(f); return () => { listeners.delete(f); }; };
const changed = (side: Side) => listeners.forEach((f) => f(side));

class No extends Error { response: { status: number; data: { message: string } }; constructor(message: string, status = 422) { super(message); this.response = { status, data: { message } }; } }
const must = (ok: unknown, message: string, status = 422): asserts ok => { if (!ok) throw new No(message, status); };
const find = <T extends { id: string }>(all: T[], id: string): T => { const x = all.find((a) => a.id === id); must(x, 'Not found.', 404); return x; };

/* ---- RiderPicker ---- */
function pick(v: Vendor): { rider: string | null; why: string } {
  const area = db.areas.find((a) => a.id === v.area_id);
  const steps: [(string | null)[], string][] = [[[v.rider_id], 'Usual rider for this vendor'], [[v.backup_id], 'Backup for this vendor']];
  if (area) {
    steps.push([[area.rider_id], `Pickup rider for ${area.name}`], [[area.backup_id], `Backup for ${area.name}`],
      [area.delivers.map((n) => db.riders.find((r) => r.name === n)?.id ?? null), `Delivers in ${area.name}`]);
  }
  const missed = new Map<string, string>();
  const because = () => {
    const names = [...missed.values()];
    const last = names.pop();
    return !last ? '' : names.length === 0 ? `, because ${last} is away` : `, because ${names.join(', ')} and ${last} are away`;
  };
  for (const [ids, why] of steps) {
    const riders = ids.flatMap((id) => db.riders.filter((r) => r.id === id));
    riders.filter((r) => r.away).forEach((r) => missed.set(r.id, r.name));
    const here = riders.find((r) => !r.away);
    if (here) return { rider: here.id, why: why + because() };
  }
  return { rider: null, why: missed.size === 0 ? 'No rider is set for this vendor or its area' : `Nobody is left${because()}` };
}

/* ---- PickupDay ---- */
function place(p: Pickup) {
  const chosen = pick(find(db.vendors, p.vendor_id));
  Object.assign(p, { rider_id: chosen.rider, rider: db.riders.find((r) => r.id === chosen.rider)?.name ?? null, rider_why: chosen.why });
}

function answer(vendorId: string, said: { answer: 'yes' | 'no'; slots?: Slot[]; parcels?: number }, by: Ask['answered_by'], words: string | null = null) {
  const v = find(db.vendors, vendorId);
  const ask = db.asks.find((a) => a.vendor_id === vendorId)!;
  const slots = said.answer === 'yes' ? (said.slots?.length ? said.slots : [v.slot]) : [];
  Object.assign(ask, { status: said.answer, slots, answer: words, answered_by: by, answered_at: now() });
  const have = db.pickups.filter((p) => p.vendor_id === vendorId);
  have.filter((p) => p.status === 'scheduled' && !slots.includes(p.slot)).forEach((p) => { p.status = 'cancelled'; p.note = 'The answer changed.'; });
  for (const slot of slots) {
    let p = have.find((x) => x.slot === slot);
    if (p && p.status !== 'cancelled') { if (said.parcels) p.expected = said.parcels; continue; }
    if (!p) {
      p = { id: `p${db.next++}`, vendor_id: v.id, vendor: v.name, slot, status: 'scheduled', rider_id: null, rider: null, rider_why: null, by_hand: false,
        expected: null, inside: null, outside: null, note: null, picked_at: null, verified_by: null, dms_state: null, dms_note: null };
      db.pickups.push(p);
    }
    Object.assign(p, { status: 'scheduled', by_hand: false, expected: said.parcels ?? null, note: null });
    place(p);
  }
}

export function setAway(id: string, away: boolean) {
  find(db.riders, id).away = away;
  if (away) db.flags.away = true;
  db.pickups.filter((p) => p.status === 'scheduled' && !p.by_hand && (!p.rider_id || find(db.riders, p.rider_id).away)).forEach(place);
  changed('outside');
}

/* ---- PickupsToDms: every ten minutes in the app, a moment later here ---- */
export function runDms() {
  if (db.settings.dms_mode === 'off') return;
  const live = db.settings.dms_mode === 'live';
  const due = db.pickups.filter((p) => p.status === 'picked' && p.verified_by && (p.dms_state === null || (live && p.dms_state === 'would')));
  if (due.length === 0) return;
  for (const p of due) {
    if (!p.rider_id) { p.dms_state = 'person'; p.dms_note = 'No rider is written on this pickup.'; continue; }
    p.dms_state = live ? 'done' : 'would';
    db.dms = db.dms.filter((r) => r.id !== p.id);
    db.dms.push({ id: p.id, vendor: p.vendor ?? '', slot: p.slot, rider: p.rider ?? '', inside: p.inside ?? 0, outside: p.outside ?? 0, written: live });
    db.flags.dms = true;
  }
  changed('outside');
}
const DMS_WAIT = 900;

/* ---- PickupController ---- */
type Body = Record<string, any>;
const day = () => ({ date: today, today, settings: { ...db.settings }, riders: db.riders, asks: db.asks, pickups: db.pickups });
const vendorRow = (v: Vendor) => ({ ...v, has_phone: true, link: `https://example.com/pickup/${v.id}` });
const riderRow = (p: Pickup) => ({ id: p.id, vendor: p.vendor, phone: '0000000000', slot: p.slot, status: p.status, expected: p.expected,
  inside: p.inside, outside: p.outside, note: p.note, checked: p.verified_by !== null });
const shop = (v: Vendor) => { const a = db.asks.find((x) => x.vendor_id === v.id)!; return { vendor: v.name, day: today, open: true, answer: a.answered_at ? a.status : null, slots: a.slots, parcels: null }; };

function result(p: Pickup, data: Body) {
  for (const k of ['inside', 'outside'] as const) must(data[k] == null || (Number.isInteger(data[k]) && data[k] >= 0 && data[k] <= 999), `The ${k} field must be between 0 and 999.`);
  must((data.note ?? '').length <= 300, 'The note field must not be greater than 300 characters.');
  const status = data.status ?? p.status;
  const n = { inside: 'inside' in data ? data.inside : p.inside, outside: 'outside' in data ? data.outside : p.outside };
  if (status !== p.status) must(status !== 'picked' || (n.inside ?? 0) + (n.outside ?? 0) > 0, 'Write how many parcels, inside and outside the valley.');
  Object.assign(p, n, { status, note: 'note' in data ? data.note : p.note, picked_at: status === 'picked' ? p.picked_at ?? now() : null });
}

/** Which rider holds the phone on the page. In the app this is whoever signed in. */
export const phone = { rider: 'asha' };

function handle(method: 'GET' | 'PUT' | 'POST', path: string, body: Body = {}): unknown {
  const at = (re: RegExp) => path.match(re);
  const base = `/companies/${COMPANY}/`;
  let m: RegExpMatchArray | null;
  if (path === '/rider/pickups') {
    return { pickups: db.pickups.filter((p) => p.rider_id === phone.rider && p.status !== 'cancelled').sort((a, b) => b.slot.localeCompare(a.slot)).map(riderRow) };
  }
  if ((m = at(/^\/rider\/pickups\/(.+)$/))) {
    const p = db.pickups.find((x) => x.id === m![1] && x.rider_id === phone.rider);
    must(p, 'Not found.', 404);
    must(!p.verified_by, 'The office has checked this one already.');
    must(p.status !== 'cancelled', 'This pickup was cancelled.');
    const before = p.status;
    result(p, body);
    db.flags[p.status === 'missed' ? 'missed' : before === 'scheduled' ? 'picked' : 'corrected'] = true;
    changed('rider');
    return riderRow(p);
  }
  if ((m = at(/^\/pickup-answer\/(.+)$/))) {
    const v = find(db.vendors, m[1]);
    if (method === 'POST') { answer(v.id, body as any, 'link'); changed('vendor'); }
    return shop(v);
  }
  must(path.startsWith(base), 'Not in this test.', 404);
  const rest = path.slice(base.length);
  if (rest === 'my-features') return { modules: { dms_sync: ['view', 'add', 'edit'] }, is_super_admin: false, company_role: 'company_admin' };
  if (rest === 'pickups') return body.date && body.date !== today ? { ...day(), date: body.date, asks: [], pickups: [] } : day();
  if (rest === 'pickups/setup') return { vendors: db.vendors.map(vendorRow), areas: db.areas };
  if (rest === 'pickups/settings') {
    const s = { ...db.settings, ...body };
    must('06:00' <= s.ask_at && s.ask_at < s.again_at && s.again_at <= s.list_at && s.list_at < s.close_at && s.close_at <= '18:00',
      'The times go in order between 6 AM and 6 PM: first message, second message, list, closing.');
    must(!s.slack_enabled, 'Slack is not in this test.');
    must(!s.enabled || s.send_by === 'link', 'Messages are not in this test. Keep "Their own link".');
    db.settings = s;
    setTimeout(runDms, DMS_WAIT);
    return { ...db.settings };
  }
  if (rest === 'pickups/paste') {
    let set = 0; const problems: string[] = [];
    const same = (a: string, b: string) => a.trim().toLowerCase() === b.trim().toLowerCase();
    for (const line of String(body.text).trim().split(/\r?\n/)) {
      const [name, rider = '', backup = '', area = ''] = line.split(line.includes('\t') ? '\t' : ',').map((c) => c.trim());
      if (!name) continue;
      const v = db.vendors.find((x) => same(x.name, name)); const wrong = v ? [] : ['no vendor with this name']; const change: Partial<Vendor> = {};
      const look = (typed: string, all: { id: string; name: string }[], field: 'rider_id' | 'backup_id' | 'area_id', what: string) => {
        if (!typed) return; const f = all.find((x) => same(x.name, typed)); f ? change[field] = f.id : wrong.push(`"${typed}" is not one ${what}`);
      };
      look(rider, db.riders, 'rider_id', 'rider'); look(backup, db.riders, 'backup_id', 'rider'); look(area, db.areas, 'area_id', 'area');
      if (!wrong.length && !Object.keys(change).length) wrong.push('no rider, backup or area');
      if (wrong.length) { problems.push(`${name}: ${wrong.join(', ')}.`); continue; }
      Object.assign(v!, change); set++;
    }
    return { set, problems };
  }
  const riderRules = (x: { rider_id: string | null; backup_id: string | null }) => must(!body.backup_id || body.backup_id !== (body.rider_id ?? null) , 'The backup id field and rider id must be different.') ?? x;
  if ((m = rest.match(/^pickups\/vendors\/(.+)$/))) { const v = find(db.vendors, m[1]); riderRules(v); return vendorRow(Object.assign(v, body)); }
  if ((m = rest.match(/^pickups\/areas\/(.+)$/))) { const a = find(db.areas, m[1]); riderRules(a); Object.assign(a, body); return { id: a.id, rider_id: a.rider_id, backup_id: a.backup_id }; }
  if ((m = rest.match(/^pickups\/answers\/(.+)$/))) { answer(m[1], body as any, 'office'); changed('office'); return day(); }
  if ((m = rest.match(/^pickups\/(.+)$/))) {
    const p = find(db.pickups, m[1]);
    if ('rider_id' in body) {
      Object.assign(p, body.rider_id === null ? { rider_id: null, rider: null, by_hand: false, rider_why: 'Handed back' }
        : { rider_id: body.rider_id, rider: find(db.riders, body.rider_id).name, by_hand: true, rider_why: `Picked by ${OFFICE}` });
    }
    if ('verified' in body) {
      must(!body.verified || p.status === 'picked', 'Only a pickup that was done can be checked.');
      p.verified_by = body.verified ? OFFICE : null;
      if (body.verified) { db.flags.checked = true; setTimeout(runDms, DMS_WAIT); }
    }
    changed('office');
    return p;
  }
  throw new No('Not in this test.', 404);
}

const send = async (method: 'GET' | 'PUT' | 'POST', path: string, body?: Body) => ({ data: JSON.parse(JSON.stringify(handle(method, path, body))) });
export const server = {
  get: (path: string, config?: { params?: Body }) => send('GET', path, config?.params),
  put: (path: string, body?: Body) => send('PUT', path, body),
  post: (path: string, body?: Body) => send('POST', path, body),
};

/** The morning's answers that are in already when the page opens. */
function seed() {
  answer('shoes', { answer: 'yes', slots: ['morning'], parcels: 6 }, 'whatsapp', 'yes morning 6 parcels');
  answer('toys', { answer: 'yes', slots: ['afternoon'] }, 'link');
  answer('books', { answer: 'yes', slots: ['morning', 'afternoon'] }, 'whatsapp', 'dubai');
  answer('tea', { answer: 'no' }, 'whatsapp', 'aaja chaina');
  Object.assign(db.asks.find((a) => a.vendor_id === 'plants')!, { status: 'unclear', answer: 'ok dai', answered_by: 'whatsapp', answered_at: now() });
}
export function reset() { db = fresh(); seed(); changed('outside'); }
export function restore(old: Db) { db = old; }
seed();
