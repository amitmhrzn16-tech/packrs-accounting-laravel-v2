import { formatCurrency } from '@/lib/utils';
import type { UsualCheck } from '@/lib/riderUsual';

/** One day: what the rider claimed, and the parcels the DMS shows. Null counts: the DMS was not read. */
export interface ClaimDay {
  date: string;
  claimed: number;
  delivered: number | null;
  returned: number | null;
  still_out: number | null;
  per_parcel: number | null;
  /** Rider COD Check's figures for the day. Null without that permission, or when the day has none. */
  cod?: { delivered: number; handed_in: number; difference: number } | null;
}

export interface ClaimParcel {
  tracking: string;
  vendor: string | null;
  address: string | null;
  cod: number;
  status: string | null;
  state: 'out' | 'delivered' | 'back';
}

export const PARCEL_STATE: Record<ClaimParcel['state'], string> = {
  out: 'Still out',
  delivered: 'Delivered',
  back: 'Not delivered',
};

export interface ClaimDeliveries {
  /** The expense compared, e.g. "Petrol". */
  label: string;
  /** False when the DMS has no parcel under this rider's name. */
  linked: boolean;
  day: ClaimDay;
  /** False while the DMS was not read after the day ended. */
  read_whole: boolean;
  /** Null figures: too few earlier days to say. */
  usual: { claimed: number | null; delivered: number | null; per_parcel: number | null; days: number };
  earlier: ClaimDay[];
  /** Null for somebody who may not open Rider COD Check. */
  parcels: ClaimParcel[] | null;
}

interface Claim {
  usual_check?: UsualCheck | null;
  above_usual_reason?: string | null;
}

/** Above the rider's usual, or over what the app allows for the day and sent with a reason. */
export function wantsDeliveries(voucher?: Claim | null): boolean {
  return !!voucher?.usual_check && (voucher.usual_check.above_usual || !!voucher.above_usual_reason);
}

/** "COD delivered रू 5,000.00, handed in रू 4,500.00: रू 500.00 short." */
export function codText({ day }: ClaimDeliveries): string | null {
  if (!day.cod) return null;
  const { delivered, handed_in, difference } = day.cod;
  const end = Math.abs(difference) < 0.01 ? 'matched' : `${formatCurrency(Math.abs(difference))} ${difference < 0 ? 'short' : 'over'}`;
  return `COD delivered ${formatCurrency(delivered)}, handed in ${formatCurrency(handed_in)}: ${end}.`;
}

const parcels = (n: number) => `${Math.round(n * 10) / 10} parcel${n === 1 ? '' : 's'}`;

/** "Delivered 45 parcels that day, usually 30. That is रू 15.56 for each parcel, usually रू 11.67." */
export function dayText({ day, usual }: ClaimDeliveries): string {
  if (day.delivered === null) return 'The DMS has not been read for this day yet.';

  const count =
    `Delivered ${parcels(day.delivered)} that day` +
    (usual.delivered === null ? '.' : `, usually ${Math.round(usual.delivered * 10) / 10}.`);
  if (day.per_parcel === null) return count;

  return (
    `${count} That is ${formatCurrency(day.per_parcel)} for each parcel` +
    (usual.per_parcel === null ? '.' : `, usually ${formatCurrency(usual.per_parcel)}.`)
  );
}

/** Whether the parcels explain the higher amount. A rough guide: it knows no distances. */
export function roughAnswer({ day, usual }: ClaimDeliveries): string | null {
  if (day.delivered === null) return null;
  if (usual.delivered === null || usual.per_parcel === null) {
    return 'There are too few earlier days with parcels to say what is usual.';
  }
  if (day.delivered <= usual.delivered) {
    return 'No more parcels than usual, so the parcels do not explain the higher amount.';
  }
  return day.per_parcel !== null && day.per_parcel <= usual.per_parcel
    ? 'More parcels than usual, and they explain the higher amount.'
    : 'More parcels than usual, but they explain only part of the higher amount.';
}
