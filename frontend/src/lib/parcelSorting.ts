/**
 * Plain helpers for parcel sorting: rider areas, the sorted list, leave cover.
 * Kept out of the pages so the wording and the order can be tested.
 */

export interface DeliveryArea {
  id: string;
  name: string;
  places: string[];
  cover_area_ids: string[];
  riders: string[];
}

export interface RiderPlaces {
  parcels: number;
  places: { place: string; parcels: number }[];
}

export type SortResult = 'home' | 'cover' | 'wait' | 'person';

export interface SortedParcel {
  id: string;
  tracking: string;
  dms_status: string | null;
  vendor_name: string | null;
  customer_name: string | null;
  customer_phone: string | null;
  customer_address: string | null;
  amount: string | null;
  booked_on: string | null;
  area: string | null;
  staff_id: string | null;
  rider: string | null;
  result: SortResult;
  reason: string;
  sureness: number;
  days_waited: number;
  chosen: boolean;
  is_open: boolean;
  call_result: CallResult | null;
  call_note: string | null;
}

export type CallResult = 'will_receive' | 'no_answer' | 'call_later' | 'wrong_number' | 'refused';

export const CALL_LABELS: Record<CallResult, string> = {
  will_receive: 'Will receive',
  no_answer: 'No answer',
  call_later: 'Call later',
  wrong_number: 'Wrong number',
  refused: 'Refused',
};

export const RESULT_LABELS: Record<SortResult, string> = {
  home: 'Own area',
  cover: 'Cover',
  wait: 'Waits a day',
  person: 'Pick a rider',
};

const title = (s: string) => s.replace(/(^|\s)\S/g, (c) => c.toUpperCase());

/** "Suryabinayak, Balkot, Naya Thimi": an area named after where the rider goes most. */
export function suggestedAreaName(r: RiderPlaces | undefined): string {
  return (r?.places ?? []).slice(0, 3).map((p) => title(p.place)).join(', ');
}

/** "Suryabinayak 64, Balkot 52, from 425 parcels" */
export function placesLine(r: RiderPlaces | undefined): string {
  if (!r || r.places.length === 0) return '';
  return `${r.places.map((p) => `${title(p.place)} ${p.parcels}`).join(', ')}, from ${r.parcels} parcels`;
}

export interface RiderLoad {
  key: string;
  name: string;
  total: number;
  cover: number;
}

/** How many each rider has, fullest first. Parcels nobody has are not a rider. */
export function loads(parcels: SortedParcel[]): RiderLoad[] {
  const by = new Map<string, RiderLoad>();
  for (const p of parcels) {
    if (!p.staff_id) continue;
    const row = by.get(p.staff_id) ?? { key: p.staff_id, name: p.rider ?? 'Unknown', total: 0, cover: 0 };
    row.total += 1;
    if (p.result === 'cover') row.cover += 1;
    by.set(p.staff_id, row);
  }
  return [...by.values()].sort((a, b) => b.total - a.total || a.name.localeCompare(b.name));
}

export interface LeaveCover {
  has_area: boolean;
  area?: string;
  usual?: number;
  holding?: number;
  days?: {
    date: string;
    away: string[];
    covers: { name: string; takes: number }[];
    waits: number;
    verdict: 'ok' | 'short' | 'none';
  }[];
}

/** One day of a leave, in a sentence for whoever decides it. */
export function coverLine(day: NonNullable<LeaveCover['days']>[number]): string {
  const covers = day.covers.map((c) => `${c.name} takes ${c.takes}`).join(', ');
  const also = day.away.length ? ` Also away: ${day.away.join(', ')}.` : '';
  if (day.verdict === 'none' && day.waits > 0) return `Nobody can cover, so about ${day.waits} parcels wait a day.${also}`;
  if (day.verdict === 'short') return `${covers}. About ${day.waits} parcels wait a day.${also}`;
  return covers ? `${covers}. Nothing waits.${also}` : `No parcels need cover.${also}`;
}

/** The covers in order, after one box is changed. Clearing a box moves the rest up. */
export function coversAfterPick(covers: string[], place: number, id: string): string[] {
  const next = [...covers];
  if (id === 'auto') next.splice(place, 1);
  else next[place] = id;
  return next;
}
