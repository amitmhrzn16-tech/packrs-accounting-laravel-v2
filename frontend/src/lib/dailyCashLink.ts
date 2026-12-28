/**
 * Daily Cash, opened from a line of the Money Check: one rider and the days
 * their entry can be on. The address carries it, so a reload and the browser's
 * Back button keep it. It holds the staff id and never a name.
 */
import { shortDate, type Gap } from './moneyCheck';

export interface DailyCashLink { staff_id: string; from: string; to: string }

/** A payment is paired with an entry from four days before it to the day after. See FonepayArrivals::DAYS. */
const BEFORE = 4;
const AFTER = 1;

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const isDay = (d: string | null): d is string => d !== null && DAY.test(d) && !Number.isNaN(Date.parse(d)) && new Date(d).toISOString().startsWith(d);
const shifted = (day: string, by: number) => new Date(Date.parse(day) + by * 86_400_000).toISOString().slice(0, 10);

/** The page's address for one line, with its rider and days. */
export function dailyCashAddress(g: Gap): string {
  const day = g.date.slice(0, 10);
  // Without an entry the line's day is the payment's, and the entry can be some days off.
  const [from, to] = g.kind === 'fonepay' && g.what === 'no_entry' ? [shifted(day, -BEFORE), shifted(day, AFTER)] : [day, day];
  return `daily-cash?${new URLSearchParams({ ...(g.staff_id ? { staff: g.staff_id } : {}), from, to })}`;
}

/** What an address asks for. Null when it asks for nothing this page can show. */
export function readDailyCash(params: URLSearchParams): DailyCashLink | null {
  const [from, to] = [params.get('from'), params.get('to')];
  if (!isDay(from) || !isDay(to) || from > to) return null;
  return { staff_id: params.get('staff') || 'all', from, to };
}

/** "22 Dec", or "18 Dec to 23 Dec". */
export const linkDays = (l: Pick<DailyCashLink, 'from' | 'to'>) => (l.from === l.to ? shortDate(l.from) : `${shortDate(l.from)} to ${shortDate(l.to)}`);
