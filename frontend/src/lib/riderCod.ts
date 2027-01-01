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
  /**
   * Parcels shown apart from the cash: the day's Cancelled, Online Pay and
   * Online Pay (Vendor), and the Ready to Deliver, Postponed, Call Not
   * Received and Location Change parcels the rider holds now.
   */
  groups?: Record<string, GroupSum>;
  /** Counted as delivered on the day, then moved back by somebody. */
  taken_back?: TakenBack[];
  /** What the rider entered when handing in. Null when nothing was. */
  submitted?: Submitted | null;
  /** Finished parcels the DMS has for the day. Parcels still out are not in it. */
  parcels_total?: number;
  by_status?: Record<string, number>;
  /** Parcels whose amount the DMS lowered after counting them as cash. */
  lowered?: Lowered[];
}

export interface Submitted {
  total: number;
  delivered: number;
  returned: number;
  at: string | null;
}

export interface Lowered {
  package_number: string;
  vendor_name: string | null;
  status: string | null;
  before: number;
  now: number;
  /** What the day's COD is short of because of it. */
  missing: number;
  seen_at: string | null;
  after_submission: boolean;
  date?: string;
}

export const PARCEL_STATUSES: Array<[string, string]> = [
  ['delivered', 'Delivered'],
  ['online_pay', 'Online Pay'],
  ['online_pay_vendor', 'Online Pay (Vendor)'],
  ['cancelled', 'Cancelled'],
  ['prepaid', 'Paid before'],
];

/** "Delivered 38 · Online Pay 3 · Cancelled 4", only the ones with parcels. */
export function statusCounts(by: Record<string, number> | undefined): string {
  return PARCEL_STATUSES.filter(([key]) => (by?.[key] ?? 0) > 0)
    .map(([key, label]) => `${label} ${by![key]}`)
    .join(' · ');
}

/** "40 of 45 submitted", or that nothing was. */
export function submittedText(submitted: number | null | undefined, total: number): string {
  return submitted === null || submitted === undefined ? `Not submitted, ${total} in the DMS` : `${submitted} of ${total} submitted`;
}

/** A day that says Matched may only match because an amount went away. */
export function needsRecheck(r: { lowered?: Lowered[] }): boolean {
  return (r.lowered ?? []).length > 0;
}

/** The difference the day would have with the amounts put back. */
export function differenceBefore(r: { difference: number | string; lowered?: Lowered[] }): number {
  const missing = (r.lowered ?? []).reduce((sum, l) => sum + l.missing, 0);
  return Math.round((Number(r.difference) - missing) * 100) / 100;
}

export interface GroupSum {
  count: number;
  amount: number;
}

export interface TakenBack {
  package_number: string;
  status: string | null;
  cod_amount: number;
  delivered_on: string;
}

/** A rider with parcels in a group and no cash for the day. */
export interface OtherRider {
  rider_name: string;
  rider_key: string;
  staff_id: string | null;
  staff_name: string | null;
  groups: Record<string, GroupSum>;
  taken_back: TakenBack[];
}

/** The groups with a parcel in them, in the order given. */
export function groupsWithParcels(groups: Record<string, GroupSum> | undefined, order: string[]): string[] {
  return order.filter((g) => (groups?.[g]?.count ?? 0) > 0);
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
 * Days with a lowered amount first, then riders who owe money, the biggest shortfall at the top, then the ones
 * to check, then the ones that tie. Within a group, by name.
 */
export function sortForChecking<T extends Pick<RiderSettlement, 'status' | 'difference' | 'rider_name' | 'lowered'>>(
  rows: T[]
): T[] {
  return [...rows].sort((a, b) => {
    const byRecheck = Number(needsRecheck(b)) - Number(needsRecheck(a));
    if (byRecheck !== 0) return byRecheck;
    const byStatus = (ORDER[a.status] ?? 9) - (ORDER[b.status] ?? 9);
    if (byStatus !== 0) return byStatus;
    const byDifference = Number(a.difference) - Number(b.difference);
    if (byDifference !== 0) return byDifference;
    return a.rider_name.localeCompare(b.rider_name);
  });
}
