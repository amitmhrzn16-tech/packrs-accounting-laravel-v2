/** The nightly money check: its list in words, and grouped by who it is about. */
import { formatCurrency } from './utils';

export type CheckName = 'handover' | 'fonepay' | 'settled' | 'transfer' | 'cashout' | 'payout';

export interface Gap {
  id: string;
  kind: CheckName;
  what: string;
  subject: string;
  staff_id: string | null;
  date: string;
  expected: number;
  found: number;
  difference: number;
  detail: {
    /** Days in the DMS, and on the rider's own entries. */
    dates?: string[];
    entry_dates?: string[];
    /** Days on the bank statement. */
    arrived?: string[];
    note?: string;
    pending?: boolean;
    not_linked?: boolean;
    reference?: string;
    from?: string;
    /** Fonepay's payment number. */
    number?: string;
    /** The cashout of a failed payment is marked paid. */
    marked_paid?: boolean;
    /** What the records show beside a rider's amounts: how many parcels, those for exactly the difference, */
    parcels?: number;
    same_parcels?: string[];
    /** those for it that brought no cash, entries the office rejected, and days of another entry for the same money. */
    no_cash?: { group: string; numbers: string[] };
    rejected?: { date: string; amount: number }[];
    twice?: string[];
  };
  first_seen_at: string;
  explanation?: string;
  explained_at?: string;
  explained_by?: string | null;
}

export interface Check {
  name: CheckName;
  can: boolean;
  why: 'no_statement' | 'not_read' | 'no_payments' | 'no_mails' | null;
  matched: number;
  waiting: number;
  open: number;
  missing: number;
  extra: number;
  from?: string;
  covered?: { from: string; to: string }[];
  /** The days were told by mails, a statement or both. */
  by?: 'mails';
}

/** A mailbox that sends payment mails here. */
export interface MailFeed {
  on: boolean;
  heard_at: string | null;
  read_to: string | null;
  last_payment_at: string | null;
  payments: number;
  note: string | null;
}

export interface StatementFile {
  id: string;
  name: string;
  posted_at: string;
  status: 'read' | 'refused' | 'trying';
  note: string | null;
  added: number;
  already_there: number;
  /** Lines marked by themselves, because they were certain. */
  matched: number;
  from: string | null;
  to: string | null;
  import_id: string | null;
}

export interface StatementAccount {
  id: string;
  account: string;
  ends: string;
  to: string | null;
  /** The payment method it is in the books. Null when that is not plain. */
  heading: string | null;
  choices: { id: number; label: string }[];
}

export interface Feeds {
  fonepay: MailFeed;
  corporatepay: MailFeed & { files: StatementFile[] };
  slack: { on: boolean; has_token: boolean; channel_id: string | null; heard_at: string | null; note: string | null; files: StatementFile[] };
  statements: StatementAccount[];
}

export interface MoneyCheck {
  settings: { enabled: boolean; checking: boolean; last_run_at: string | null; note: string | null };
  feeds: Feeds;
  checks: Check[];
  open: number;
  oldest: string | null;
  gaps: Gap[];
  explained: Gap[];
}

export const CHECKS: Record<CheckName, { title: string; what: string }> = {
  handover: { title: 'Riders', what: 'COD delivered in the DMS against what was handed in' },
  fonepay: { title: "Riders' Fonepay", what: "What riders entered against Fonepay's mails and the bank statement" },
  settled: { title: 'Fonepay into the bank', what: 'Each payment Fonepay mailed against the bank statement' },
  transfer: { title: 'Transfers', what: 'Transfers into the bank against its statement' },
  cashout: { title: 'Cashouts', what: 'Vendor cashouts against payments on the statement' },
  payout: { title: 'CorporatePAY, going out', what: 'Payments started or failed, against the bank statement' },
};

const NEEDS = {
  no_statement: "Can't tell yet. Upload the bank statement under Bank Reconciliation.",
  not_read: "Can't tell yet. The DMS has not been read for riders.",
  no_payments: "Can't tell yet. It needs Fonepay's mails or the bank statement.",
  no_mails: "Can't tell yet. Its mails are not connected.",
};

/** "14 Dec", without a year: the list looks back a month or so. */
export function shortDate(date: string): string {
  return new Date(`${date.slice(0, 10)}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' });
}

/** "14 Dec", "14 and 15 Dec", "14, 15 and 16 Dec", "30 Nov and 1 Dec". */
export function days(dates: string[]): string {
  const sorted = [...new Set(dates)].sort();
  const month = (d: string) => d.slice(0, 7);
  const parts = sorted.map((d, i) => (i < sorted.length - 1 && month(d) === month(sorted[i + 1]) ? String(Number(d.slice(8, 10))) : shortDate(d)));
  return parts.length < 2 ? parts[0] ?? '' : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`;
}

/** What one line says. A question for whoever reads it, never a charge. */
export function sentence(g: Gap): string {
  const rs = (n: number) => formatCurrency(Math.abs(n));
  const { dates = [], entry_dates = [], arrived = [] } = g.detail;
  switch (`${g.kind}:${g.what}`) {
    case 'handover:no_entry':
      return `The DMS shows ${rs(g.expected)} delivered on ${days(dates)}, and there is no entry for it.`;
    case 'handover:no_delivery':
      return `An entry of ${rs(g.found)} on ${days(entry_dates)}, and the DMS shows no delivery for it.`;
    case 'handover:short':
    case 'handover:over': {
      const other = days(entry_dates) !== days(dates) ? ` dated ${days(entry_dates)}` : '';
      return `The DMS shows ${rs(g.expected)} delivered on ${days(dates)}. The entry${other} is ${rs(g.found)}.`;
    }
    case 'fonepay:not_arrived':
      return `${rs(g.expected)} was entered as Fonepay on ${shortDate(g.date)}, and it has not arrived.`;
    case 'fonepay:swapped':
      return `The amount entered as cash on ${shortDate(g.date)} arrived by Fonepay. Cash and Fonepay look swapped.`;
    case 'fonepay:short':
    case 'fonepay:over':
      return `${rs(g.expected)} was entered as Fonepay on ${shortDate(g.date)}, and ${rs(g.found)} arrived on ${days(arrived)}.`;
    case 'fonepay:no_entry':
      return `${rs(g.found)} arrived on ${days(arrived)} with this name, and there is no entry for it.`;
    case 'transfer:not_in_bank':
      return `A transfer of ${rs(g.expected)} from ${g.detail.from ?? 'cash'} on ${shortDate(g.date)} is not on the statement.`;
    case 'settled:not_in_bank':
      return `Fonepay received ${rs(g.expected)} on ${shortDate(g.date)}, and the statement does not show it.`;
    case 'settled:short':
    case 'settled:over':
      return `Fonepay received ${rs(g.expected)} on ${shortDate(g.date)}, and ${rs(g.found)} reached the bank.`;
    case 'payout:failed':
      return `A payment of ${rs(g.expected)} failed on ${shortDate(g.date)}, and nothing shows that it was sent again.${g.detail.marked_paid ? ' Its cashout is marked paid.' : ''}`;
    case 'payout:not_in_bank':
      return `A payment of ${rs(g.expected)} was started on ${shortDate(g.date)}, and the statement does not show it leaving.`;
    case 'cashout:paid_twice':
      return `${rs(g.found)} was paid on ${shortDate(g.date)}, and this settlement was already paid${arrived.length ? ` on ${days(arrived)}` : ''}.`;
    case 'cashout:differs':
      return `${rs(g.found)} was paid on ${shortDate(g.date)}. The cashout is ${rs(g.expected)}.`;
    case 'cashout:not_paid':
      return `The cashout of ${rs(g.expected)} on ${shortDate(g.date)} is marked paid, and the statement does not show it.`;
    default:
      return `${rs(g.expected)} expected, ${rs(g.found)} found.`;
  }
}

/** The figure beside a line. A swap moves no money. */
export function amount(g: Gap): string {
  if (g.difference === 0) return '';
  return `${g.difference > 0 ? '+' : '−'}${formatCurrency(Math.abs(g.difference))}`;
}

export interface Group {
  key: string;
  subject: string;
  /** Short and over together, as they stand. */
  net: number;
  gaps: Gap[];
}

/** One group for each rider or vendor, the largest amount first, each oldest first. */
export function bySubject(gaps: Gap[]): Group[] {
  const groups = new Map<string, Group>();
  for (const g of gaps) {
    const key = g.staff_id ?? g.subject;
    const group = groups.get(key) ?? { key, subject: g.subject, net: 0, gaps: [] };
    group.gaps.push(g);
    group.net += g.difference;
    groups.set(key, group);
  }
  const size = (g: Group) => g.gaps.reduce((sum, x) => sum + Math.abs(x.difference), 0);
  return [...groups.values()]
    .map((g) => ({ ...g, gaps: [...g.gaps].sort((a, b) => a.date.localeCompare(b.date)) }))
    .sort((a, b) => size(b) - size(a) || a.subject.localeCompare(b.subject));
}

/** What a check could say last time, in one line. */
export function checkLine(c: Check): string {
  if (!c.can) return NEEDS[c.why ?? 'no_statement'];
  const parts = [`${c.matched} agree`];
  if (c.waiting) parts.push(`${c.waiting} too new to tell`);
  if (c.covered?.length) {
    parts.push(`${c.by === 'mails' ? 'payments known' : 'statement'} ${c.covered.slice(-2).map((s) => (s.from === s.to ? shortDate(s.from) : `${shortDate(s.from)} to ${shortDate(s.to)}`)).join(', ')}`);
  } else if (c.from) {
    parts.push(`from ${shortDate(c.from)}`);
  }
  return parts.join(' · ');
}
