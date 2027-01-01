import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { cn } from "@/lib/utils";

const badgeVariants = cva(
  "inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-xs font-medium focus:outline-none focus:ring-2 focus:ring-ring focus:ring-offset-2",
  {
    variants: {
      variant: {
        default: "border-transparent bg-primary/10 text-primary",
        secondary: "border-transparent bg-secondary text-secondary-foreground",
        destructive: "border-transparent bg-red-100 text-red-800",
        outline: "text-foreground",
        success: "border-transparent bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-400",
        warning: "border-transparent bg-amber-100 text-amber-900 dark:bg-amber-900/30 dark:text-amber-400",
      },
    },
    defaultVariants: { variant: "default" },
  }
);

/**
 * Words that name a state. Pages pick a badge's variant for themselves, and most
 * gave "approved" the loudest one and "pending", the one somebody has to act on,
 * the quietest. The word decides instead: settled is plain text with a dot, and
 * only what waits or went wrong gets a filled badge.
 */
const TONES = {
  settled: { badge: "border-transparent bg-transparent px-0 text-foreground", dot: "bg-emerald-500" },
  waiting: { badge: "border-transparent bg-amber-100 text-amber-900", dot: "bg-amber-500" },
  wrong: { badge: "border-transparent bg-red-100 text-red-800", dot: "bg-red-500" },
  off: { badge: "border-transparent bg-transparent px-0 text-muted-foreground", dot: "bg-gray-400" },
};

const STATES: Record<string, keyof typeof TONES> = {
  approved: "settled", given: "settled", completed: "settled", paid: "settled", active: "settled", verified: "settled",
  resolved: "settled", posted: "settled", matched: "settled", present: "settled", success: "settled", delivered: "settled",
  pending: "waiting", due: "waiting", "awaiting check": "waiting", open: "waiting", running: "waiting",
  rejected: "wrong", failed: "wrong", interrupted: "wrong", absent: "wrong", error: "wrong",
  inactive: "off", closed: "off", cancelled: "off", draft: "off",
};

export interface BadgeProps extends React.HTMLAttributes<HTMLDivElement>, VariantProps<typeof badgeVariants> {}

function Badge({ className, variant, children, ...props }: BadgeProps) {
  const state = typeof children === "string" ? STATES[children.trim().toLowerCase()] : undefined;
  const tone = state && TONES[state];

  return (
    <div
      className={cn(badgeVariants({ variant }), tone && [tone.badge, "whitespace-nowrap"], className)}
      {...props}
    >
      {tone && <span aria-hidden="true" className={cn("h-1.5 w-1.5 shrink-0 rounded-full", tone.dot)} />}
      {/* The word as the page gave it, with a capital for the eye only. */}
      {tone ? <span className="inline-block first-letter:uppercase">{children}</span> : children}
    </div>
  );
}

export { Badge, badgeVariants };
