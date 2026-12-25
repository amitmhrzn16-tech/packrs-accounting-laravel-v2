/**
 * Plain helpers for the Busy Days page. Kept out of the page so the wording
 * and the picks can be tested.
 */

export interface ForecastDay {
  day: string;
  /** Parcels booked, and the range most days end up in. */
  expected: number;
  low: number;
  high: number;
  /** Of them and the days before, set ready for a valley rider. */
  to_riders: number;
  to_riders_high: number;
  on: { name: string; nepali: string }[];
  /** What moves it off an ordinary day of that weekday, and how many years say so. */
  festival: string | null;
  change: number;
  years: number;
  needed: number;
  needed_high: number;
  /** Null when nothing says who works that weekday. */
  riders: number | null;
  on_leave: number;
  /** Riders whose own weekly day off it is. */
  day_off: number;
  short: number | null;
}

export interface Score {
  days: number;
  miss: number | null;
  simple_miss: number | null;
  in_range: number | null;
}

export interface Forecast {
  enabled: boolean;
  note: string | null;
  today: string;
  days_read: number;
  of_days: number;
  read_from: string | null;
  per_rider: number;
  days: ForecastDay[];
  past: { day: string; booked: number }[];
  today_so_far?: number | null;
  /** Yesterday morning's answer beside what came. */
  yesterday?: { date: string; parcels: number; came: number } | null;
  /** Parcels a rider usually gets on a day. */
  each?: number | null;
  trust: { week: Score; month: Score; later: Score; festivals: Score } | null;
  calendar_until: string;
}

export interface RiderSpot {
  lat: number;
  lng: number;
  /** On a middle day. */
  riders: number;
  /** `usual` is the one square a rider is most often in at that hour. */
  who?: { name: string; days: number; usual: boolean }[];
}

export interface Hours {
  parcels: number;
  days: number;
  steps: Record<'received' | 'given' | 'delivered', number[]>;
  areas: { area: string; parcels: number; hour: number; share: number }[];
  /** `who` only for those who may open Live Locations. */
  locations: { days: number; riders: number; named: boolean; hours: Record<string, RiderSpot[]> };
  photos: { days: number; hours: number[] };
}

export const count = (n: number) => n.toLocaleString('en-IN');

const plural = (n: number, one: string) => `${count(n)} ${one}${n === 1 ? '' : 's'}`;

/** "Fri 25 Dec" */
export function dayName(day: string): string {
  return new Date(`${day}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).replace(',', '');
}

/** 13 => "1 PM" */
export function hourName(hour: number): string {
  const h = ((hour + 11) % 12) + 1;
  return `${h} ${hour % 24 < 12 ? 'AM' : 'PM'}`;
}

/** The busiest days first, and no two from the same week, or one rush fills the list. */
export function busiest(days: ForecastDay[], howMany = 4): ForecastDay[] {
  const picked: ForecastDay[] = [];
  for (const d of [...days].sort((a, b) => b.expected - a.expected || a.day.localeCompare(b.day))) {
    const near = picked.some((p) => Math.abs(Date.parse(p.day) - Date.parse(d.day)) < 6 * 864e5);
    if (!near) picked.push(d);
    if (picked.length === howMany) break;
  }
  return picked.sort((a, b) => a.day.localeCompare(b.day));
}

export function readingLine(f: Forecast): string {
  if (f.days_read === 0) return f.enabled ? 'Reading starts within five minutes.' : 'Nothing is read from the DMS yet.';
  const read = `${plural(f.days_read, 'past day')} read from the DMS`;
  if (f.days_read > f.of_days) return `${read}.`;
  return f.enabled ? `${read} so far. The rest is read between 9 PM and 6 AM.` : `${read}. Reading is switched off.`;
}

/** What the riders' side of one day comes to. */
export function ridersLine(d: ForecastDay): { text: string; tone: 'short' | 'tight' | 'fine' | 'unknown' } {
  if (d.riders === null) return { text: `${d.needed} needed`, tone: 'unknown' };
  if ((d.short ?? 0) > 0) return { text: `${plural(d.short ?? 0, 'rider')} short`, tone: 'short' };
  if (d.needed_high > d.riders) return { text: `Enough, unless it is a busy one`, tone: 'tight' };
  return { text: 'Enough', tone: 'fine' };
}

/** Why a day differs from others of its weekday, and how much there is to go by. */
export function festivalLine(d: ForecastDay): string {
  if (!d.festival || Math.abs(d.change) < 0.03) return '';
  const how = d.change <= -0.95 ? 'almost nothing booked' : `${Math.round(Math.abs(d.change) * 100)}% ${d.change > 0 ? 'more' : 'fewer'} parcels`;
  return `${d.festival}: ${how}, from ${plural(d.years, 'earlier year')}`;
}

/** The lines beside a circle: riders usually there, two at most and a count of the rest. */
export function spotLabel(spot: RiderSpot): string[] {
  const names = (spot.who ?? []).filter((w) => w.usual).map((w) => w.name);
  return names.length > 2 ? [...names.slice(0, 2), `and ${names.length - 2} more`] : names;
}

/** Every rider seen at an hour, by name, with the place they usually are. */
export function ridersAt(spots: RiderSpot[]): { name: string; spot: number }[] {
  return spots.flatMap((s, spot) => (s.who ?? []).filter((w) => w.usual).map((w) => ({ name: w.name, spot })))
    .sort((a, b) => a.name.localeCompare(b.name));
}

/** Which labels to show so that none covers another, the first ones first. */
export function apart(boxes: { left: number; right: number; top: number; bottom: number }[]): boolean[] {
  const shown: typeof boxes = [];
  return boxes.map((b) => {
    if (shown.some((s) => b.left < s.right && s.left < b.right && b.top < s.bottom && s.top < b.bottom)) return false;
    shown.push(b);
    return true;
  });
}

/** 0.124 => "12%" */
export const percent = (n: number | null) => (n === null ? 'not known' : `${Math.round(n * 100)}%`);
