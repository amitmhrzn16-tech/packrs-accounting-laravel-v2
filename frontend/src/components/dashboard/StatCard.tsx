import { Card } from '@/components/ui/card';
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
    <Card className="p-4 sm:p-6 overflow-hidden">
      <div className="flex items-start justify-between gap-2 sm:gap-3">
        <div className="flex-1 min-w-0">
          <p className="text-xs sm:text-sm font-medium text-gray-600 break-words">{title}</p>
          <p
            className="mt-2 text-base sm:text-lg font-bold text-gray-900 leading-tight tabular-nums break-words"
            title={value}
          >
            {value}
          </p>

          {subtitle && (
            <p className="mt-1 text-xs text-gray-500 break-words">{subtitle}</p>
          )}

          {breakdown && breakdown.length > 0 && (
            <div className="mt-2 space-y-0.5 border-t pt-2">
              {breakdown.map((b, i) => (
                <div key={i} className="flex items-center justify-between gap-2 text-[11px]">
                  <span className="capitalize text-gray-500 truncate">{b.label}</span>
                  <span
                    className={cn(
                      'font-medium tabular-nums',
                      b.tone === 'positive' && 'text-emerald-600',
                      b.tone === 'negative' && 'text-red-600',
                      (!b.tone || b.tone === 'neutral') && 'text-gray-700'
                    )}
                  >
                    {b.value}
                  </span>
                </div>
              ))}
            </div>
          )}

          {change !== undefined && (
            <div className="mt-3 flex items-center gap-1">
              <span
                className={cn(
                  'text-sm font-medium',
                  isPositive && 'text-emerald-600',
                  isNegative && 'text-red-600'
                )}
              >
                {isPositive ? '+' : ''}
                {change.toFixed(1)}%
              </span>
              {changeLabel && (
                <span className="text-xs text-gray-500">{changeLabel}</span>
              )}
            </div>
          )}
        </div>

        <div className="flex h-9 w-9 sm:h-12 sm:w-12 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-600">
          {icon}
        </div>
      </div>
    </Card>
  );
}
