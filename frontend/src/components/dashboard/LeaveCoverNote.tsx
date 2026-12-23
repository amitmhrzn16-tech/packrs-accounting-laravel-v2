import { useEffect, useState } from 'react';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { coverLine, type LeaveCover } from '@/lib/parcelSorting';

/** Who covers a rider's area for the days asked for, shown before deciding. */
export function LeaveCoverNote({ companyId, leaveId }: { companyId?: string; leaveId: string }) {
  const [cover, setCover] = useState<LeaveCover | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let live = true;
    setCover(null);
    setFailed(false);
    api.get(`/companies/${companyId}/leave-requests/${leaveId}/cover`)
      .then((res) => live && setCover(res.data))
      .catch(() => live && setFailed(true));
    return () => { live = false; };
  }, [companyId, leaveId]);

  if (failed) return <p className="text-sm text-muted-foreground">Could not work out who covers.</p>;
  if (!cover) return <p className="text-sm text-muted-foreground">Working out who covers…</p>;
  if (!cover.has_area) return null;

  return (
    <div className="space-y-2 rounded-md border p-3 text-sm">
      <p>
        <span className="font-medium">{cover.area}</span> usually has about {cover.usual} parcels a day.
        {!!cover.holding && ` This rider still holds ${cover.holding} parcels, to hand back before the leave starts.`}
      </p>
      <ul className="space-y-1">
        {(cover.days ?? []).map((d) => (
          <li key={d.date} className={d.verdict === 'ok' ? 'text-muted-foreground' : 'text-amber-700 dark:text-amber-400'}>
            {formatDate(d.date)}: {coverLine(d)}
          </li>
        ))}
      </ul>
    </div>
  );
}
