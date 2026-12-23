import { useEffect, useState } from 'react';
import { Phone } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { CALL_LABELS, type CallResult } from '@/lib/parcelSorting';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

interface CallRow {
  id: string;
  tracking: string;
  customer_name: string | null;
  customer_phone: string | null;
  customer_address: string | null;
  amount: string | null;
  days_waited: number;
  call_result: CallResult | null;
  call_note: string | null;
}

/** Today's receivers, in the order to ring them before setting off. */
export default function RiderCallListPage() {
  const [rows, setRows] = useState<CallRow[]>([]);
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    api.get('/rider/call-list')
      .then((res) => setRows(res.data.parcels))
      .catch(() => toast.error('Failed to load your call list'))
      .finally(() => setLoading(false));
  }, []);

  async function note(row: CallRow, call_result: CallResult) {
    try {
      const res = await api.post(`/rider/call-list/${row.id}`, { call_result, call_note: notes[row.id] ?? row.call_note });
      setRows((all) => all.map((r) => (r.id === row.id ? { ...r, ...res.data } : r)));
    } catch {
      toast.error('Failed to save');
    }
  }

  const left = rows.filter((r) => !r.call_result).length;

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-2xl font-bold">Call list</h1>
        <p className="text-sm text-muted-foreground">
          {loading ? 'Loading…' : rows.length === 0 ? 'No parcels for you yet today.' : `${left} of ${rows.length} still to call.`}
        </p>
      </div>
      {rows.map((r, i) => (
        <Card key={r.id}>
          <CardContent className="space-y-3 pt-6">
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="font-medium">{i + 1}. {r.customer_name || r.tracking}</p>
                <p className="break-words text-sm text-muted-foreground">{r.customer_address}</p>
                <p className="text-xs text-muted-foreground">
                  {r.tracking}{r.amount && ` · Rs ${Number(r.amount).toLocaleString()}`}
                  {r.days_waited > 0 && ` · waited ${r.days_waited} day${r.days_waited > 1 ? 's' : ''}`}
                </p>
              </div>
              {r.customer_phone && (
                <Button asChild size="sm"><a href={`tel:${r.customer_phone}`}><Phone className="mr-2 h-4 w-4" /> Call</a></Button>
              )}
            </div>
            <Input placeholder="Note, e.g. home after 5" value={notes[r.id] ?? r.call_note ?? ''}
              onChange={(e) => setNotes({ ...notes, [r.id]: e.target.value })} />
            <div className="flex flex-wrap gap-2">
              {(Object.keys(CALL_LABELS) as CallResult[]).map((c) => (
                <Button key={c} size="sm" variant={r.call_result === c ? 'default' : 'outline'} onClick={() => note(r, c)}>
                  {CALL_LABELS[c]}
                </Button>
              ))}
            </div>
          </CardContent>
        </Card>
      ))}
    </div>
  );
}
