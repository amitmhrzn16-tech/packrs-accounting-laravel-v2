/** Plain helpers for the Vendor Rebates page, kept out of it so the wording and the checks can be tested. */

/** Rs a parcel, percent of its charge, or a fixed delivery rate: what a parcel costs the vendor in the end, and what it was charged above that comes back. */
export type Unit = 'parcel' | 'percent' | 'fixed';
export const UNITS: [Unit, string][] = [['parcel', 'Rs a parcel'], ['percent', '% of delivery charges'], ['fixed', 'Fixed delivery rate']];
export type Kind = 'inside' | 'branch' | 'home';
export type Rates = Record<Kind, number>;
/** From this many delivered parcels in the month, these amounts for all of them. */
export type Step = Rates & { from: number };
/** A set of amounts: the standard ones, or a vendor's own. The first step has the minimum for a month. */
export interface Amounts { unit: Unit; steps: Step[] }

export const KINDS: [Kind, string][] = [['inside', 'Inside valley'], ['branch', 'NCM branch'], ['home', 'NCM home']];

export interface RebateRow {
  key: string;
  vendor: string;
  parcels: number;
  charges: number;
  average: number;
  split: Record<Kind, { parcels: number; charges: number; rate: number; rebate: number }>;
  invoices: { number: string; issued_on: string; parcels: number; inside: number; outside: number; paid: boolean }[];
  unit: Unit;
  minimum: number | null;
  active: boolean;
  next: (Step & { more: number }) | null;
  own: Amounts | null;
  capped: boolean;
  /** Parcels charged less than the fixed rate. */
  below: number;
  rebate: number;
  kept: number;
  /** Every parcel was looked at, so the figures are whole. */
  ready: boolean;
  reading: { of: number; read: number; back: number; missing: number; failed: number };
  state: 'open' | 'approved' | 'given';
  id: string | null;
  approved_by: string | null;
  given_on: string | null;
  given_note: string | null;
  since: { parcels: number; was: number } | null;
}

export interface Chosen { key: string; vendor: string; own: Amounts | null }
export interface Other { vendor: string; parcels: number }

export interface RebateBook {
  on: boolean;
  setting: Amounts & { minimum: number | null; version: number };
  month: string;
  over: boolean;
  whole: boolean;
  reading: { read_at: string | null; problem: string | null; waiting: boolean };
  months: { month: string; read: boolean }[];
  chosen: Chosen[];
  others: Other[];
  rows: RebateRow[];
  totals: { vendors: number; with_rebate: number; parcels: number; reading: number; charges: number; rebate: number; kept: number; open: number; approved: number; given: number };
  changes: { vendor_name: string | null; was: string; now: string; changed_by: string; changed_in: 'accounting' | 'marketing'; at: string }[];
}

/** "December 2026" */
export const monthName = (month: string) => new Date(`${month}-15T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

const plain = (n: number) => String(Math.round(n * 100) / 100);

const count = (n: number) => n.toLocaleString('en-IN');
const parcels = (n: number) => `${count(n)} ${n === 1 ? 'parcel' : 'parcels'}`;
const amount = (unit: Unit, n: number) => (unit === 'percent' ? `${plain(n)}%` : `Rs ${plain(n)}`);

/** "Inside valley Rs 5, NCM branch Rs 10, NCM home Rs 20", or one amount when all three are the same */
export function rateWords(unit: Unit, r: Rates): string {
  if (KINDS.every(([k]) => r[k] === 0)) return 'No rebate';
  if (unit === 'fixed') return r.inside === r.branch && r.branch === r.home ? `Fixed rate Rs ${plain(r.inside)}` : `Fixed rates: ${KINDS.map(([k, name]) => `${name} ${r[k] > 0 ? amount(unit, r[k]) : 'none'}`).join(', ')}`;
  if (r.inside === r.branch && r.branch === r.home) return unit === 'percent' ? `${plain(r.inside)}% of charges` : `Rs ${plain(r.inside)} a parcel`;
  return KINDS.map(([k, name]) => `${name} ${amount(unit, r[k])}`).join(', ');
}

/** A rate beside its parcels: "Rs 10", "5%", or "Rs 100 fixed" */
export const rateOf = (unit: Unit, n: number) => (unit !== 'fixed' ? amount(unit, n) : n > 0 ? `${amount(unit, n)} fixed` : 'None');

export const ratesOf = (r: RebateRow): Rates => ({ inside: r.split.inside.rate, branch: r.split.branch.rate, home: r.split.home.rate });
/** "From 300 parcels a month: Inside valley Rs 5, NCM branch Rs 10, NCM home Rs 20", a line for each step */
export const stepWords = (a: Amounts) => a.steps.map((s) => `From ${parcels(s.from)} a month: ${rateWords(a.unit, s)}`);

export type Draft = Record<Kind | 'from', string>;
export const emptyDraft = (from = ''): Draft => ({ from, inside: '', branch: '', home: '' });
export const draftOf = (steps: Step[]): Draft[] => steps.map((s) => ({ from: String(s.from), inside: plain(s.inside), branch: plain(s.branch), home: plain(s.home) }));

const isCount = (t: string) => /^\s*\d+\s*$/.test(t) && Number(t) >= 1;

/** The three amounts as numbers, or why they can't be saved. */
export function amountsOf(d: Draft, unit: Unit): { rates: Rates | null; wrong: string | null } {
  const n = KINDS.map(([k]) => (d[k].trim() === '' ? NaN : Number(d[k])));
  if (n.some((x) => !(x >= 0))) return { rates: null, wrong: unit === 'fixed' ? 'Type all three fixed rates, and 0 where there is none.' : 'Type all three rates, and 0 where there is none.' };
  if (unit === 'percent' && n.some((x) => x > 100)) return { rates: null, wrong: 'A percentage can be 100 at most.' };
  if (unit !== 'percent' && n.some((x) => x > 1000)) return { rates: null, wrong: 'That is more than a parcel costs to deliver.' };
  return { rates: { inside: n[0], branch: n[1], home: n[2] }, wrong: null };
}

/** What the form would save, or why it can't. The first line has the month's minimum; the others are for bigger months. */
export function stepsOf(draft: Draft[], unit: Unit): { steps: Step[]; wrong: string | null } {
  const [first, ...more] = draft;
  const lines = [first, ...more.filter((d) => Object.values(d).some((v) => v.trim() !== ''))];
  const no = (wrong: string) => ({ steps: [], wrong });
  if (!isCount(first.from)) return no('Type how many parcels a month a vendor needs, 1 or more.');
  const steps: Step[] = [];
  for (const d of lines) {
    if (!isCount(d.from)) return no('Each line for bigger months needs a number of parcels.');
    const { rates, wrong } = amountsOf(d, unit);
    if (!rates) return no(wrong!);
    steps.push({ from: Number(d.from), ...rates });
  }
  if (steps.slice(1).some((s) => s.from <= steps[0].from)) return no('A line for bigger months has to start above the minimum.');
  if (new Set(steps.map((s) => s.from)).size < steps.length) return no('Two lines start at the same number of parcels.');
  return { steps: steps.sort((a, b) => a.from - b.from), wrong: null };
}

export const sameSteps = (a: Step[], b: Step[]) => {
  const flat = (x: Step[]) => JSON.stringify(x.map((s) => [s.from, s.inside, s.branch, s.home]));
  return flat(a) === flat(b);
};

/** The vendors to offer for what was typed: names that begin with it first. Those with most parcels already come first. */
export function matches(others: Other[], q: string, most = 6): Other[] {
  const typed = q.trim().toLowerCase();
  if (typed === '') return [];
  const at = (o: Other) => o.vendor.toLowerCase().indexOf(typed);
  return others.filter((o) => at(o) >= 0).sort((a, b) => Number(at(a) > 0) - Number(at(b) > 0)).slice(0, most);
}

export type Show = 'all' | 'open' | 'approved' | 'given';
export const shown = (rows: RebateRow[], show: Show, q: string) =>
  rows.filter((r) => (show === 'all' || (r.state === show && (show !== 'open' || r.rebate > 0))) && r.vendor.toLowerCase().includes(q.trim().toLowerCase()));

/** Why nothing can be approved yet, or null. */
export function notYet(b: Pick<RebateBook, 'over' | 'whole' | 'month'>): string | null {
  if (!b.over) return `${monthName(b.month)} is still running, so these figures grow. It can be approved once the month is over.`;
  return b.whole ? null : `The DMS hasn't been read since ${monthName(b.month)} ended. Press Read now before you approve.`;
}

/** What a vendor is short of: "40 more parcels activate the rebate", or the next amounts of a bigger month */
export function nextWords(r: RebateRow): string | null {
  if (!r.next) return null;
  const more = `${count(r.next.more)} more ${r.next.more === 1 ? 'parcel' : 'parcels'}`;
  return r.active ? `${more} for ${rateWords(r.unit, r.next)}` : `${more} to activate the rebate`;
}

/** The line under a vendor in the list: how far its reading is, what it lacks, or its amounts. */
export function rowWords(r: RebateRow): string {
  if (!r.ready) return `Reading its parcels, ${count(r.reading.read)} of ${count(r.reading.of)} so far`;
  return r.active ? rateWords(r.unit, ratesOf(r)) : nextWords(r) ?? 'No rates set';
}

/** What somebody should know about the parcels behind the figures. */
export function notesOf(r: RebateRow): string[] {
  const { back, missing, failed } = r.reading;
  const verb = (n: number, one: string, many: string) => (n === 1 ? one : many);
  return r.state !== 'open' ? [] : [
    back > 0 && `${parcels(back)} on the invoices came back, so ${verb(back, "it doesn't", "they don't")} count.`,
    missing > 0 && r.ready && `${parcels(missing)} of the invoices ${verb(missing, "isn't", "aren't")} in the DMS's list, so ${verb(missing, "it doesn't", "they don't")} count.`,
    r.below > 0 && `${parcels(r.below)} cost less than the fixed rate, so ${verb(r.below, 'it gives', 'they give')} nothing back.`,
    failed > 0 && `${parcels(failed)} could not be read. Press Read now to try again. It can't be approved before that.`,
  ].filter((x): x is string => x !== false);
}
