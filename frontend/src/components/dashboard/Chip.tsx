import type { ReactNode } from 'react';
import { X } from 'lucide-react';

/** A name in a list, with a cross to take it out. */
export function Chip({ children, onRemove, label }: { children: ReactNode; onRemove?: () => void; label: string }) {
  return (
    <span className="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs">
      {children}
      {onRemove && (
        <button type="button" onClick={onRemove} aria-label={`Remove ${label}`} className="tap text-muted-foreground hover:text-destructive">
          <X className="h-3 w-3" />
        </button>
      )}
    </span>
  );
}
