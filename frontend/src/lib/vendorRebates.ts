/** Plain helpers for the Vendor Rebates page, kept out of it so the wording and the checks can be tested. */

export type Unit = 'parcel' | 'percent';
export interface Step { from: number; rate: number }
export interface Rate { unit: Unit; rate: number }

export interface RebateRow {
  key: string;
  vendor: string;
  parcels: number;
  charges: number;
  average: number;
  inside: number | null;
  outside: number | null;
  invoices: { number: string; issued_on: string; parcels: number; charges: number }[];
  unit: Unit;
  rate: number;
  own: Rate | null;
  capped: boolean;
  next: (Step & { more: number }) | null;
  rebate: number;
  kept: number;
  state: 'open' | 'approved' | 'given';
  id: string | null;
  approved_by: string | null;
  given_on: string | null;
  given_note: string | null;
  since: { parcels: number; charges: number } | null;
}

export interface RebateBook {
  on: boolean;
  setting: { unit: Unit; steps: Step[]; version: number };
  month: string;
  over: boolean;
  whole: boolean;
  reading: { read_at: string | null; problem: string | null; waiting: boolean };
  months: { month: string; read: boolean }[];
  rows: RebateRow[];
  totals: { vendors: number; with_rebate: number; parcels: number; charges: number; rebate: number; kept: number; open: number; approved: number; given: number };
  changes: { vendor_name: string | null; was: string; now: string; changed_by: string; changed_in: 'accounting' | 'marketing'; at: string }[];
}

/** "December 2026" */
export const monthName = (month: string) => new Date(`${month}-15T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

const plain = (n: number) => String(Math.round(n * 100) / 100);

/** "Rs 10 a parcel", "5% of charges" or "No rebate" */
export const rateWords = (r: Rate) => (r.rate === 0 ? 'No rebate' : r.unit === 'percent' ? `${plain(r.rate)}% of charges` : `Rs ${plain(r.rate)} a parcel`);

/** "From 1,000 parcels" */
export const stepWords = (from: number) => `From ${from.toLocaleString('en-IN')} ${from === 1 ? 'parcel' : 'parcels'}`;

export interface Draft { from: string; rate: string }
export const draftOf = (steps: Step[]): Draft[] => steps.map((s) => ({ from: String(s.from), rate: plain(s.rate) }));

/** What the form would save, or why it can't. Empty lines are left out. */
export function stepsOf(draft: Draft[], unit: Unit): { steps: Step[]; wrong: string | null } {
  const lines = draft.filter((d) => d.from.trim() !== '' || d.rate.trim() !== '');
  const steps = lines.map((d) => ({ from: Number(d.from), rate: Number(d.rate) })).sort((a, b) => a.from - b.from);
  const bad = (d: Draft) => d.from.trim() === '' || d.rate.trim() === '' || !Number.isInteger(Number(d.from)) || Number(d.from) < 1 || !(Number(d.rate) >= 0);
  const wrong = lines.some(bad) ? 'Each line needs a number of parcels and an amount.'
    : new Set(steps.map((s) => s.from)).size < steps.length ? 'Two lines start at the same number of parcels.'
    : unit === 'percent' && steps.some((s) => s.rate > 100) ? 'A percentage can be 100 at most.'
    : unit === 'parcel' && steps.some((s) => s.rate > 1000) ? 'That is more than a parcel costs to deliver.' : null;
  return { steps, wrong };
}

export type Show = 'all' | 'open' | 'approved' | 'given';
export const shown = (rows: RebateRow[], show: Show, q: string) =>
  rows.filter((r) => (show === 'all' || (r.state === show && (show !== 'open' || r.rebate > 0))) && r.vendor.toLowerCase().includes(q.trim().toLowerCase()));

/** Why nothing can be approved yet, or null. */
export function notYet(b: Pick<RebateBook, 'over' | 'whole' | 'month'>): string | null {
  if (!b.over) return `${monthName(b.month)} is still running, so these figures grow. It can be approved once the month is over.`;
  return b.whole ? null : `The DMS hasn't been read since ${monthName(b.month)} ended. Press Read now before you approve.`;
}

/** "40 more parcels for Rs 10 a parcel" */
export const nextWords = (r: RebateRow) => (r.next ? `${r.next.more.toLocaleString('en-IN')} more ${r.next.more === 1 ? 'parcel' : 'parcels'} for ${rateWords({ unit: r.unit, rate: r.next.rate })}` : null);
