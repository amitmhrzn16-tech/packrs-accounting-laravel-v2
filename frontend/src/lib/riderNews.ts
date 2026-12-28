/**
 * What changed in the rider portal, told to each rider once in a popup.
 *
 * To tell riders about a change, add an entry at the top with a new id. Never
 * reuse or rename an id: a rider who closed that entry would not see it, or
 * would see it again. Take an entry out once it is a few months old.
 */
export interface RiderNews {
  id: string;
  /** The day it reached riders, YYYY-MM-DD. */
  date: string;
  title: string;
  points: string[];
  /** Only for companies whose deliveries come from the DMS. */
  dms?: boolean;
  link?: { to: string; label: string };
}

export const RIDER_NEWS: RiderNews[] = [
  {
    id: 'missed-days-2026-12',
    date: '2026-12-28',
    title: 'Hand in days you missed',
    points: [
      'Your dashboard now lists the days with no submission.',
      'Tap a day. The parcels and the COD amount are filled in from the DMS.',
      'Add the cash, the Fonepay and any mistake, then send it.',
      'You also see your COD transferred, DMS collection, parcels delivered, rejected and missed amounts for each month.',
      'The bell at the top tells you about new pickups, rejected submissions and days to hand in.',
    ],
    dms: true,
    link: { to: '/r', label: 'See my days' },
  },
];

const key = (riderId: string) => `rider-news-seen:${riderId}`;

/** Ids this rider has closed on this phone or computer. */
export function seenNews(riderId: string): string[] {
  try {
    const ids = JSON.parse(localStorage.getItem(key(riderId)) ?? '[]');
    return Array.isArray(ids) ? ids.filter((id) => typeof id === 'string') : [];
  } catch {
    return [];
  }
}

export function markNewsSeen(riderId: string, news: RiderNews[]): void {
  try {
    localStorage.setItem(key(riderId), JSON.stringify([...new Set([...seenNews(riderId), ...news.map((n) => n.id)])]));
  } catch {
    // Storage is full or blocked. The popup comes back next time, which is better than an error.
  }
}

export function unseenNews(riderId: string, all: RiderNews[] = RIDER_NEWS): RiderNews[] {
  const seen = seenNews(riderId);
  return all.filter((n) => !seen.includes(n.id));
}

/** What is waiting for this rider now, or null when nothing was missed. */
export function missedLine(days: number, amount: string): string | null {
  return days > 0 ? `You have ${days} missed ${days === 1 ? 'day' : 'days'} to hand in, ${amount}.` : null;
}
