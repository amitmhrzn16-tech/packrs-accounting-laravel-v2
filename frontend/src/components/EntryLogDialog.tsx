import { useEffect, useState } from 'react';
import { History, ClipboardList } from 'lucide-react';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

interface EntryLog {
  id: number;
  module: string;
  entry_id: string;
  action: string;
  field_changes?: unknown;
  performed_by_name?: string;
  notes?: string;
  created_at: string;
  user?: { id: string; name: string };
}

interface Props {
  module: string;
  entryId: string | number;
  companyId?: string;
  label?: string;
}

export default function EntryLogDialog({ module, entryId, companyId, label }: Props) {
  const [open, setOpen] = useState(false);
  const [logs, setLogs] = useState<EntryLog[]>([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!open) return;
    (async () => {
      try {
        setLoading(true);
        const params: Record<string, string> = { module, entry_id: String(entryId) };
        if (companyId) params.company_id = companyId;
        const res = await api.get('/entry-logs', { params });
        const payload = res.data?.data ?? res.data;
        setLogs(Array.isArray(payload) ? payload : []);
      } catch {
        setLogs([]);
      } finally {
        setLoading(false);
      }
    })();
  }, [open, module, entryId, companyId]);

  return (
    <>
      <Button
        size="sm"
        variant="ghost"
        onClick={() => setOpen(true)}
        title="View change history"
      >
        <History className="h-3.5 w-3.5" />
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <ClipboardList className="h-4 w-4" />
              {label ?? 'Change History'}
            </DialogTitle>
          </DialogHeader>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : logs.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No activity recorded.</p>
          ) : (
            <ul className="max-h-80 overflow-y-auto divide-y">
              {logs.map((l) => (
                <li key={l.id} className="py-3">
                  <div className="flex items-center justify-between">
                    <Badge variant="outline" className="capitalize">{l.action}</Badge>
                    <span className="text-xs text-muted-foreground">{formatDate(l.created_at)}</span>
                  </div>
                  <p className="mt-1 text-sm">
                    {l.performed_by_name ?? l.user?.name ?? 'Unknown user'}
                    {l.notes && <span className="text-muted-foreground"> — {l.notes}</span>}
                  </p>
                </li>
              ))}
            </ul>
          )}
        </DialogContent>
      </Dialog>
    </>
  );
}
