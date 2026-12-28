import { formatDate } from '@/lib/utils';

/** Vendors' parcels waiting for a DMS invoice, and COD kept back from a vendor. */

export type DueState = 'late' | 'today' | 'likely' | 'later' | 'none';

export interface ReadyVendor {
  vendor_name: string;
  /** From the COD report, so parcels not verified yet count too. */
  parcels: number;
  amount: number;
  /** What the DMS would invoice, read for the vendors that are due. */
  verified: { parcels: number; cod: number; charges: number } | null;
  due: { state: DueState; on: string | null; last: string | null; days: string[]; every: number | null };
  last_parcel_on: string | null;
  /** No cashout is made for it, as chosen in the settings. */
  left_out: boolean;
}

export interface ReadyPayload {
  available: boolean;
  enabled: boolean;
  read_at: string | null;
  reading: boolean;
  note: string | null;
  banking_charge: number;
  /** Today on the company's clock. */
  today: string;
  learnt_at: string | null;
  vendors: ReadyVendor[];
  unsure: { vendor_name: string; parcels: number; at: string }[];
}

export interface ReadyParcel {
  number: string;
  customer: string;
  address: string;
  cod: number;
  pickup: number;
  delivery: number;
}

/** A cancelled or return invoice the DMS calls Unpaid. */
export interface CancelledInvoice {
  number: string;
  issued_on: string;
  parcels: number;
  charge: number;
  /** From the day of the last cashout with a cancellation charge or before, so it may be taken off already. */
  earlier: boolean;
}

/** `null` when the DMS could not show them. */
export type CancelledPayload = { rows: CancelledInvoice[]; taken_on: string | null } | null;

export interface MadeInvoice {
  state: 'made' | 'refused' | 'unsure';
  number: string | null;
  invoice: { cod: number; total: number; parcels: number } | null;
  cashout: { id: string; invoice_no?: string | null; cashout_amount: number | string } | null;
  message: string | null;
}

export interface Hold {
  id: string;
  vendor_name: string;
  amount: number;
  reason: string;
  reference_no: string | null;
  held_on: string;
  state: 'held' | 'released' | 'cancelled';
  cashout_no: string | null;
  release_no: string | null;
  can_cancel: boolean;
}

export interface HoldsPayload {
  held: Hold[];
  total: number;
  ended: Hold[];
}

export type DueFilter = 'now' | 'all' | DueState;

export const isDue = (v: ReadyVendor, kind: DueFilter) => kind === 'all' || v.due.state === kind || (kind === 'now' && ['late', 'today', 'likely'].includes(v.due.state));

/** The menu: what is due now, everything, then each kind there is, with how many. */
export function readyChoices(rows: ReadyVendor[]): { value: DueFilter; label: string }[] {
  const all: [DueFilter, string][] = [['now', 'Due now'], ['late', 'Late'], ['today', 'Due today'], ['likely', 'Likely due'], ['later', 'Due later'], ['none', 'No usual day'], ['all', 'All']];
  return all.map(([value, name]) => ({ value, name, n: rows.filter((v) => isDue(v, value)).length }))
    .filter((c) => c.n > 0 || c.value === 'all').map((c) => ({ value: c.value, label: `${c.name} (${c.n})` }));
}

/** The rows for a due kind, a vendor and the parcel dates. A vendor whose last parcel is older than From has none in them. */
export function readyRows(rows: ReadyVendor[], kind: DueFilter, vendor: string, from: string): ReadyVendor[] {
  return rows.filter((v) => (vendor === 'all' ? isDue(v, kind) : v.vendor_name === vendor)
    && (!from || !v.last_parcel_on || v.last_parcel_on >= from));
}

const days = (d: string[]) => (d.length >= 6 ? 'every day' : d.map((x) => x.slice(0, 3)).join(', '));

/** Why a vendor is due when it is. */
export function dueReason(due: ReadyVendor['due']): string {
  if (due.days.length) return `Usually ${days(due.days)}`;
  if (due.every) return `About every ${some(due.every, 'day')}`;
  return 'No usual day';
}

/** When a parcel was created, or that the DMS is still being asked. */
export function createdText(dates: Record<string, string> | null, number: string): string {
  if (!dates) return 'Finding its date';
  return dates[number] ? `Created ${formatDate(dates[number])}` : 'Date not found';
}

/** By the day each was created, oldest first. Those without a day come last, and one day keeps the DMS's own order. */
export function oldestFirst(parcels: ReadyParcel[], dates: Record<string, string> | null): ReadyParcel[] {
  const day = (p: ReadyParcel) => dates?.[p.number] || '9999';
  return [...parcels].sort((a, b) => (day(a) < day(b) ? -1 : day(a) > day(b) ? 1 : 0));
}

const round = (v: number) => Math.round(v * 100) / 100;

/** What the invoice for these parcels should come to. The DMS has the last word on it. */
export function estimate(parcels: ReadyParcel[], bank: number, hold: number, cancelled = 0) {
  const sum = (key: 'cod' | 'pickup' | 'delivery') => round(parcels.reduce((s, p) => s + Number(p[key] || 0), 0));
  const cod = sum('cod');
  const charges = round(sum('pickup') + sum('delivery'));
  const payable = round(cod - charges - bank);
  const left = round(payable - cancelled);
  return { cod, charges, payable, pays: payable > 0, left, toPay: round(Math.max(0, left) - hold) };
}

export const chargeOf = (rows: CancelledInvoice[]) => round(rows.reduce((s, r) => s + Number(r.charge || 0), 0));

/** What is wrong with a hold, or null. An empty amount is no hold. */
export function holdProblem(amount: string, reason: string, most: number): string | null {
  if (amount.trim() === '') return null;
  const n = Number(amount);
  if (!(n > 0)) return 'Write how much to hold';
  if (n >= most) return 'Hold less than this payment. To hold all of it, leave the cashout waiting';
  return reason.trim() === '' ? 'Say why it is held' : null;
}

/** "3 parcels", "1 parcel". */
export const some = (n: number, one: string, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;
