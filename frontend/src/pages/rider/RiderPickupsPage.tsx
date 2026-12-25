import { useEffect, useState } from 'react';
import { Phone } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { PICKUP_TEXT, type PickupStatus, type Slot } from '@/lib/pickups';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Row {
  id: string;
  vendor: string | null;
  phone: string | null;
  slot: Slot;
  status: PickupStatus;
  expected: number | null;
  inside: number | null;
  outside: number | null;
  note: string | null;
  checked: boolean;
}

/** Today's vendors to pick up from, and how many parcels each gave. */
export default function RiderPickupsPage() {
  const [rows, setRows] = useState<Row[] | null>(null);

  useEffect(() => {
    api.get('/rider/pickups').then((res) => setRows(res.data.pickups)).catch(() => toast.error('Failed to load your pickups'));
  }, []);

  const left = rows?.filter((r) => r.status === 'scheduled').length ?? 0;

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-2xl font-bold">My pickups</h1>
        {!!rows?.length && <p className="text-sm text-muted-foreground">{left} of {rows.length} still to pick up today.</p>}
      </div>
      {rows === null && <LoadingRows />}
      {rows?.length === 0 && <EmptyState title="No pickups for you yet today">They show here as vendors say yes in the morning.</EmptyState>}
      {rows?.map((r) => (
        <PickupCard key={r.id} row={r} onSaved={(n) => setRows((all) => all && all.map((x) => (x.id === n.id ? n : x)))} />
      ))}
    </div>
  );
}

function PickupCard({ row, onSaved }: { row: Row; onSaved: (row: Row) => void }) {
  const [inside, setInside] = useState(row.inside?.toString() ?? '');
  const [outside, setOutside] = useState(row.outside?.toString() ?? '');
  const [note, setNote] = useState(row.note ?? '');
  const [saving, setSaving] = useState(false);

  async function save(status: PickupStatus) {
    try {
      setSaving(true);
      const res = await api.put(`/rider/pickups/${row.id}`, {
        status, note: note || null,
        inside: status === 'picked' ? Number(inside || 0) : null, outside: status === 'picked' ? Number(outside || 0) : null,
      });
      onSaved(res.data);
      toast.success('Saved');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save');
    } finally {
      setSaving(false);
    }
  }

  return (
    <Card>
      <CardContent className="space-y-3 pt-6">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0">
            <p className="break-words font-medium">{row.vendor}</p>
            <p className="text-sm text-muted-foreground">
              <span className="inline-block first-letter:uppercase">{row.slot}</span>
              {row.expected !== null && `, about ${row.expected} parcels`}
            </p>
          </div>
          {row.status !== 'scheduled'
            ? <Badge variant={row.status === 'missed' ? 'destructive' : 'success'}>{PICKUP_TEXT[row.status]}</Badge>
            : row.phone && <Button asChild size="sm" variant="outline"><a href={`tel:${row.phone}`}><Phone className="mr-2 h-4 w-4" /> Call</a></Button>}
        </div>
        {row.checked ? (
          <p className="text-sm text-muted-foreground">Checked by the office: {row.inside ?? 0} inside, {row.outside ?? 0} outside the valley.</p>
        ) : (
          <>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <Label htmlFor={`in-${row.id}`}>Inside valley</Label>
                <Input id={`in-${row.id}`} type="number" inputMode="numeric" min={0} value={inside} onChange={(e) => setInside(e.target.value)} />
              </div>
              <div className="space-y-1">
                <Label htmlFor={`out-${row.id}`}>Outside valley</Label>
                <Input id={`out-${row.id}`} type="number" inputMode="numeric" min={0} value={outside} onChange={(e) => setOutside(e.target.value)} />
              </div>
            </div>
            <Input aria-label="Note" placeholder="Note, e.g. shop was closed" value={note} onChange={(e) => setNote(e.target.value)} />
            <div className="flex flex-wrap gap-2">
              <Button disabled={saving || Number(inside || 0) + Number(outside || 0) === 0} onClick={() => save('picked')}>Picked up</Button>
              <Button variant="outline" disabled={saving} onClick={() => save('missed')}>Could not pick up</Button>
            </div>
          </>
        )}
      </CardContent>
    </Card>
  );
}
