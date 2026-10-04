/**
 * Reading a sync log row honestly, including when it lies about itself.
 *
 * `dms_sync_logs.status` is written twice: `running` before the fetch and
 * `completed`/`failed` after it, both inside the same PHP request. A request
 * that dies in between — a web-server or PHP-FPM time limit, a worker restart,
 * a deploy landing mid-sync — never runs the second write, and nothing else in
 * the app could. So the row keeps claiming to be running, for ever.
 *
 * The next sync now closes those out server-side, but until one runs the page
 * has to be able to disbelieve the status, or it renders a spinner for a
 * process that died last week and the operator is told the sync is "running"
 * while nothing is happening.
 */

/** The same window DmsSyncService uses, so the two never disagree. */
export const ABANDONED_AFTER_MS = 30 * 60 * 1000;

export interface SyncLogTimes {
  status: string;
  started_at?: string | null;
  completed_at?: string | null;
}

/**
 * True when a row says `running` but cannot be.
 *
 * Deliberately conservative: a row with a completion time is finished whatever
 * its status says, an unparseable or missing start time is not evidence of
 * anything, and anything inside the window may genuinely still be working. The
 * cost of a false positive — telling someone a live sync is dead — is higher
 * than the cost of waiting another few minutes to say so.
 */
export function isAbandonedRun(log: SyncLogTimes, now: number = Date.now()): boolean {
  if (log.status !== 'running' || log.completed_at) return false;

  const started = log.started_at ? new Date(log.started_at).getTime() : NaN;
  if (Number.isNaN(started)) return false;

  return now - started > ABANDONED_AFTER_MS;
}

/**
 * What to say about a run that was cut off, since the row carries no reason:
 * whatever ended it did so from outside PHP, where nothing could write one.
 */
export const ABANDONED_RUN_REASON =
  'This run never finished — the process ended while it was still working, so it could not '
  + 'record its own reason. That is a web-server or PHP time limit, a worker restart or a '
  + 'deploy landing mid-sync. Try a narrower date range, or raise the request time limit on '
  + 'the server.';
