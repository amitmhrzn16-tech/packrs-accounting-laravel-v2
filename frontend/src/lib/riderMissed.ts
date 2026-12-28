import { formatCurrency, formatDate } from '@/lib/utils';

/** A day the rider has money for and has handed nothing in. */
export interface MissedDay {
  date: string;
  /** due: yesterday, not late yet. unread: the DMS was not read to the day's end. */
  status: 'missed' | 'due' | 'unread';
  amount: number | null;
  delivered: number | null;
  returned: number | null;
  more_after_entry: boolean;
  rejected: { amount: number; comment: string | null } | null;
  /** An entry close by that is over by enough to hold this day's money. */
  maybe_in: { date: string; amount: number } | null;
  read_at: string | null;
  can_read: boolean;
}

export interface MissedDays {
  days: MissedDay[];
  missed: number;
  counted_from: string | null;
  linked: boolean;
}

export const MISSED_TEXT: Record<MissedDay['status'], string> = {
  missed: 'Missed',
  due: 'Due today',
  unread: 'Not read yet',
};

const count = (n: number, one: string) => `${n} ${one}${n === 1 ? '' : 's'}`;

/** What the DMS shows for the day, in one line. */
export function dmsLine(d: MissedDay): string {
  if (d.amount === null) return 'The DMS has not been read for this day.';
  const parts = [`${count(d.delivered ?? 0, 'parcel')} delivered`];
  if (d.returned) parts.push(`${d.returned} returned`);
  return parts.join(', ');
}

/** What the rider has to know before they send this day, the weightiest first. */
export function dayNotes(d: MissedDay): string[] {
  const notes: string[] = [];
  if (d.status === 'unread') {
    const low = d.amount === null ? '' : 'It was read before the day was over, so this amount may be too low. ';
    notes.push(low + (d.can_read ? 'Read it again, then fill it in.' : 'Ask the office to read this day from the DMS.'));
  }
  if (d.maybe_in) {
    notes.push(
      `Your entry of ${formatDate(d.maybe_in.date)} is ${formatCurrency(d.maybe_in.amount)} more than the DMS shows. If this day's money was in it, don't send it again. Tell the office.`,
    );
  }
  if (d.rejected) notes.push(`Rejected${d.rejected.comment ? `: ${d.rejected.comment}` : ''}. Correct it and send it again.`);
  if (d.more_after_entry) notes.push('You sent this day already. These parcels were delivered after that.');
  return notes;
}

/** The figures under "COD" on the rider's dashboard. */
export interface CodTotals {
  transferred: number;
  transferred_waiting: number;
  rejected: number;
  rejected_count: number;
  rejected_open: number;
  delivered_count: number;
  delivered_prepaid: number;
  dms_collection: number;
  missed: number;
  missed_days: number;
  due: number;
  unread_days: number;
  counted_from: string | null;
}

export function missedLine(t: CodTotals): string {
  const parts = [t.missed_days ? count(t.missed_days, 'day') : 'No missed days'];
  if (t.due > 0) parts.push(`${formatCurrency(t.due)} more due today`);
  if (t.unread_days > 0) parts.push(`${count(t.unread_days, 'day')} not read yet, not counted`);
  return parts.join('. ');
}

export function rejectedLine(t: CodTotals): string {
  if (!t.rejected_count) return 'None';
  return `${count(t.rejected_count, 'submission')}, ${t.rejected_open ? `${t.rejected_open} to send again` : 'none left to send again'}`;
}
