import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { BookMarked, ChevronDown, ChevronRight, Undo2, Check } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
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

interface JournalLine {
  id: number;
  line_no: number;
  debit_base: string;
  credit_base: string;
  memo: string | null;
  account?: { id: number; code: string; name_en: string } | null;
}

interface JournalEntry {
  id: number;
  entry_no: string | null;
  entry_date: string;
  memo: string | null;
  source_type: string | null;
  is_posted: boolean;
  is_reversed: boolean;
  lines?: JournalLine[];
  created_by?: { id: string; name: string } | null;
}

function startOfYear() {
  return `${new Date().getFullYear()}-01-01`;
}

function today() {
  return new Date().toISOString().split('T')[0];
}

/** Where an entry came from, in words rather than a class name. */
function sourceLabel(sourceType: string | null): string {
  if (!sourceType) return 'Manual';
  const name = sourceType.split('\\').pop() ?? sourceType;
  const words: Record<string, string> = {
    Transaction: 'Income / expense',
    SalaryPayment: 'Salary',
    AdvancePayment: 'Advance issued',
    AdvanceRecovery: 'Advance recovered',
    DailyCashPayment: 'Daily cash',
    CodCashout: 'COD settlement',
    Invoice: 'Sales invoice',
    Bill: 'Purchase bill',
  };
  return words[name] ?? name;
}

function sum(lines: JournalLine[] | undefined, field: 'debit_base' | 'credit_base'): number {
  return (lines ?? []).reduce((total, l) => total + Number(l[field] ?? 0), 0);
}

/**
 * The journal: every entry, and the lines that make it balance.
 *
 * Most of these are not typed by anybody — they are the company's own records
 * converted into double entry, which is why each row says where it came from.
 * A manual entry is the exception, and the one an accountant is accountable for.
 *
 * Posting and reversing are both here and both deliberate: an entry that has
 * been posted is a fact about the business and is never edited, only reversed
 * by an equal and opposite entry, which is what leaves an audit trail instead
 * of a hole.
 */
export default function JournalEntriesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canDecide = can('general_ledger', 'approve');

  const [entries, setEntries] = useState<JournalEntry[]>([]);
  const [from, setFrom] = useState(startOfYear());
  const [to, setTo] = useState(today());
  const [posted, setPosted] = useState('all');
  const [open, setOpen] = useState<Set<number>>(new Set());
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [denied, setDenied] = useState(false);

  useEffect(() => {
    void load();
  }, [companyId, from, to, posted]);

  async function load() {
    try {
      setLoading(true);
      setDenied(false);
      const res = await api.get(`/companies/${companyId}/journal-entries`, {
        params: {
          from,
          to,
          posted: posted === 'all' ? undefined : posted === 'posted',
          per_page: 100,
        },
      });
      setEntries(res.data?.data ?? []);
    } catch (err: any) {
      if (err?.response?.status === 403) setDenied(true);
      else toast.error(err?.response?.data?.message || 'Failed to load the journal');
    } finally {
      setLoading(false);
    }
  }

  function toggle(id: number) {
    const next = new Set(open);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    setOpen(next);
  }

  async function post(entry: JournalEntry) {
    try {
      setBusy(true);
      await api.post(`/companies/${companyId}/journal-entries/${entry.id}/post`);
      toast.success(`${entry.entry_no ?? 'Entry'} posted`);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to post');
    } finally {
      setBusy(false);
    }
  }

  async function reverse(entry: JournalEntry) {
    if (
      !window.confirm(
        `Reverse ${entry.entry_no ?? 'this entry'}?\n\nA posted entry is never edited. This writes `
          + 'an equal and opposite entry, so both remain on the record.',
      )
    ) {
      return;
    }
    try {
      setBusy(true);
      await api.post(`/companies/${companyId}/journal-entries/${entry.id}/reverse`);
      toast.success('Reversing entry created');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to reverse');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-semibold">
          <BookMarked className="h-6 w-6" /> Journal Entries
        </h1>
        <p className="text-sm text-muted-foreground">
          Every double-entry record, and where each one came from
        </p>
      </div>

      <Card>
        <CardHeader className="flex flex-wrap items-end gap-3">
          <div className="space-y-1">
            <Label className="text-xs">From</Label>
            <Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} className="w-[160px]" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs">To</Label>
            <Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} className="w-[160px]" />
          </div>
          <div className="space-y-1">
            <Label className="text-xs">State</Label>
            <Select value={posted} onValueChange={setPosted}>
              <SelectTrigger className="w-[160px]">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All entries</SelectItem>
                <SelectItem value="posted">Posted</SelectItem>
                <SelectItem value="draft">Draft</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardHeader>
        <CardContent>
          {denied ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              Your role in this company does not include the journal.
            </p>
          ) : loading ? (
            <div className="space-y-2">
              {[1, 2, 3, 4].map((i) => (
                <div key={i} className="h-12 animate-pulse rounded-md bg-muted" />
              ))}
            </div>
          ) : entries.length === 0 ? (
            <p className="py-10 text-center text-sm text-muted-foreground">
              No journal entries in this period. The Trial Balance page can convert this
              company&rsquo;s records into entries.
            </p>
          ) : (
            <div className="space-y-2">
              {entries.map((entry) => {
                const isOpen = open.has(entry.id);
                const debit = sum(entry.lines, 'debit_base');
                const credit = sum(entry.lines, 'credit_base');
                const unbalanced = Math.abs(debit - credit) > 0.0001;
                return (
                  <div key={entry.id} className="rounded-md border">
                    <button
                      type="button"
                      className="flex w-full items-center gap-2 px-3 py-2 text-left hover:bg-muted/30"
                      onClick={() => toggle(entry.id)}
                    >
                      {isOpen ? (
                        <ChevronDown className="h-4 w-4 shrink-0" />
                      ) : (
                        <ChevronRight className="h-4 w-4 shrink-0" />
                      )}
                      <span className="font-mono text-xs">{entry.entry_no || '—'}</span>
                      <span className="whitespace-nowrap text-sm">{formatDate(entry.entry_date)}</span>
                      <span className="min-w-0 flex-1 truncate text-sm text-muted-foreground">
                        {entry.memo || '—'}
                      </span>
                      <Badge variant="outline" className="shrink-0 text-[10px]">
                        {sourceLabel(entry.source_type)}
                      </Badge>
                      {entry.is_reversed && (
                        <Badge variant="outline" className="shrink-0 border-amber-200 bg-amber-100 text-amber-800">
                          reversed
                        </Badge>
                      )}
                      <Badge
                        variant="outline"
                        className={
                          entry.is_posted
                            ? 'shrink-0 border-emerald-200 bg-emerald-100 text-emerald-800'
                            : 'shrink-0'
                        }
                      >
                        {entry.is_posted ? 'posted' : 'draft'}
                      </Badge>
                      <span className="shrink-0 text-sm font-medium tabular-nums">
                        {formatCurrency(debit)}
                      </span>
                    </button>

                    {isOpen && (
                      <div className="border-t bg-muted/20 px-3 py-2">
                        <table className="w-full text-xs">
                          <thead>
                            <tr className="text-left uppercase text-muted-foreground">
                              <th className="py-1">Account</th>
                              <th className="py-1">Memo</th>
                              <th className="py-1 text-right">Debit</th>
                              <th className="py-1 text-right">Credit</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(entry.lines ?? []).map((line) => (
                              <tr key={line.id} className="border-t">
                                <td className="py-1.5">
                                  <span className="font-mono">{line.account?.code}</span>{' '}
                                  {line.account?.name_en}
                                </td>
                                <td className="py-1.5 text-muted-foreground">{line.memo || '—'}</td>
                                <td className="py-1.5 text-right tabular-nums">
                                  {Number(line.debit_base) ? formatCurrency(Number(line.debit_base)) : '—'}
                                </td>
                                <td className="py-1.5 text-right tabular-nums">
                                  {Number(line.credit_base) ? formatCurrency(Number(line.credit_base)) : '—'}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                          <tfoot>
                            <tr className="border-t font-semibold">
                              <td className="py-1.5" colSpan={2}>
                                {unbalanced ? 'Does not balance' : 'Balanced'}
                              </td>
                              <td className="py-1.5 text-right tabular-nums">{formatCurrency(debit)}</td>
                              <td className="py-1.5 text-right tabular-nums">{formatCurrency(credit)}</td>
                            </tr>
                          </tfoot>
                        </table>

                        {canDecide && (
                          <div className="mt-2 flex justify-end gap-2">
                            {!entry.is_posted && (
                              <Button size="sm" variant="outline" disabled={busy} onClick={() => post(entry)}>
                                <Check className="mr-1 h-3.5 w-3.5" /> Post
                              </Button>
                            )}
                            {entry.is_posted && !entry.is_reversed && (
                              <Button size="sm" variant="outline" disabled={busy} onClick={() => reverse(entry)}>
                                <Undo2 className="mr-1 h-3.5 w-3.5" /> Reverse
                              </Button>
                            )}
                          </div>
                        )}
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
