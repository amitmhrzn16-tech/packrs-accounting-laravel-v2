import { useEffect, useState } from 'react';
import { Check, X, Search, ClipboardList } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Combobox } from '@/components/ui/combobox';
import { LoadingRows } from '@/components/ui/loading-rows';

interface LogRow {
  id: string;
  code: string;
  customer_name: string;
  customer_phone: string;
  vendor_name: string;
  status: 'verified' | 'rejected';
  review_comment?: string | null;
  verified_at?: string | null;
  created_at: string;
  staff?: { id: string; name: string } | null;
  verifier?: { id: string; name: string } | null;
}

interface Props {
  companyId?: string;
  /** Reviewers seen in this company's entries, for the "Decided by" filter. */
  reviewers: Array<{ id: string; name: string }>;
}

const DECISION_OPTIONS = [
  { value: 'all', label: 'All decisions' },
  { value: 'verified', label: 'Verified' },
  { value: 'rejected', label: 'Rejected' },
];

/**
 * Who verified or rejected each exchange, and what they said about it.
 *
 * Separate from the entries tab because it answers a different question: that
 * one is a work queue ("what still needs checking"), this one is a record of
 * decisions already taken, dated by when the office acted rather than when the
 * rider logged the entry.
 */
export default function ExchangeOrderLog({ companyId, reviewers }: Props) {
  const [rows, setRows] = useState<LogRow[]>([]);
  const [totals, setTotals] = useState({ verified: 0, rejected: 0 });
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);

  const [decision, setDecision] = useState('all');
  const [verifiedBy, setVerifiedBy] = useState('all');
  const [search, setSearch] = useState('');
  const [debounced, setDebounced] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search), 350);
    return () => clearTimeout(t);
  }, [search]);

  // Any filter change puts us back on page 1 — staying on page 4 of a result
  // set that now has one page shows an empty table.
  useEffect(() => {
    setPage(1);
  }, [decision, verifiedBy, debounced, from, to, perPage]);

  useEffect(() => {
    if (!companyId) return;
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, decision, verifiedBy, debounced, from, to, page, perPage]);

  async function load() {
    try {
      setLoading(true);
      const params: Record<string, string> = {
        page: String(page),
        per_page: String(perPage),
      };
      if (decision !== 'all') params.decision = decision;
      if (verifiedBy !== 'all') params.verified_by = verifiedBy;
      if (debounced) params.search = debounced;
      if (from) params.from = from;
      if (to) params.to = to;

      const res = await api.get(`/companies/${companyId}/exchange-orders/log`, { params });
      setRows(res.data?.data ?? []);
      setTotals(res.data?.totals ?? { verified: 0, rejected: 0 });
      setTotal(res.data?.meta?.total ?? 0);
    } catch {
      toast.error('Failed to load the decision log');
      setRows([]);
    } finally {
      setLoading(false);
    }
  }

  const filtered = decision !== 'all' || verifiedBy !== 'all' || !!debounced || !!from || !!to;

  return (
    <div className="space-y-4">
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatCard
          title="Verified"
          value={String(totals.verified)}
          icon={<Check className="h-4 w-4 text-emerald-500" />}
          subtitle="All time"
        />
        <StatCard
          title="Rejected"
          value={String(totals.rejected)}
          icon={<X className="h-4 w-4 text-red-500" />}
          subtitle="All time"
        />
        <StatCard
          title="Decisions shown"
          value={String(total)}
          icon={<ClipboardList className="h-4 w-4 text-muted-foreground" />}
          subtitle={filtered ? 'Matching the filters' : 'All decisions'}
        />
      </div>

      <Card>
        <CardHeader className="pb-3">
          <div className="flex flex-wrap items-end gap-2">
            <div className="relative min-w-[200px] flex-1">
              <Search className="absolute left-2 top-2.5 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-8"
                placeholder="Code, customer, phone or vendor…"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Combobox
              value={decision}
              onChange={setDecision}
              options={DECISION_OPTIONS}
              placeholder="Decision"
            />
            <Combobox
              value={verifiedBy}
              onChange={setVerifiedBy}
              placeholder="Decided by"
              emptyText="Nobody has decided one yet"
              options={[
                { value: 'all', label: 'Anyone' },
                ...reviewers.map((r) => ({ value: r.id, label: r.name })),
              ]}
            />
            <div className="flex items-end gap-1">
              <div>
                <Label className="text-xs text-muted-foreground">Decided from</Label>
                <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
              </div>
              <div>
                <Label className="text-xs text-muted-foreground">To</Label>
                <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
              </div>
            </div>
            {filtered && (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setDecision('all');
                  setVerifiedBy('all');
                  setSearch('');
                  setFrom('');
                  setTo('');
                }}
              >
                Clear
              </Button>
            )}
          </div>
        </CardHeader>
        <CardContent>
          {loading ? (
            <LoadingRows />
          ) : rows.length === 0 ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              {filtered
                ? 'No decisions match these filters.'
                : 'Nothing has been verified or rejected yet.'}
            </p>
          ) : (
            <>
              {/* Scrolls inside its own box so the page never scrolls sideways
                  on a phone, which is where the office often checks these. */}
              <div className="overflow-x-auto">
                <table className="w-full min-w-[820px] text-sm">
                  <thead>
                    <tr className="border-b text-left text-xs text-muted-foreground">
                      <th className="pb-2 pr-3 font-medium">Decided</th>
                      <th className="pb-2 pr-3 font-medium">Decision</th>
                      <th className="pb-2 pr-3 font-medium">By</th>
                      <th className="pb-2 pr-3 font-medium">Code</th>
                      <th className="pb-2 pr-3 font-medium">Customer</th>
                      <th className="pb-2 pr-3 font-medium">Vendor</th>
                      <th className="pb-2 pr-3 font-medium">Logged by</th>
                      <th className="pb-2 font-medium">Comment</th>
                    </tr>
                  </thead>
                  <tbody>
                    {rows.map((r) => (
                      <tr key={r.id} className="border-b last:border-0 align-top">
                        <td className="whitespace-nowrap py-2 pr-3 text-xs text-muted-foreground">
                          {r.verified_at ? formatDate(r.verified_at) : '—'}
                        </td>
                        <td className="py-2 pr-3">
                          {r.status === 'verified' ? (
                            <Badge variant="default">Verified</Badge>
                          ) : (
                            <Badge variant="destructive">Rejected</Badge>
                          )}
                        </td>
                        <td className="py-2 pr-3">{r.verifier?.name ?? '—'}</td>
                        <td className="whitespace-nowrap py-2 pr-3 font-mono text-xs">{r.code}</td>
                        <td className="py-2 pr-3">
                          <div>{r.customer_name}</div>
                          <div className="text-xs text-muted-foreground">{r.customer_phone}</div>
                        </td>
                        <td className="py-2 pr-3">{r.vendor_name}</td>
                        <td className="py-2 pr-3 text-xs text-muted-foreground">
                          {r.staff?.name ?? '—'}
                          <div>{formatDate(r.created_at)}</div>
                        </td>
                        <td className="py-2 text-xs">{r.review_comment || '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination
                page={page}
                perPage={perPage}
                total={total}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
