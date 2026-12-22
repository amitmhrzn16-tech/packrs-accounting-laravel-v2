/** The private NCM balance link, as the server describes it. */
export interface BalanceLink {
  enabled: boolean;
  goal: number;
  pending_cod: number | null;
  pending_cod_parcels: number | null;
  pending_value: number | null;
  pending_value_parcels: number | null;
  read_at: string | null;
  last_attempted_at: string | null;
  last_error: string | null;
  /** Set once NCM has turned the sign-in away three times in a row. */
  stopped_at: string | null;
  issued_at: string;
}

export type BalanceLinkState = 'none' | 'off' | 'stopped' | 'failing' | 'waiting' | 'on';

/**
 * One word for where the link stands. Off comes first: somebody who switched it
 * off does not need to hear that it had been failing.
 */
export function balanceLinkState(link: BalanceLink | null): BalanceLinkState {
  if (!link) return 'none';
  if (!link.enabled) return 'off';
  if (link.stopped_at) return 'stopped';
  if (link.last_error) return 'failing';
  return link.read_at ? 'on' : 'waiting';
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
