export interface RiderAlert {
  id: string;
  kind: 'pickup' | 'pickup_off' | 'rejected' | 'missed';
  title: string;
  body: string;
  link: string | null;
  read_at: string | null;
  created_at: string;
}

/** Popping up more than this at once would cover the screen. The rest are under the bell. */
const AT_ONCE = 3;
const KEEP = 60;

const key = (riderId: string) => `rider-alerts-popped:${riderId}`;

function popped(riderId: string): string[] {
  try {
    const ids = JSON.parse(localStorage.getItem(key(riderId)) ?? '[]');
    return Array.isArray(ids) ? ids : [];
  } catch {
    return [];
  }
}

/** Unread alerts not popped up on this device yet, oldest first, marked as popped. */
export function takeNew(riderId: string, alerts: RiderAlert[]): RiderAlert[] {
  const before = popped(riderId);
  const fresh = alerts.filter((a) => a.read_at === null && !before.includes(a.id));
  if (fresh.length === 0) return [];
  try {
    localStorage.setItem(key(riderId), JSON.stringify([...before, ...fresh.map((a) => a.id)].slice(-KEEP)));
  } catch {
    // Not kept, so it pops up again after a reload. Better than not at all.
  }
  return fresh.slice(0, AT_ONCE).reverse();
}

/** "9+" once two digits would not fit the badge. */
export function badge(unread: number): string | null {
  if (unread <= 0) return null;
  return unread > 9 ? '9+' : String(unread);
}

/** How long ago, in the few words a list has room for. */
export function ago(at: string, now = Date.now()): string {
  const minutes = Math.max(0, Math.floor((now - new Date(at).getTime()) / 60_000));
  if (minutes < 1) return 'Just now';
  if (minutes < 60) return `${minutes} min ago`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `${hours} h ago`;
  const days = Math.floor(hours / 24);
  return `${days} ${days === 1 ? 'day' : 'days'} ago`;
}
