import { useEffect, useState } from 'react';
import { ImageOff } from 'lucide-react';
import api from '@/lib/api';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

type Status = 'verified' | 'pending' | 'rejected';

interface Tally {
  entries: number;
  photos: number;
  bytes: number;
}

interface PhotoCount {
  auto_delete: boolean;
  days: number;
  counted_at: string | null;
  statuses: Record<Status, Tally>;
  photos: number;
  bytes: number;
  /** Photos in the other companies. Null unless a super admin is asking. */
  other_companies_photos: number | null;
  can_delete: boolean;
}

const ROWS: Array<{ key: Status; label: string }> = [
  { key: 'verified', label: 'Verified' },
  { key: 'pending', label: 'Pending' },
  { key: 'rejected', label: 'Rejected' },
];

function megabytes(bytes: number): string {
  return `${(bytes / 1048576).toLocaleString('en-US', { maximumFractionDigits: 1 })} MB`;
}

/**
 * What the seven-day photo clean-up would delete, for the admin deciding
 * whether to switch it on. It counts and nothing else: there is no delete
 * button here on purpose. Once the clean-up is on, the card is gone.
 */
export default function ExchangePhotoCount({ companyId }: { companyId: string }) {
  const [count, setCount] = useState<PhotoCount | null>(null);

  useEffect(() => {
    let cancelled = false;
    setCount(null);
    api
      .get<PhotoCount>(`/companies/${companyId}/exchange-orders/photo-count`)
      .then((res) => {
        if (!cancelled) setCount(res.data);
      })
      .catch(() => {
        // The page is about the entries; without the count it still works.
      });
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  if (!count || count.auto_delete) return null;

  if (!count.counted_at) {
    return (
      <Card>
        <CardContent className="pt-6 text-sm text-muted-foreground">
          The old photos are being counted. Refresh this page in about ten minutes.
        </CardContent>
      </Card>
    );
  }

  return (
    <Card>
      <CardHeader className="pb-2">
        <CardTitle className="flex items-center gap-2 text-base">
          <ImageOff className="h-4 w-4" />
          {count.photos.toLocaleString('en-US')} photos are more than {count.days} days old
          ({megabytes(count.bytes)})
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-2 text-sm">
        <table className="w-full max-w-md">
          <thead>
            <tr className="text-left text-xs text-muted-foreground">
              <th className="font-medium">Status</th>
              <th className="text-right font-medium">Entries</th>
              <th className="text-right font-medium">Photos</th>
              <th className="text-right font-medium">Size</th>
            </tr>
          </thead>
          <tbody>
            {ROWS.map(({ key, label }) => (
              <tr key={key}>
                <td>{label}</td>
                <td className="text-right">{count.statuses[key].entries.toLocaleString('en-US')}</td>
                <td className="text-right">{count.statuses[key].photos.toLocaleString('en-US')}</td>
                <td className="text-right">{megabytes(count.statuses[key].bytes)}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="text-xs text-muted-foreground">
          This is only a count. Automatic deleting is off, and nothing has been deleted. Counted{' '}
          {new Date(count.counted_at).toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' })}.
          {(count.other_companies_photos ?? 0) > 0 && (
            <> Your other companies have {count.other_companies_photos!.toLocaleString('en-US')} more.</>
          )}
        </p>
        {!count.can_delete && (
          <p className="text-xs text-amber-600">
            The server is not allowed to delete these files yet. That needs fixing before deleting is
            switched on.
          </p>
        )}
      </CardContent>
    </Card>
  );
}
