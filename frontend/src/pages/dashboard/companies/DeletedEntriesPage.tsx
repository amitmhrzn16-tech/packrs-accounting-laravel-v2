import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Trash2, RotateCcw, AlertTriangle, ChevronDown, ChevronRight, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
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

interface DeletedEntry {
  id: string;
  module: string;
  action: 'deleted' | 'cancelled' | 'rejected' | string;
  entry_id: string;
  reason: string | null;
  performed_by: string | null;
  performed_by_name: string | null;
  created_at: string;
  snapshot: Record<string, unknown>;
  summary: string;
  restorable: boolean;
}

const MODULE_LABELS: Record<string, string> = {
  transactions: 'Transactions',
  salary_payments: 'Salary',
  advance_payments: 'Advances',
  daily_cash_payments: 'Daily Cash',
  daily_collections: 'Rider Collections',
  cod_cashouts: 'COD Cashout',
  contra_entries: 'Contra Entries',
  fixed_assets: 'Assets',
  fixed_asset_categories: 'Asset Categories',
  vendors: 'Vendors',
  customers: 'Customers',
  staff: 'Staff',
  attendances: 'Attendance',
  leave_requests: 'Leave Requests',
  attendance_change_requests: 'Attendance Changes',
  complaints: 'Complaints',
  payments: 'Payments',
  items: 'Items',
};

function actionBadge(action: string) {
  if (action === 'deleted') return <Badge variant="destructive">Deleted</Badge>;
  if (action === 'rejected') return <Badge variant="destructive">Rejected</Badge>;
  if (action === 'cancelled') return <Badge variant="destructive">Cancelled</Badge>;
  return <Badge variant="secondary">{action}</Badge>;
}

function moduleLabel(key: string) {
  return MODULE_LABELS[key] ?? key;
}

export default function DeletedEntriesPage() {
  const { companyId } = useParams<{ companyId: string }>();

  const [rows, setRows] = useState<DeletedEntry[]>([]);
  const [moduleOptions, setModuleOptions] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [total, setTotal] = useState(0);
  const [expanded, setExpanded] = useState<string | null>(null);
  const [restoring, setRestoring] = useState<string | null>(null);

  const [filters, setFilters] = useState({
    module: 'all',
    action: 'all',
    start_date: '',
    end_date: '',
    search: '',
  });

  useEffect(() => {
    loadModules();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, page, perPage, filters]);

  async function loadModules() {
    if (!companyId) return;
    try {
      const res = await api.get<string[]>(`/companies/${companyId}/deleted-entries/modules`);
      setModuleOptions(Array.isArray(res.data) ? res.data : []);
    } catch {
      setModuleOptions([]);
    }
  }

  async function load() {
    if (!companyId) return;
    try {
      setLoading(true);
      const params: Record<string, string | number> = { page, per_page: perPage };
      if (filters.module !== 'all') params.module = filters.module;
      if (filters.action !== 'all') params.action = filters.action;
      if (filters.start_date) params.start_date = filters.start_date;
      if (filters.end_date) params.end_date = filters.end_date;
      if (filters.search) params.search = filters.search;
      const res = await api.get(`/companies/${companyId}/deleted-entries`, { params });
      setRows(res.data?.data ?? []);
      setTotal(res.data?.total ?? 0);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to load deleted entries');
    } finally {
      setLoading(false);
    }
  }

  async function handleRestore(entry: DeletedEntry) {
    if (!entry.restorable) {
      toast.error('This module does not support automatic restore.');
      return;
    }
    if (
      !confirm(
        `Restore this ${moduleLabel(entry.module)} entry?\n\nFor "deleted" rows the original is re-inserted from the snapshot. Side-effects (journal entries, advance recoveries, daily-cash postings) will NOT be recreated.`,
      )
    ) {
      return;
    }
    try {
      setRestoring(entry.id);
      const res = await api.post(`/companies/${companyId}/deleted-entries/${entry.id}/restore`);
      toast.success(res.data?.message ?? 'Restored');
      const caveats: string[] = res.data?.caveats ?? [];
      if (caveats.length > 0) {
        toast.warning(caveats.join('\n'), { duration: 8000 });
      }
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Restore failed');
    } finally {
      setRestoring(null);
    }
  }

  const filtersActive = useMemo(
    () =>
      filters.module !== 'all' ||
      filters.action !== 'all' ||
      !!filters.start_date ||
      !!filters.end_date ||
      !!filters.search,
    [filters],
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold">
            <Trash2 className="h-6 w-6 text-red-600" /> Deleted Entries
          </h1>
          <p className="text-sm text-muted-foreground">
            Audit log of every entry that was deleted, rejected, or cancelled — with the
            user-supplied reason and the original snapshot. Admin-only.
          </p>
        </div>
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Module</Label>
            <Select
              value={filters.module}
              onValueChange={(v) => setFilters((f) => ({ ...f, module: v }))}
            >
              <SelectTrigger className="w-48"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All modules</SelectItem>
                {moduleOptions.map((m) => (
                  <SelectItem key={m} value={m}>{moduleLabel(m)}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Action</Label>
            <Select
              value={filters.action}
              onValueChange={(v) => setFilters((f) => ({ ...f, action: v }))}
            >
              <SelectTrigger className="w-36"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All</SelectItem>
                <SelectItem value="deleted">Deleted</SelectItem>
                <SelectItem value="rejected">Rejected</SelectItem>
                <SelectItem value="cancelled">Cancelled</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From date</Label>
            <Input
              type="date"
              value={filters.start_date}
              max={filters.end_date || undefined}
              onChange={(e) => setFilters((f) => ({ ...f, start_date: e.target.value }))}
              className="w-40"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To date</Label>
            <Input
              type="date"
              value={filters.end_date}
              min={filters.start_date || undefined}
              onChange={(e) => setFilters((f) => ({ ...f, end_date: e.target.value }))}
              className="w-40"
            />
          </div>
          <div className="space-y-1 flex-1 min-w-[200px]">
            <Label className="text-xs text-muted-foreground">Search</Label>
            <Input
              placeholder="ID, user, reason…"
              value={filters.search}
              onChange={(e) => setFilters((f) => ({ ...f, search: e.target.value }))}
            />
          </div>
          {filtersActive && (
            <Button
              variant="ghost"
              size="sm"
              onClick={() =>
                setFilters({ module: 'all', action: 'all', start_date: '', end_date: '', search: '' })
              }
            >
              <X className="mr-1 h-3.5 w-3.5" /> Clear
            </Button>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">
            {total > 0 ? `${total} entries` : 'No entries'}
          </CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : rows.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No deleted, rejected, or cancelled entries match the filters.
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="w-8" />
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      When
                    </th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      Module
                    </th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      Action
                    </th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      Entry
                    </th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      Reason
                    </th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">
                      By
                    </th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">
                      Actions
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => {
                    const isOpen = expanded === r.id;
                    return (
                      <>
                        <tr key={r.id} className="border-b last:border-0 hover:bg-muted/40">
                          <td className="py-3 px-1 align-top">
                            <button
                              type="button"
                              className="rounded p-1 hover:bg-accent"
                              onClick={() => setExpanded(isOpen ? null : r.id)}
                              title={isOpen ? 'Hide snapshot' : 'Show snapshot'}
                            >
                              {isOpen ? (
                                <ChevronDown className="h-3.5 w-3.5" />
                              ) : (
                                <ChevronRight className="h-3.5 w-3.5" />
                              )}
                            </button>
                          </td>
                          <td className="py-3 px-3 text-muted-foreground whitespace-nowrap">
                            {formatDate(r.created_at)}
                            <div className="text-[10px]">
                              {new Date(r.created_at).toLocaleTimeString()}
                            </div>
                          </td>
                          <td className="py-3 px-3">
                            <span className="rounded bg-muted px-2 py-0.5 text-xs">
                              {moduleLabel(r.module)}
                            </span>
                          </td>
                          <td className="py-3 px-3">{actionBadge(r.action)}</td>
                          <td className="py-3 px-3">
                            <div className="font-medium">{r.summary}</div>
                            <div className="font-mono text-[10px] text-muted-foreground">
                              {r.entry_id}
                            </div>
                          </td>
                          <td className="py-3 px-3 max-w-[280px] text-xs">
                            {r.reason ? (
                              <span className="whitespace-pre-wrap break-words">{r.reason}</span>
                            ) : (
                              <span className="text-muted-foreground italic">no reason given</span>
                            )}
                          </td>
                          <td className="py-3 px-3 text-xs text-muted-foreground">
                            {r.performed_by_name ?? '—'}
                          </td>
                          <td className="py-3 px-3 text-right">
                            {r.restorable ? (
                              <Button
                                size="sm"
                                variant="outline"
                                onClick={() => handleRestore(r)}
                                disabled={restoring === r.id}
                              >
                                <RotateCcw className="mr-1 h-3.5 w-3.5" />
                                {restoring === r.id ? 'Restoring…' : 'Restore'}
                              </Button>
                            ) : (
                              <span
                                className="inline-flex items-center gap-1 text-xs text-muted-foreground"
                                title="No automatic restore for this module"
                              >
                                <AlertTriangle className="h-3 w-3" /> view-only
                              </span>
                            )}
                          </td>
                        </tr>
                        {isOpen && (
                          <tr key={`${r.id}-snap`} className="border-b last:border-0 bg-muted/20">
                            <td />
                            <td className="py-3 px-3" colSpan={7}>
                              <div className="space-y-2">
                                <p className="text-xs font-semibold uppercase text-muted-foreground">
                                  Snapshot at time of removal
                                </p>
                                <pre className="max-h-72 overflow-auto rounded-md border bg-background p-3 text-[11px]">
                                  {JSON.stringify(r.snapshot, null, 2)}
                                </pre>
                              </div>
                            </td>
                          </tr>
                        )}
                      </>
                    );
                  })}
                </tbody>
              </table>
              <Pagination
                page={page}
                perPage={perPage}
                total={total}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
