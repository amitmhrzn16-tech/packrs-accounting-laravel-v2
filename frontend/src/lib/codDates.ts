/** The dates on the COD pages: what picking them shows, and what still has to be fetched. */

/** A day on this device's clock. `toISOString` is still yesterday until 5:45 in the morning in Nepal. */
export function localDay(d: Date = new Date()): string {
  const two = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())}`;
}

export function localDaysAgo(n: number, now: Date = new Date()): string {
  return localDay(new Date(now.getFullYear(), now.getMonth(), now.getDate() - n));
}

export function thisMonth(now: Date = new Date()): { from: string; to: string } {
  return { from: localDay(new Date(now.getFullYear(), now.getMonth(), 1)), to: localDay(now) };
}

/**
 * The list for the dates shown, and what waits for approval outside them.
 *
 * The page opens on a window nobody asked for, so older entries still waiting
 * are added to it. Dates somebody picked are a question: only those days are
 * listed and summed, and the rest is counted beside them, never mixed in.
 */
export function listForDates<T extends { id: string | number }>(
  inDates: T[],
  waiting: T[],
  pickedByHand: boolean,
): { rows: T[]; elsewhere: number } {
  const seen = new Set(inDates.map((r) => String(r.id)));
  const outside = waiting.filter((r) => !seen.has(String(r.id)));

  return pickedByHand ? { rows: inDates, elsewhere: outside.length } : { rows: [...inDates, ...outside], elsewhere: 0 };
}

/** Both dates filled in, in order. A date being typed passes through years like 0002. */
export function wholeRange(from: string, to: string): boolean {
  const day = /^20\d\d-\d\d-\d\d$/;
  return day.test(from) && day.test(to) && from <= to;
}

/** Whether the dates picked have to be asked from the DMS: nothing is kept for them, and they were not asked before. */
export function needsPull(o: { from: string; to: string; kept: number; filtered: boolean; canPull: boolean; asked: Set<string> }): boolean {
  return o.canPull && !o.filtered && o.kept === 0 && wholeRange(o.from, o.to) && !o.asked.has(`${o.from}:${o.to}`);
}
