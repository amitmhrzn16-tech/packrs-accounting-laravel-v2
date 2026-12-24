import { Card } from '@/components/ui/card';
import { kindOf } from '@/lib/figureKind';
import { cn } from '@/lib/utils';

interface StatCardProps {
  title: string;
  value: string;
  icon: React.ReactNode;
  subtitle?: string;
  change?: number;
  changeLabel?: string;
  breakdown?: Array<{ label: string; value: string; tone?: 'positive' | 'negative' | 'neutral' }>;
}

/**
 * One figure. A grid holding nothing but these draws them as a single panel
 * split by thin lines (see index.css), which is what data-stat is for.
 */
export function StatCard({
  title,
  value,
  icon,
  subtitle,
  change,
  changeLabel,
  breakdown,
}: StatCardProps) {
  const isPositive = change !== undefined && change >= 0;
  const isNegative = change !== undefined && change < 0;

  return (
    <Card data-stat="" className="p-4 sm:p-5">
      <div className="flex items-start justify-between gap-2">
        <p className="min-w-0 break-words text-[13px] leading-5 text-muted-foreground">{title}</p>
        <span aria-hidden="true" className={cn('flex h-8 w-8 shrink-0 items-center justify-center rounded-md [&_svg]:h-4 [&_svg]:w-4 [&_svg]:text-current', kindOf(title, value))}>
          {icon}
        </span>
      </div>

      {/* The figure has the whole width, so a lakh fits half a phone unbroken. */}
      <p
        className="mt-1 break-words text-[17px] font-semibold leading-snug tracking-tight tabular-nums sm:text-xl"
        title={value}
        // A zero before the reads are back is not yet a figure (see index.css).
        data-zero={/[1-9]/.test(value) ? undefined : ''}
      >
        {value}
      </p>

      {subtitle && <p className="mt-0.5 break-words text-xs text-muted-foreground">{subtitle}</p>}

      {breakdown && breakdown.length > 0 && (
        <div className="mt-3 space-y-1 border-t pt-2.5">
          {breakdown.map((b, i) => (
            <div key={i} className="flex flex-wrap items-baseline justify-between gap-x-2 text-xs">
              <span className="capitalize text-muted-foreground">{b.label}</span>
              <span
                className={cn(
                  'tabular-nums',
                  b.tone === 'positive' && 'text-emerald-600',
                  b.tone === 'negative' && 'text-red-600',
                )}
              >
                {b.value}
              </span>
            </div>
          ))}
        </div>
      )}

      {change !== undefined && (
        <p className="mt-2 text-xs text-muted-foreground">
          <span
            className={cn('font-medium', isPositive && 'text-emerald-600', isNegative && 'text-red-600')}
          >
            {isPositive ? '+' : ''}
            {change.toFixed(1)}%
          </span>
          {changeLabel && ` ${changeLabel}`}
        </p>
      )}
    </Card>
  );
}
