/** The private NCM balance link, as the server describes it. */
export interface BalanceLink {
  enabled: boolean;
  goal: number;
  pending_cod: number | null;
  pending_cod_parcels: number | null;
  pending_value: number | null;
  pending_value_parcels: number | null;
  read_at: string | null;
  issued_at: string;
  last_payout: { amount: number; on: string } | null;
}

export type BalanceLinkState = 'none' | 'off' | 'waiting' | 'late' | 'on';

/** The sync is hourly, so by now two runs in a row have brought nothing. */
export const LATE_AFTER_MS = 2.5 * 60 * 60 * 1000;

/** One word for where the link stands. */
export function balanceLinkState(link: BalanceLink | null, now = Date.now()): BalanceLinkState {
  if (!link) return 'none';
  if (!link.enabled) return 'off';
  if (!link.read_at) return 'waiting';
  return now - Date.parse(link.read_at) > LATE_AFTER_MS ? 'late' : 'on';
}

/** A read's time on Nepal's clock, whatever clock the browser is set to. */
export function nepalTime(iso: string): string {
  return new Date(iso).toLocaleString('en-US', {
    timeZone: 'Asia/Kathmandu',
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  });
}
