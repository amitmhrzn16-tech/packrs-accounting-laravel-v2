import type { DmsInvoice } from '@/lib/cashoutInvoices';
import { formatCurrency, formatDate } from '@/lib/utils';

/** Bills for delivery charges that a vendor's COD does not cover. */

export interface OwedInvoice extends DmsInvoice {
  owed: number;
  charges: number;
}

export interface Report {
  /** Unpaid charges the DMS's COD report shows for this vendor. */
  waiting: number;
  /** How much of that the invoices read here don't account for. */
  more: number;
}

export interface VendorToBill {
  vendor_name: string;
  amount: number;
  parcels: number;
  zero_cod: boolean;
  report: Report | null;
  invoices: OwedInvoice[];
}

export interface InvoiceLine {
  number: string;
  issued_on: string;
  parcels: number;
  charges: number;
  cod: number;
  amount: number;
}

export type BillLine = InvoiceLine | { label: string; amount: number };

export interface VendorBill {
  id: string;
  bill_no: string;
  vendor_name: string;
  billed_on: string;
  amount: number;
  lines: BillLine[];
  state: 'open' | 'paid' | 'taken_off' | 'cancelled';
  differs: boolean;
  paid: { date: string; method: string; status: string } | null;
  cashout_no: string | null;
  cancel_reason: string | null;
  cashouts: { id: string; invoice_no: string; date: string; amount: number }[];
}

export interface VendorBillsPayload {
  available: boolean;
  company: string;
  settings: { enabled: boolean; from: string | null; read_on: string | null; reading: boolean; note: string | null };
  to_bill: VendorToBill[];
  not_invoiced: { vendor_name: string; parcels: number; more: number }[];
  bills: VendorBill[];
}

export const isInvoice = (line: BillLine): line is InvoiceLine => 'number' in line;

export const linesOf = (v: VendorToBill): InvoiceLine[] =>
  v.invoices.map((i) => ({ number: i.number, issued_on: i.issued_on, parcels: i.parcels, charges: i.charges, cod: i.cod, amount: i.owed }));

/** What the COD report says beside our invoices. A rupee either way is the same. */
export function against(report: Report | null): { same: boolean; text: string } | null {
  if (!report) return null;
  if (Math.abs(report.more) < 1) return { same: true, text: 'Matches the COD report' };
  return { same: false, text: `COD report has ${formatCurrency(Math.abs(report.more))} ${report.more > 0 ? 'more' : 'less'}` };
}

const parcels = (n: number) => `${n} ${n === 1 ? 'parcel' : 'parcels'}`;

export function lineText(line: BillLine): { title: string; detail: string | null } {
  if (!isInvoice(line)) return { title: line.label, detail: null };
  const kept = line.cod > 0 ? `, charges ${formatCurrency(line.charges)} less COD ${formatCurrency(line.cod)}` : '';
  return { title: `Invoice ${line.number}`, detail: `${formatDate(line.issued_on)}, ${parcels(line.parcels)}${kept}` };
}

/** The bill as a message somebody can paste to the vendor. */
export function billText(bill: Pick<VendorBill, 'bill_no' | 'vendor_name' | 'billed_on' | 'lines' | 'amount'>, from: string): string {
  return [
    `Delivery bill ${bill.bill_no}`,
    `To: ${bill.vendor_name}`,
    `Date: ${formatDate(bill.billed_on)}`,
    '',
    ...bill.lines.map((l) => {
      const { title, detail } = lineText(l);
      return `${title}${detail ? ` (${detail})` : ''}: ${formatCurrency(l.amount)}`;
    }),
    '',
    `Total to pay: ${formatCurrency(bill.amount)}`,
    ...(from ? [from] : []),
  ].join('\n');
}
