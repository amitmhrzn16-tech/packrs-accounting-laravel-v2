/**
 * Plain helpers for NCM's transfers against the books, kept out of the
 * component so the wording and the order can be tested on their own.
 */

export type BooksStatus = 'waiting' | 'ready' | 'in_books' | 'check';

export interface BooksPart {
  name: 'collection' | 'charge' | 'credit';
  amount: number;
  /** How it got into the books, or null while it is not there. */
  by: 'automatic' | 'typed' | null;
  entry_status: string | null;
  entry_amount: number | null;
}

export interface TransferBooks {
  status: BooksStatus;
  note: string | null;
  can_force: boolean;
  can_keep_typed: boolean;
  parts: BooksPart[];
}

export interface NcmTransferRow {
  id: string;
  cod_id: string;
  transfer_date: string | null;
  orders_count: number;
  amount: number | string;
  statement_cod?: number | string | null;
  statement_charge?: number | string | null;
  statement_credit?: number | string | null;
  books?: TransferBooks | null;
}

export interface MonthFigures {
  month?: string;
  transfers: number;
  orders: number;
  ncm: { cod: number; charge: number; credit: number; net: number; paid: number };
  books: { collection: number; charge: number; credit: number; net: number };
  difference: { collection: number; charge: number; credit: number; net: number };
  counts: Record<BooksStatus, number>;
  typed_only: Array<{ date: string; kind: string; amount: number; status: string }>;
  /** Typed entries for days NCM has not been read for. */
  not_compared?: number;
}

export interface BooksCompare {
  months: MonthFigures[];
  total: MonthFigures;
  setup: {
    person: string | null;
    payment_method: string | null;
    charge_category: string;
    missing: string | null;
  };
  automatic: { on: boolean; from: string | null };
  pull: {
    waiting: boolean;
    requested_at: string | null;
    finished_at: string | null;
    error: string | null;
  };
}

export const STATUS_LABELS: Record<BooksStatus, string> = {
  waiting: 'Statement not read',
  ready: 'Not in the books',
  in_books: 'In the books',
  check: 'Please check',
};

/** What a person has to look at first, then what is left to enter. */
const ORDER: Record<BooksStatus, number> = { check: 0, ready: 1, waiting: 2, in_books: 3 };

export function needsLooking(rows: NcmTransferRow[]): NcmTransferRow[] {
  return rows
    .filter((r) => r.books && r.books.status !== 'in_books')
    .sort(
      (a, b) =>
        ORDER[a.books!.status] - ORDER[b.books!.status] ||
        (b.transfer_date ?? '').localeCompare(a.transfer_date ?? '') ||
        a.cod_id.localeCompare(b.cod_id),
    );
}

/** "2026-11" as "Nov 2026". */
export function monthName(key: string): string {
  const [y, m] = key.split('-').map(Number);
  const names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return names[m - 1] ? `${names[m - 1]} ${y}` : key;
}

/**
 * Whole-rupee typing leaves a few paisa on every transfer, so a month's
 * difference is only worth a colour once it is past a rupee a transfer.
 */
export function differs(amount: number, transfers: number): boolean {
  return Math.abs(amount) > Math.max(1, transfers);
}

export function enteredMessage(done: { transfers: number; entries: number; check: number; waiting: number }): string {
  const s = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;
  const head = done.transfers === 0
    ? 'Nothing new to enter'
    : `${s(done.transfers, 'transfer', 'transfers')} entered as ${s(done.entries, 'pending entry', 'pending entries')}`;
  const rest = [
    done.check > 0 ? `${done.check} to check` : '',
    done.waiting > 0 ? `${done.waiting} waiting for a statement` : '',
  ].filter(Boolean);
  return rest.length ? `${head}, ${rest.join(', ')}` : head;
}
