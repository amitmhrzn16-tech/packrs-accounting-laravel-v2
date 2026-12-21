/**
 * Plain helpers for the rider COD check page, kept out of the component so the
 * wording and the order can be tested without rendering anything.
 */

export type RiderCodStatus = 'matched' | 'short' | 'over' | 'not_handed_in' | 'unknown_rider';

export interface RiderSettlement {
  id: string;
  date: string;
  rider_name: string;
  rider_key: string;
  staff_id: string | null;
  assigned_count: number;
  delivered_count: number;
  delivered_cod: number | string;
  handed_cash: number | string;
  handed_fonepay: number | string;
  handed_total: number | string;
  difference: number | string;
  status: RiderCodStatus | string;
  posting_status: string;
  posting_note: string | null;
  /** The staff member the DMS name was matched to, as the staff list spells it. */
  staff_name?: string | null;
  /** Tied to the staff member by hand on this page. */
  linked?: boolean;
  /** How the name was matched: linked, exact, same_words or more_words. */
  match_how?: string | null;
  /** For a name nobody fits: the staff who might be meant. */
  candidates?: Array<{ id: string; name: string }>;
}

const LABELS: Record<string, string> = {
  matched: 'Matched',
  short: 'Short',
  over: 'Over',
  not_handed_in: 'Not handed in',
  unknown_rider: 'No staff match',
};

export function statusLabel(status: string): string {
  return LABELS[status] ?? status;
}

/** Which badge colour a status gets: red for money missing, amber to check, green when it ties. */
export function statusTone(status: string): 'success' | 'warning' | 'destructive' | 'secondary' {
  switch (status) {
    case 'matched':
      return 'success';
    case 'short':
    case 'not_handed_in':
      return 'destructive';
    case 'over':
    case 'unknown_rider':
      return 'warning';
    default:
      return 'secondary';
  }
}

const ORDER: Record<string, number> = {
  short: 0,
  not_handed_in: 1,
  unknown_rider: 2,
  over: 3,
  matched: 4,
};

/**
 * Riders who owe money first, the biggest shortfall at the top, then the ones
 * to check, then the ones that tie. Within a group, by name.
 */
export function sortForChecking<T extends Pick<RiderSettlement, 'status' | 'difference' | 'rider_name'>>(
  rows: T[]
): T[] {
  return [...rows].sort((a, b) => {
    const byStatus = (ORDER[a.status] ?? 9) - (ORDER[b.status] ?? 9);
    if (byStatus !== 0) return byStatus;
    const byDifference = Number(a.difference) - Number(b.difference);
    if (byDifference !== 0) return byDifference;
    return a.rider_name.localeCompare(b.rider_name);
  });
}
