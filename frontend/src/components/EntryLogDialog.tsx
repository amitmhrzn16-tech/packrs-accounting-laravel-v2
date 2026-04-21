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
  field_changes?: Record<string, unknown> | string | null;
  performed_by_name?: string;
  notes?: string;
  created_at: string;
  performed_by_user?: { id: string; name: string } | null;
}

const ACTION_STYLES: Record<string, string> = {
  created: 'bg-blue-100 text-blue-800 border-blue-200',
  updated: 'bg-amber-100 text-amber-800 border-amber-200',
  approved: 'bg-emerald-100 text-emerald-800 border-emerald-200',
  rejected: 'bg-red-100 text-red-800 border-red-200',
  deleted: 'bg-slate-200 text-slate-800 border-slate-300',
};

function parseChanges(raw: EntryLog['field_changes']): Record<string, unknown> | null {
  if (!raw) return null;
  if (typeof raw === 'string') {
    try { return JSON.parse(raw); } catch { return null; }
  }
  return raw;
}

function formatValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'object') return JSON.stringify(v);
  return String(v);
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
    if (!companyId) {
      setLogs([]);
      return;
    }
    (async () => {
      try {
        setLoading(true);
        const params: Record<string, string> = { module, entry_id: String(entryId) };
        const res = await api.get(`/companies/${companyId}/entry-logs`, { params });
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
            <ul className="max-h-96 overflow-y-auto divide-y">
              {logs.map((l) => {
                const changes = parseChanges(l.field_changes);
                const style = ACTION_STYLES[l.action] ?? 'bg-gray-100 text-gray-700 border-gray-200';
                return (
                  <li key={l.id} className="py-3">
                    <div className="flex items-center justify-between">
                      <Badge className={`capitalize ${style}`} variant="outline">{l.action}</Badge>
                      <span className="text-xs text-muted-foreground">{formatDate(l.created_at)}</span>
                    </div>
                    <p className="mt-1 text-sm">
                      by <span className="font-medium">{l.performed_by_name ?? l.performed_by_user?.name ?? 'Unknown user'}</span>
                      {l.notes && <span className="text-muted-foreground"> — {l.notes}</span>}
                    </p>
                    {changes && Object.keys(changes).length > 0 && (
                      <div className="mt-2 rounded-md border bg-muted/30 p-2 text-xs">
                        <div className="mb-1 font-semibold text-muted-foreground">Changes</div>
                        <ul className="space-y-0.5">
                          {Object.entries(changes).map(([field, value]) => (
                            <li key={field} className="flex items-start justify-between gap-2">
                              <span className="capitalize text-muted-foreground">{field.replace(/_/g, ' ')}</span>
                              <span className="font-medium break-all text-right">{formatValue(value)}</span>
                            </li>
                          ))}
                        </ul>
                      </div>
                    )}
                  </li>
                );
              })}
            </ul>
          )}
        </DialogContent>
      </Dialog>
    </>
  );
}
