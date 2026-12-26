/** Vendors' parcels waiting for a DMS invoice, and COD kept back from a vendor. */

export interface ReadyVendor {
  vendor_name: string;
  parcels: number;
  amount: number;
  /** Its invoice usually comes on this weekday. */
  usual_today: boolean;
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

const round = (v: number) => Math.round(v * 100) / 100;

/** What the invoice for these parcels should come to. The DMS has the last word on it. */
export function estimate(parcels: ReadyParcel[], bank: number, hold: number) {
  const sum = (key: 'cod' | 'pickup' | 'delivery') => round(parcels.reduce((s, p) => s + Number(p[key] || 0), 0));
  const cod = sum('cod');
  const charges = round(sum('pickup') + sum('delivery'));
  const payable = round(cod - charges - bank);
  return { cod, charges, payable, pays: payable > 0, toPay: round(Math.max(0, payable) - hold) };
}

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
