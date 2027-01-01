import { useEffect, useState } from 'react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { codText, dayText, PARCEL_STATE, roughAnswer, type ClaimDay, type ClaimDeliveries } from '@/lib/riderDeliveries';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Props {
  companyId?: string;
  voucherId: string;
  /** What the rider wrote when they sent a claim over their limit. */
  reason?: string | null;
}

function DayRow({ d, now, withCod }: { d: ClaimDay; now?: boolean; withCod?: boolean }) {
  return (
    <tr className={now ? 'border-b bg-amber-50 font-medium text-amber-900' : 'border-b last:border-0'}>
      <td className="whitespace-nowrap px-2 py-1.5">{formatDate(d.date)}</td>
      <td className="px-2 py-1.5 text-right tabular-nums">
        {d.claimed > 0 ? formatCurrency(d.claimed) : '—'}
      </td>
      {d.delivered === null ? (
        <td colSpan={3} className="px-2 py-1.5 text-right font-normal text-muted-foreground">
          No DMS data
        </td>
      ) : (
        <>
          <td className="px-2 py-1.5 text-right tabular-nums">{d.delivered}</td>
          <td className="px-2 py-1.5 text-right tabular-nums">{d.returned}</td>
          <td className="px-2 py-1.5 text-right tabular-nums">
            {d.per_parcel === null ? '—' : formatCurrency(d.per_parcel)}
          </td>
        </>
      )}
      {withCod && (
        <td className={`px-2 py-1.5 text-right tabular-nums ${(d.cod?.difference ?? 0) < 0 ? 'text-red-600' : ''}`}>
          {d.cod ? formatCurrency(d.cod.difference) : '—'}
        </td>
      )}
    </tr>
  );
}

/** What the rider delivered on a claim's day and on the days before, for a rough check. */
export default function RiderClaimDeliveries({ companyId, voucherId, reason }: Props) {
  const [found, setFound] = useState<ClaimDeliveries | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let current = true;
    setFound(null);
    setFailed(false);

    api
      .get(`/companies/${companyId}/expense-vouchers/${voucherId}/deliveries`)
      .then((res) => {
        if (current) setFound(res.data as ClaimDeliveries);
      })
      .catch(() => {
        if (current) setFailed(true);
      });

    return () => {
      current = false;
    };
  }, [companyId, voucherId]);

  const withCod = !!found?.parcels;
  const answer = found?.linked ? roughAnswer(found) : null;

  return (
    <section className="rounded-md border p-3 text-sm">
      <h3 className="font-medium">Deliveries that day and before</h3>
      {reason && <p className="mt-1 break-words text-xs">Rider&apos;s reason: {reason}</p>}

      {failed ? (
        <p className="mt-1 text-xs text-muted-foreground">The deliveries could not be loaded.</p>
      ) : !found ? (
        <LoadingRows rows={2} />
      ) : (
        <>
          {found.linked ? (
            <p className="mt-1 text-xs text-muted-foreground">
              {dayText(found)}
              {found.day.still_out ? ` ${found.day.still_out} still out.` : ''}
              {found.day.delivered !== null && !found.read_whole
                ? ' The DMS was not read after this day ended, so more may come.'
                : ''}
            </p>
          ) : (
            <p className="mt-1 text-xs text-muted-foreground">
              The DMS has no parcels under this rider&apos;s name. Only the claims are shown.
            </p>
          )}
          {codText(found) && <p className="mt-1 text-xs text-muted-foreground">{codText(found)}</p>}
          {answer && <p className="mt-1 text-xs font-medium">{answer}</p>}

          <div className="mt-2 overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="border-b text-left text-muted-foreground">
                  <th className="px-2 py-1.5 font-medium">Day</th>
                  <th className="px-2 py-1.5 text-right font-medium">{found.label}</th>
                  <th className="px-2 py-1.5 text-right font-medium">Delivered</th>
                  <th className="px-2 py-1.5 text-right font-medium">Returned</th>
                  <th className="px-2 py-1.5 text-right font-medium">Per parcel</th>
                  {withCod && <th className="px-2 py-1.5 text-right font-medium">COD difference</th>}
                </tr>
              </thead>
              <tbody>
                <DayRow d={found.day} now withCod={withCod} />
                {found.earlier.map((d) => (
                  <DayRow key={d.date} d={d} withCod={withCod} />
                ))}
              </tbody>
            </table>
          </div>
          {found.earlier.length === 0 && (
            <p className="mt-2 text-xs text-muted-foreground">No earlier days to compare with.</p>
          )}

          {found.parcels && found.parcels.length > 0 && (
            <details className="mt-2">
              <summary className="cursor-pointer text-xs font-medium">
                See the {found.parcels.length === 1 ? 'parcel' : `${found.parcels.length} parcels`} of {formatDate(found.day.date)}
              </summary>
              <ul className="mt-1 max-h-56 divide-y overflow-y-auto rounded-md border text-xs">
                {found.parcels.map((p) => (
                  <li key={p.tracking} className="flex items-start justify-between gap-3 px-2 py-1.5">
                    <div className="min-w-0">
                      <p className="break-words">{p.address || 'No address'}</p>
                      <p className="break-words text-muted-foreground">
                        {p.tracking}
                        {p.vendor ? ` · ${p.vendor}` : ''}
                      </p>
                    </div>
                    <div className="shrink-0 text-right">
                      <p className="tabular-nums">{formatCurrency(p.cod)}</p>
                      <p className="text-muted-foreground">{PARCEL_STATE[p.state]}</p>
                    </div>
                  </li>
                ))}
              </ul>
            </details>
          )}
        </>
      )}
    </section>
  );
}
