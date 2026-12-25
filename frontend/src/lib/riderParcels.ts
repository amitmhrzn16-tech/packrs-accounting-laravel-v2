/** One of the rider's own parcels, as the DMS last showed it. */
export interface RiderParcel {
  tracking: string;
  vendor: string | null;
  customer_name: string | null;
  customer_phone: string | null;
  customer_address: string | null;
  amount: number;
  prepaid: boolean;
  status: string | null;
  state: 'out' | 'delivered' | 'back';
  date: string | null;
}

export const STATE_TEXT: Record<RiderParcel['state'], string> = {
  out: 'With you',
  delivered: 'Delivered',
  back: 'Not delivered',
};

/** "4:10 PM", or with the day when it was not read today. */
export function readAtText(at: string | null, now = new Date()): string {
  if (!at) return 'The DMS has not been read for this day yet.';
  const d = new Date(at);
  const time = d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
  const sameDay = d.toDateString() === now.toDateString();
  const day = sameDay ? '' : ` on ${d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}`;
  return `Read from the DMS at ${time}${day}.`;
}

export function isoDay(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

export function shiftDay(day: string, by: number): string {
  const [y, m, d] = day.split('-').map(Number);
  return isoDay(new Date(y, m - 1, d + by));
}
