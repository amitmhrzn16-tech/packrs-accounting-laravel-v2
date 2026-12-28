/**
 * What a figure is about, read from its title, so the same kind of figure has
 * the same mark on every page and can be found without reading.
 */
const KINDS: [RegExp, string][] = [
  [/reject|absent|cancel|fail/i, 'bg-red-100 text-red-700'],
  [/pending|missed|awaiting|unpaid|\bdue\b|outstanding|to repay|unmatched|in transit|ongoing|to be collected|to bill|gap|difference/i, 'bg-amber-100 text-amber-700'],
  [/income|revenue|earned|received|recovered|collected|handed in|transferred|released|approved|verified|\bpresent|matched|paid (staff|days)|delivered/i, 'bg-emerald-100 text-emerald-700'],
  [/expense|cash ?out|cashed out|deduction|payroll|salar(y|ies) paid|^advances$|total (paid|given|sent)|charges paid/i, 'bg-red-50 text-red-600'],
];

export function kindOf(title: string, value: string): string {
  const kind = KINDS.find(([words]) => words.test(title));
  if (!kind) return 'bg-primary/10 text-primary';
  // Nothing rejected and nothing waiting is nothing to look at.
  const alarm = kind === KINDS[0] || kind === KINDS[1];
  return alarm && !/[1-9]/.test(value) ? 'bg-muted text-muted-foreground' : kind[1];
}
