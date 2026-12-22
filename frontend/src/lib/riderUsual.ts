import { formatCurrency } from '@/lib/utils';

/** One kind of expense on a voucher, against what the rider usually claims. */
export interface UsualLine {
  type: string;
  label: string;
  claimed: number;
  /** What the date has come to with this voucher added. */
  day_total: number;
  /** Null when the rider has too few earlier days to have a usual amount. */
  usual: number | null;
  days: number;
  above: boolean;
}

export interface UsualCheck {
  above_usual: boolean;
  lines: UsualLine[];
}

/** One rider and one kind of expense, over a period. */
export interface RiderUsualRow {
  staff_id: string;
  staff_name: string;
  type: string;
  label: string;
  vouchers: number;
  days: number;
  total: number;
  approved_total: number;
  pending_total: number;
  usual: number;
  usual_low: number;
  usual_high: number;
  highest: number;
  enough_history: boolean;
  above_count: number;
  above_amount: number;
}

/**
 * "Petrol रू 700 for the day, usually रू 350", or null when nothing is above.
 *
 * The day is named because it is the day that is compared: a rider who has
 * already claimed 350 sees 700 here on a second voucher of 350, and without
 * the word that reads as a mistake.
 */
export function aboveUsualText(check?: UsualCheck | null): string | null {
  if (!check?.above_usual) return null;
  return check.lines
    .filter((l) => l.above)
    .map((l) => `${l.label} ${formatCurrency(l.day_total)} for the day, usually ${formatCurrency(l.usual ?? 0)}`)
    .join('; ');
}

/** The middle half of the rider's days, as one figure when they are the same. */
export function usualRange(row: Pick<RiderUsualRow, 'usual_low' | 'usual_high'>): string {
  return row.usual_low === row.usual_high
    ? formatCurrency(row.usual_low)
    : `${formatCurrency(row.usual_low)} to ${formatCurrency(row.usual_high)}`;
}
