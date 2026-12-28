/** Vendor pickups: the day's answers and riders. Kept out of the pages so the wording can be tested. */

export type Slot = 'morning' | 'afternoon';
export type AskStatus = 'waiting' | 'yes' | 'no' | 'unclear' | 'silent';
export type DmsState = 'would' | 'sending' | 'done' | 'person';
export type PickupStatus = 'scheduled' | 'picked' | 'missed' | 'cancelled';

export interface Ask {
  id: string;
  vendor_id: string;
  vendor: string | null;
  status: AskStatus;
  slots: Slot[];
  answer: string | null;
  answered_by: 'whatsapp' | 'link' | 'office' | 'standing' | null;
  asked_at: string | null;
  asked_again_at: string | null;
  answered_at: string | null;
  note: string | null;
}

export interface Pickup {
  id: string;
  vendor_id: string;
  vendor: string | null;
  slot: Slot;
  status: PickupStatus;
  rider_id: string | null;
  rider: string | null;
  rider_why: string | null;
  by_hand: boolean;
  expected: number | null;
  inside: number | null;
  outside: number | null;
  note: string | null;
  picked_at: string | null;
  verified_by: string | null;
  dms_state: DmsState | null;
  dms_note: string | null;
}

export const ASK_TEXT: Record<AskStatus, string> = {
  waiting: 'No answer yet',
  yes: 'Yes',
  no: 'No pickup',
  unclear: 'Read it',
  silent: 'No answer',
};

export const PICKUP_TEXT: Record<PickupStatus, string> = {
  scheduled: 'To pick up',
  picked: 'Picked up',
  missed: 'Not picked up',
  cancelled: 'Cancelled',
};

/** Where a checked pickup stands in the DMS. Nothing to say before the office has checked it. */
export function dmsText(p: Pickup): string | null {
  switch (p.dms_state) {
    case 'done': return 'In the DMS';
    case 'would': return 'Practice: ready for the DMS';
    case 'sending': return 'Going to the DMS';
    case 'person': return `Not settled in the DMS. ${p.dms_note ?? ''}`.trim();
    default: return null;
  }
}

/** Who has to act first: a person to read it, then nobody heard from, then settled ones. */
const ORDER: AskStatus[] = ['unclear', 'waiting', 'silent', 'yes', 'no'];

export function asksInOrder(asks: Ask[]): Ask[] {
  return [...asks].sort((a, b) =>
    ORDER.indexOf(a.status) - ORDER.indexOf(b.status) || (a.vendor ?? '').localeCompare(b.vendor ?? ''));
}

export function slotText(slots: Slot[]): string {
  return slots.length === 2 ? 'morning and afternoon' : slots[0] ?? '';
}

export interface RiderRound {
  key: string;
  name: string;
  pickups: Pickup[];
  left: number;
}

/** Each rider's round. Pickups with no rider come first, because somebody has to choose. */
export function rounds(pickups: Pickup[]): RiderRound[] {
  const by = new Map<string, RiderRound>();
  for (const p of pickups) {
    if (p.status === 'cancelled') continue;
    const key = p.rider_id ?? '';
    const round = by.get(key) ?? { key, name: p.rider ?? 'No rider yet', pickups: [], left: 0 };
    round.pickups.push(p);
    if (p.status === 'scheduled') round.left += 1;
    by.set(key, round);
  }
  const all = [...by.values()];
  all.forEach((r) => r.pickups.sort((a, b) =>
    b.slot.localeCompare(a.slot) || (a.vendor ?? '').localeCompare(b.vendor ?? '')));
  return all.sort((a, b) => Number(a.key !== '') - Number(b.key !== '') || a.name.localeCompare(b.name));
}

export function dayFigures(asks: Ask[], pickups: Pickup[]) {
  const on = pickups.filter((p) => p.status !== 'cancelled');
  return {
    pickups: on.length,
    noRider: on.filter((p) => !p.rider_id && p.status === 'scheduled').length,
    done: on.filter((p) => p.status === 'picked').length,
    parcels: on.reduce((n, p) => n + (p.inside ?? 0) + (p.outside ?? 0), 0),
    quiet: asks.filter((a) => a.status === 'waiting' || a.status === 'silent').length,
    toRead: asks.filter((a) => a.status === 'unclear').length,
  };
}
