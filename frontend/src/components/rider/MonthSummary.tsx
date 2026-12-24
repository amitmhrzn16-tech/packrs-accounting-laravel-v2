import { useEffect, useState } from 'react';
import { Banknote, CalendarCheck, Coins, HandCoins, ShieldCheck } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { isoDay } from '@/lib/riderParcels';
import { StatCard } from '@/components/dashboard/StatCard';
import { Input } from '@/components/ui/input';

interface Summary {
  month: string;
  salary: {
    monthly: number;
    days_counted: number;
    days_in_month: number;
    per_day: number;
    for_days_counted: number;
    absent_days: number;
    absence_fine: number;
    entered: boolean;
    net: number | null;
    paid: boolean;
    advance_taken_off: number | null;
    ssf: number | null;
  };
  advances: { given_this_month: number; left_to_repay: number };
  cod: { delivered: number; parcels: number; handed_in: number; waiting_for_approval: number };
}

/** The rider's own month: salary by days, SSF, advances and COD. */
export function MonthSummary() {
  const thisMonth = isoDay(new Date()).slice(0, 7);
  const [month, setMonth] = useState(thisMonth);
  const [data, setData] = useState<Summary | null>(null);

  useEffect(() => {
    let current = true;
    api
      .get('/rider/summary', { params: { month } })
      .then((res) => current && setData(res.data))
      .catch(() => current && setData(null));
    return () => {
      current = false;
    };
  }, [month]);

  const s = data?.salary;

  return (
    <section className="space-y-3">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-base font-semibold">My month</h2>
        <Input
          type="month"
          aria-label="Month"
          value={month}
          max={thisMonth}
          onChange={(e) => e.target.value && setMonth(e.target.value)}
          className="w-40"
        />
      </div>
      {!data || !s ? (
        <div className="h-24 animate-pulse rounded-md bg-muted" />
      ) : (
        <div className="grid grid-cols-2 gap-4 md:grid-cols-3">
          <StatCard
            title="Days counted"
            value={`${s.days_counted} of ${s.days_in_month}`}
            subtitle={s.absent_days > 0 ? `${s.absent_days} absent` : undefined}
            icon={<CalendarCheck className="h-4 w-4 text-blue-500" />}
          />
          <StatCard
            title={s.entered ? (s.paid ? 'Salary paid' : 'Salary entered') : 'Salary so far'}
            value={formatCurrency(s.entered ? (s.net ?? 0) : s.for_days_counted)}
            subtitle={
              s.entered
                ? `${formatCurrency(s.advance_taken_off ?? 0)} advance taken off`
                : `${formatCurrency(s.per_day)} a day, before SSF and advances`
            }
            icon={<Banknote className="h-4 w-4 text-emerald-500" />}
          />
          <StatCard
            title="SSF"
            value={s.ssf === null ? 'Not entered yet' : formatCurrency(s.ssf)}
            subtitle={s.ssf === null ? 'Shows once the office enters your salary' : 'Taken from your salary'}
            icon={<ShieldCheck className="h-4 w-4 text-purple-500" />}
          />
          <StatCard
            title="Advances to repay"
            value={formatCurrency(data.advances.left_to_repay)}
            subtitle={`${formatCurrency(data.advances.given_this_month)} given this month`}
            icon={<HandCoins className="h-4 w-4 text-amber-500" />}
          />
          <StatCard
            title="COD collected"
            value={formatCurrency(data.cod.delivered)}
            subtitle={`${data.cod.parcels} parcels, from the DMS`}
            icon={<Coins className="h-4 w-4 text-blue-500" />}
          />
          <StatCard
            title="COD handed in"
            value={formatCurrency(data.cod.handed_in)}
            subtitle={`${formatCurrency(data.cod.waiting_for_approval)} waiting for approval`}
            icon={<Coins className="h-4 w-4 text-emerald-500" />}
          />
        </div>
      )}
    </section>
  );
}
