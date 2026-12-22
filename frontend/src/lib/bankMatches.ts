/** What the server makes of a bank statement, and what a person sends back. */

export type MatchState = 'certain' | 'likely' | 'check' | 'differs' | 'repeat' | 'returned';

export interface StatementLine {
  id: string;
  date: string;
  description: string;
  debit: number;
  credit: number;
}

export interface MatchedEntry {
  type: string;
  id: string;
  date: string;
  title: string;
  reference?: string | null;
  amount: number;
  status?: string | null;
}

export interface SuggestedMatch {
  kind: string;
  state: MatchState;
  reason: string;
  difference: number;
  lines: StatementLine[];
  entries: MatchedEntry[];
  /** The payments that already covered this settlement, for a repeat. */
  earlier: StatementLine[];
}

export interface BankReview {
  message?: string;
  from?: string;
  to?: string;
  lines?: number;
  already_matched?: number;
  statement_covers?: { from: string; to: string }[];
  groups: SuggestedMatch[];
  unmatched: StatementLine[];
  cashouts_without_payment: MatchedEntry[];
}

export interface ConfirmRequest {
  lines: string[];
  entries: { type: string; id: string }[];
  note?: string;
}

export const lineAmount = (line: StatementLine): number => line.debit || line.credit;

export const matchAmount = (match: SuggestedMatch): number =>
  match.lines.reduce((sum, line) => sum + lineAmount(line), 0);

/** A repeat, or an amount that does not agree, is a decision: the server wants to know why. */
export const needsNote = (match: SuggestedMatch): boolean =>
  match.state === 'repeat' || match.state === 'differs';

export function toConfirm(match: SuggestedMatch, note?: string): ConfirmRequest {
  const request: ConfirmRequest = {
    lines: match.lines.map((l) => l.id),
    entries: match.entries.map((e) => ({ type: e.type, id: e.id })),
  };
  return note?.trim() ? { ...request, note: note.trim() } : request;
}

export function byState(groups: SuggestedMatch[]): Record<MatchState, SuggestedMatch[]> {
  const sorted: Record<MatchState, SuggestedMatch[]> = {
    certain: [], likely: [], check: [], differs: [], repeat: [], returned: [],
  };
  for (const group of groups) sorted[group.state]?.push(group);
  return sorted;
}

/** The server takes 500 matches at a time. */
export function inBatches<T>(items: T[], size = 500): T[][] {
  const batches: T[][] = [];
  for (let i = 0; i < items.length; i += size) batches.push(items.slice(i, i + size));
  return batches;
}

/** Days inside the period that no uploaded statement speaks for. */
export function gaps(review: BankReview): { from: string; to: string }[] {
  const covers = review.statement_covers ?? [];
  const found: { from: string; to: string }[] = [];
  for (let i = 1; i < covers.length; i++) {
    found.push({ from: shift(covers[i - 1].to, 1), to: shift(covers[i].from, -1) });
  }
  return found;
}

function shift(day: string, by: number): string {
  const date = new Date(`${day}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + by);
  return date.toISOString().slice(0, 10);
}
