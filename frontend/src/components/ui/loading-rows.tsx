/** Holds the place of a list while it loads, so the page does not jump. */
export function LoadingRows({ rows = 3 }: { rows?: number }) {
  return (
    <div role="status" className="space-y-3 py-2">
      <span className="sr-only">Loading…</span>
      {Array.from({ length: rows }, (_, i) => (
        <div key={i} className="h-12 animate-pulse rounded-md bg-muted" />
      ))}
    </div>
  );
}
