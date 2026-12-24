import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { History, Filter, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { actorLabel } from '@/lib/entryLogActor';
import { formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface EntryLog {
  id: number;
  module: string;
  entry_id: string;
  action: string;
  field_changes?: Record<string, unknown> | string | null;
  performed_by?: string;
  performed_by_name?: string;
  performed_by_type?: string | null;
  via?: string | null;
  via_name?: string | null;
  notes?: string;
  created_at: string;
  performed_by_user?: { id: string; name: string; email?: string } | null;
}

interface Facets {
  modules: string[];
  actions: string[];
  users: { id: string; name: string }[];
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

export default function AuditLogPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [logs, setLogs] = useState<EntryLog[]>([]);
  const [facets, setFacets] = useState<Facets>({ modules: [], actions: [], users: [] });
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);
  const [total, setTotal] = useState(0);
  const [expandedId, setExpandedId] = useState<number | null>(null);

  const [moduleFilter, setModuleFilter] = useState<string>('all');
  const [actionFilter, setActionFilter] = useState<string>('all');
  const [userFilter, setUserFilter] = useState<string>('all');
  const [startDate, setStartDate] = useState<string>('');
  const [endDate, setEndDate] = useState<string>('');

  useEffect(() => {
    if (!companyId) return;
    api
      .get(`/companies/${companyId}/entry-logs/facets`)
      .then((res) => {
        setFacets({
          modules: Array.isArray(res.data?.modules) ? res.data.modules : [],
          actions: Array.isArray(res.data?.actions) ? res.data.actions : [],
          users: Array.isArray(res.data?.users) ? res.data.users : [],
        });
      })
      .catch(() => {});
  }, [companyId]);

  useEffect(() => {
    if (!companyId) return;
    void load();
  }, [companyId, page, perPage, moduleFilter, actionFilter, userFilter, startDate, endDate]);

  async function load() {
    if (!companyId) return;
    try {
      setLoading(true);
      const params: Record<string, string | number> = {
        company_id: companyId,
        per_page: perPage,
        page,
      };
      if (moduleFilter !== 'all') params.module = moduleFilter;
      if (actionFilter !== 'all') params.action = actionFilter;
      if (userFilter !== 'all') params.performed_by = userFilter;
      if (startDate) params.start_date = startDate;
      if (endDate) params.end_date = endDate;
      const res = await api.get(`/companies/${companyId}/entry-logs`, { params });
      setLogs(Array.isArray(res.data?.data) ? res.data.data : []);
      setTotal(Number(res.data?.total ?? 0));
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to load audit log');
    } finally {
      setLoading(false);
    }
  }

  function clearFilters() {
    setModuleFilter('all');
    setActionFilter('all');
    setUserFilter('all');
    setStartDate('');
    setEndDate('');
    setPage(1);
  }

  const hasFilters = useMemo(
    () =>
      moduleFilter !== 'all' ||
      actionFilter !== 'all' ||
      userFilter !== 'all' ||
      Boolean(startDate) ||
      Boolean(endDate),
    [moduleFilter, actionFilter, userFilter, startDate, endDate],
  );

  return (
    <div className="space-y-6">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-bold">
          <History className="h-5 w-5" /> Audit Log
        </h1>
        <p className="text-sm text-muted-foreground">
          Every create / update / approve / delete across all modules. Logs are immutable —
          once written they can't be edited or removed.
        </p>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center justify-between text-base">
            <span className="flex items-center gap-2">
              <Filter className="h-4 w-4" /> Filters
            </span>
            {hasFilters && (
              <Button size="sm" variant="ghost" onClick={clearFilters}>
                <X className="mr-1 h-3 w-3" /> Clear
              </Button>
            )}
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3">
            <div className="space-y-1">
              <Label className="text-xs">Module</Label>
              <Select value={moduleFilter} onValueChange={(v) => { setModuleFilter(v); setPage(1); }}>
                <SelectTrigger className="h-10 sm:h-8"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All modules</SelectItem>
                  {facets.modules.map((m) => (
                    <SelectItem key={m} value={m}>{m.replace(/_/g, ' ')}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1">
              <Label className="text-xs">Action</Label>
              <Select value={actionFilter} onValueChange={(v) => { setActionFilter(v); setPage(1); }}>
                <SelectTrigger className="h-10 sm:h-8"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All actions</SelectItem>
                  {facets.actions.map((a) => (
                    <SelectItem key={a} value={a}>{a}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1">
              <Label className="text-xs">User</Label>
              <Select value={userFilter} onValueChange={(v) => { setUserFilter(v); setPage(1); }}>
                <SelectTrigger className="h-10 sm:h-8"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">All users</SelectItem>
                  {facets.users.map((u) => (
                    <SelectItem key={u.id} value={u.id}>{u.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1">
              <Label className="text-xs">From</Label>
              <Input
                type="date"
                className="h-8"
                value={startDate}
                onChange={(e) => { setStartDate(e.target.value); setPage(1); }}
              />
            </div>
            <div className="space-y-1">
              <Label className="text-xs">To</Label>
              <Input
                type="date"
                className="h-8"
                value={endDate}
                onChange={(e) => { setEndDate(e.target.value); setPage(1); }}
              />
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="pt-6">
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3, 4, 5].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : logs.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              {hasFilters ? 'No log entries match the filters.' : 'No audit log entries yet.'}
            </p>
          ) : (
            <div className="space-y-2">
              {logs.map((l) => {
                const changes = parseChanges(l.field_changes);
                const style = ACTION_STYLES[l.action] ?? 'bg-gray-100 text-gray-700 border-gray-200';
                const isExpanded = expandedId === l.id;
                // The connector, where there was one: an action taken through
                // one is the person's, and should still be findable as having
                // come through it.
                const userName = actorLabel(
                  { ...l, performed_by_name: l.performed_by_user?.name ?? l.performed_by_name },
                  'system',
                );
                return (
                  <div key={l.id} className="rounded-lg border">
                    <button
                      type="button"
                      className="flex w-full items-start justify-between gap-3 px-4 py-3 text-left hover:bg-muted/40"
                      onClick={() => setExpandedId(isExpanded ? null : l.id)}
                    >
                      <div className="flex flex-wrap items-center gap-2 min-w-0">
                        <Badge className={`capitalize shrink-0 ${style}`} variant="outline">
                          {l.action}
                        </Badge>
                        <span className="text-sm font-medium capitalize">
                          {l.module.replace(/_/g, ' ')}
                        </span>
                        <span className="text-xs text-muted-foreground truncate">
                          #{String(l.entry_id).slice(0, 8)}
                        </span>
                        <span className="text-xs text-muted-foreground">by {userName}</span>
                      </div>
                      <span className="text-xs text-muted-foreground shrink-0">
                        {formatDate(l.created_at)}
                      </span>
                    </button>
                    {isExpanded && (
                      <div className="border-t bg-muted/20 px-4 py-3 space-y-2 text-xs">
                        {l.notes && (
                          <div>
                            <span className="font-medium">Note:</span>{' '}
                            <span className="text-muted-foreground">{l.notes}</span>
                          </div>
                        )}
                        {changes && Object.keys(changes).length > 0 ? (
                          <div className="space-y-1">
                            <p className="font-medium">Changes</p>
                            <div className="rounded border bg-background overflow-hidden">
                              <table className="w-full">
                                <thead>
                                  <tr className="border-b">
                                    <th className="px-2 py-1 text-left font-medium">Field</th>
                                    <th className="px-2 py-1 text-left font-medium">Before</th>
                                    <th className="px-2 py-1 text-left font-medium">After</th>
                                  </tr>
                                </thead>
                                <tbody>
                                  {Object.entries(changes).map(([field, change]) => {
                                    const c = change as { old?: unknown; new?: unknown } | unknown;
                                    const before = (c as any)?.old;
                                    const after = (c as any)?.new ?? c;
                                    return (
                                      <tr key={field} className="border-b last:border-0">
                                        <td className="px-2 py-1 font-mono text-[11px]">{field}</td>
                                        <td className="px-2 py-1 text-muted-foreground line-through">
                                          {formatValue(before)}
                                        </td>
                                        <td className="px-2 py-1">{formatValue(after)}</td>
                                      </tr>
                                    );
                                  })}
                                </tbody>
                              </table>
                            </div>
                          </div>
                        ) : (
                          <p className="text-muted-foreground">No field-level changes recorded.</p>
                        )}
                      </div>
                    )}
                  </div>
                );
              })}
              <Pagination
                page={page}
                perPage={perPage}
                total={total}
                onPageChange={setPage}
                onPerPageChange={(n) => { setPerPage(n); setPage(1); }}
              />
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
