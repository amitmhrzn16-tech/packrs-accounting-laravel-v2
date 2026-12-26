/** COD cashouts and the DMS invoices they pay. */

export interface DmsInvoice {
  id: string;
  number: string;
  vendor_name: string;
  issued_on: string;
  parcels: number;
  cod: number;
  pickup_charge: number;
  inside_charge: number;
  outside_charge: number;
  paid_in_dms: boolean;
  gone_at?: string | null;
}

export interface WaitingInvoice extends DmsInvoice {
  total: number;
  why: 'deleted' | 'left_out' | 'nothing_to_pay' | 'next_reading';
}

export interface InvoiceSettings {
  enabled: boolean;
  start_from: string | null;
  banking_charge: number;
  skip_vendors: string[];
  reading: boolean;
  last_read_at: string | null;
  note: string | null;
}

export interface InvoicePayload {
  available: boolean;
  settings: InvoiceSettings;
  waiting: WaitingInvoice[];
}

export interface ChargeLine {
  label: string;
  amount: string;
}

type Money = number | string | null | undefined;

export interface CashoutFigures {
  id: string;
  vendor_name: string;
  status?: string;
  reference_no?: string | null;
  payment_method?: string | null;
  payment_lines?: unknown[] | null;
  total_cod_payment: Money;
  commission?: Money;
  inside_valley_charges?: Money;
  outside_valley_charges?: Money;
  banking_charges?: Money;
  cancellation_charges?: Money;
  additional_charges?: Money;
  additional_charges_label?: string | null;
  extra_charges?: { label: string; amount: Money }[] | null;
  dms_invoices?: DmsInvoice[];
  /** COD kept back from it. It is already off the cashout's own COD. */
  holds?: { id: string; amount: Money; reason: string }[];
}

const n = (v: Money) => Number(v ?? 0) || 0;
const round = (v: number) => Math.round(v * 100) / 100;

/** "27039/27037" is two invoices. "cheque 12" is none. The server reads it the same way. */
export function invoiceNumbers(reference?: string | null): string[] {
  const text = (reference ?? '').trim();
  if (!/^\d{3,8}(?:\s*[/,&+]\s*\d{3,8})*$/.test(text)) return [];
  return [...new Set(text.match(/\d+/g) ?? [])];
}

/** The extra charges as lines to edit. One old total with a label is one line. */
export function chargeLines(c: Pick<CashoutFigures, 'extra_charges' | 'additional_charges' | 'additional_charges_label'>): ChargeLine[] {
  if (c.extra_charges?.length) return c.extra_charges.map((l) => ({ label: l.label, amount: String(n(l.amount)) }));
  return n(c.additional_charges) > 0 ? [{ label: c.additional_charges_label || 'Additional', amount: String(n(c.additional_charges)) }] : [];
}

export const chargeTotal = (lines: ChargeLine[]) => round(lines.reduce((sum, l) => sum + n(l.amount), 0));

/** Lines ready to send, or the one thing that is wrong with them. A row left empty is no line. */
export function readyLines(lines: ChargeLine[]): { lines: { label: string; amount: number }[]; problem: string | null } {
  const kept = lines.filter((l) => l.label.trim() !== '' || n(l.amount) !== 0);
  const problem = kept.some((l) => l.label.trim() === '')
    ? 'Say what each extra charge is for'
    : kept.some((l) => n(l.amount) <= 0)
      ? 'Each extra charge needs an amount'
      : null;
  return { lines: kept.map((l) => ({ label: l.label.trim(), amount: round(n(l.amount)) })), problem };
}

export function payable(c: CashoutFigures, extras: number, banking: number): number {
  return round(n(c.total_cod_payment) - n(c.commission) - n(c.inside_valley_charges) - n(c.outside_valley_charges)
    - n(c.cancellation_charges) - banking - extras);
}

export const heldOn = (c: Pick<CashoutFigures, 'holds'>) => round((c.holds ?? []).reduce((s, h) => s + n(h.amount), 0));

export interface Compared {
  label: string;
  invoice: number;
  cashout: number;
  same: boolean;
}

/** The invoice's own figures beside the cashout's. Several invoices are added up. */
export function compare(c: CashoutFigures): Compared[] {
  const all = c.dms_invoices ?? [];
  const sum = (key: 'cod' | 'inside_charge' | 'outside_charge') => round(all.reduce((s, i) => s + n(i[key]), 0));
  return ([
    ['COD', sum('cod'), round(n(c.total_cod_payment) + heldOn(c))],
    ['Inside valley delivery', sum('inside_charge'), n(c.inside_valley_charges)],
    ['Outside valley delivery', sum('outside_charge'), n(c.outside_valley_charges)],
  ] as const).map(([label, invoice, cashout]) => ({ label, invoice, cashout, same: Math.abs(invoice - cashout) < 0.01 }));
}

/** Whether every invoice in the reference has been read, so the two can be compared at all. */
export function isRead(c: CashoutFigures): boolean {
  const numbers = invoiceNumbers(c.reference_no);
  const read = new Set((c.dms_invoices ?? []).map((i) => i.number));
  return numbers.length > 0 && numbers.every((x) => read.has(x));
}

/** A word for the row when a person should look, or null when all is well. */
export function warning(c: CashoutFigures): string | null {
  if (c.status === 'cancelled') return null;
  if (c.dms_invoices?.some((i) => i.gone_at)) return 'Invoice deleted in the DMS';
  return isRead(c) && compare(c).some((r) => !r.same) ? 'Differs from invoice' : null;
}

/** This vendor's other cashouts that could go out in the same payment. */
export function canJoin(c: CashoutFigures, all: CashoutFigures[]): CashoutFigures[] {
  const open = (x: CashoutFigures) => (x.status ?? 'pending') === 'pending' && !x.payment_method && !x.payment_lines?.length
    && invoiceNumbers(x.reference_no).length > 0;
  const name = (x: CashoutFigures) => x.vendor_name.trim().toLowerCase();
  return open(c) ? all.filter((x) => x.id !== c.id && open(x) && name(x) === name(c)) : [];
}

export const WHY: Record<WaitingInvoice['why'], string> = {
  deleted: 'Its cashout was deleted',
  left_out: 'This vendor is left out',
  nothing_to_pay: 'Nothing to pay after its charges',
  next_reading: 'Comes in with the next reading',
};

/** What the DMS says about the invoice numbers typed into the form. */
export interface Lookup {
  invoices: (DmsInvoice & { total: number; books_name: string })[];
  missing: string[];
  banking_charge: number;
}

/** The form's figures as the invoices have them, the way a reading would fill them in. */
export function figures(found: Lookup) {
  const sum = (key: 'cod' | 'pickup_charge' | 'inside_charge' | 'outside_charge') => round(found.invoices.reduce((s, i) => s + n(i[key]), 0));
  const pickup = sum('pickup_charge');
  return {
    vendor_name: found.invoices[0].books_name,
    date: found.invoices.map((i) => i.issued_on).sort().slice(-1)[0],
    total_cod_payment: String(sum('cod')),
    inside_valley_charges: String(sum('inside_charge')),
    outside_valley_charges: String(sum('outside_charge')),
    banking_charges: String(found.banking_charge),
    extra_charges: pickup > 0 ? [{ label: 'Pickup', amount: String(pickup) }] : [],
  };
}

/** The shop on the invoice, when it isn't the one on the cashout. The branch in brackets is the DMS's own. */
export function otherVendor(found: Lookup, vendor: string): string | null {
  const key = (name: string) => name.replace(/\s*\([^()]*\)\s*$/, '').replace(/\s+/g, ' ').trim().toLowerCase();
  const other = vendor ? found.invoices.find((i) => key(i.books_name) !== key(vendor) && key(i.vendor_name) !== key(vendor)) : undefined;
  return other ? other.vendor_name : null;
}

export interface PaymentDay {
  name: string;
  days: string[];
  set_by_hand: boolean;
  /** Invoiced on so many of so many of those weekdays. */
  seen: [number, number] | null;
  next: string | null;
}

export interface PaymentSchedule {
  learnt_at: string | null;
  vendors: PaymentDay[];
}

/** "Mon, Wed, Fri", and "Every day" for a shop invoiced from Sunday to Friday. */
export function dayNames(days: string[]): string {
  return days.length >= 6 ? 'Every day' : days.map((d) => d.slice(0, 3)).join(', ');
}

export type DueKind = 'late' | 'due' | 'expected' | 'paid';

/** Where a payment on the list for `date` stands. */
export function dueKind(v: { expected?: boolean; paid_today?: boolean; due_on?: string }, date: string): DueKind {
  if (v.paid_today) return 'paid';
  if (v.expected) return 'expected';
  return v.due_on && v.due_on < date ? 'late' : 'due';
}

/** What the drop-down offers: everything, then each kind there is, with how many. */
export function dueChoices(rows: Parameters<typeof dueKind>[0][], date: string): { value: 'all' | DueKind; label: string }[] {
  const count = (kind: DueKind) => rows.filter((v) => dueKind(v, date) === kind).length;
  return [
    { value: 'all' as const, label: `All (${rows.length})` },
    ...([['late', 'Late'], ['due', 'Due'], ['expected', 'Expected'], ['paid', 'Paid']] as const)
      .filter(([kind]) => count(kind) > 0).map(([value, name]) => ({ value, label: `${name} (${count(value)})` })),
  ];
}
