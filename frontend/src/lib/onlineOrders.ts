/** Online orders: a shop's sheet and Fonepay mails, in words. */
import { formatCurrency } from './utils';

export type Mode = 'off' | 'practice' | 'live';

export interface Sum { count: number; amount: number }

export interface Settings {
  mode: Mode;
  start_from: string | null;
  category_id: string | null;
  payment_method: string | null;
  connected: boolean;
  last_read_at: string | null;
  note: string | null;
  can_accept_short: boolean;
  /** Admins only: what this company's Fonepay sales are entered as today. */
  suggested?: { category_id: string | null; payment_method: string | null; start_from: string };
}

export interface Payment {
  id: string;
  paid_at: string;
  amount: number;
  remark: string;
  customer: string | null;
  goods: string | null;
  where: string | null;
}

export interface Unpaid { id: string; date: string; customer: string; goods: string; amount: number; where: string }

export interface Invoice {
  number: string | null;
  orders: number;
  cod: number;
  first: string;
  last: string;
  paid: boolean;
  paid_by: 'cashout' | 'person' | null;
}

export interface OnlineOrders {
  settings: Settings;
  payments: Sum & { sure: Sum; likely: Sum; nobody: Sum; from_statement: Sum; entered: Sum; to_enter: Sum };
  orders: number;
  no_mail: Sum;
  cod: { owed: Sum; paid: Sum; on_the_way: Sum; returned: Sum; not_courier: Sum };
  check: { nobody: Payment[]; likely: Payment[]; no_mail: Unpaid[] };
  invoices: Invoice[];
}

const many = (n: number, one: string) => `${n.toLocaleString('en-IN')} ${one}${n === 1 ? '' : 's'}`;

/** What going live does at the next reading, before it is pressed. */
export function liveQuestion(p: OnlineOrders['payments'], from: string): string {
  const next = p.to_enter.count === 0
    ? 'New payments are entered in Income from now on, as pending.'
    : `At the next reading, ${many(p.to_enter.count, 'payment')} since ${dayOf(from)}, ${formatCurrency(p.to_enter.amount)}, go into Income as pending. New ones follow by themselves.`;
  return `${next} Nothing is approved. Go live?`;
}

export function modeLine(s: Settings): string {
  if (!s.connected) return 'Not connected yet. Start with step 1.';
  if (s.mode === 'off') return 'Off. Nothing is read or entered.';
  return s.mode === 'practice'
    ? 'Practice. Orders and payments are read and matched, and nothing is entered.'
    : 'Live. Each online payment is entered in Income once, as pending.';
}

export function dayOf(date: string): string {
  return new Date(`${date.slice(0, 10)}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
}

/** Kathmandu's clock as the server wrote it, whatever zone the browser is in. */
export function paidAt(at: string): string {
  const [h, m] = at.slice(11, 16).split(':').map(Number);
  return `${dayOf(at)}, ${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
}

export function invoiceLine(i: Invoice): string {
  const days = i.first === i.last ? dayOf(i.first) : `${dayOf(i.first)} to ${dayOf(i.last)}`;
  return `${many(i.orders, 'order')}, ${days}`;
}

export { many };
