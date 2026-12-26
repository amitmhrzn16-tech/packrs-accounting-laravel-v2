import { useCallback, useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { ChevronDown, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { amount, bySubject, checkLine, CHECKS, sentence, shortDate, type CheckName, type Gap, type MoneyCheck } from '@/lib/moneyCheck';
import { cn, formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { MoneyFeeds } from '@/components/dashboard/MoneyFeeds';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { LoadingRows } from '@/components/ui/loading-rows';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/**
 * What did not agree between the DMS, riders' entries, Fonepay and the bank.
 *
 * It only reads. The one thing a person can write here is why a difference is
 * all right, and that goes on the check's own list and not on the entry.
 */
export default function MoneyCheckPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, isSuperAdmin, companyRole } = useCompanyFeatures(companyId);
  const canEdit = can('bank_recon', 'edit');
  const canSwitch = canEdit && (isSuperAdmin || companyRole === 'company_admin');
  const [data, setData] = useState<MoneyCheck | null>(null);
  const [only, setOnly] = useState<CheckName | null>(null);
  const [busy, setBusy] = useState(false);
  const base = `/companies/${companyId}/money-check`;

  const load = useCallback(async () => {
    try {
      const res = await api.get(base);
      setData(res.data);
      return res.data as MoneyCheck;
    } catch {
      toast.error('Failed to load the money check');
      return null;
    }
  }, [base]);
  useEffect(() => { setData(null); load(); }, [load]);

  // A check takes about a minute. The list shows without a reload.
  const checking = data?.settings.checking ?? false;
  useEffect(() => {
    if (!checking) return;
    let tries = 0;
    const timer = setInterval(async () => {
      const next = await load();
      if ((next && !next.settings.checking) || ++tries > 20) clearInterval(timer);
    }, 10_000);
    return () => clearInterval(timer);
  }, [checking, load]);

  async function act(work: () => Promise<unknown>, done: string) {
    try {
      setBusy(true);
      await work();
      toast.success(done);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }

  const groups = useMemo(() => bySubject((data?.gaps ?? []).filter((g) => !only || g.kind === only)), [data, only]);

  if (!data) return <LoadingRows />;
  const s = data.settings;
  const turn = (enabled: boolean) => act(() => api.put(`${base}/settings`, { enabled }), enabled ? 'On. The first list is here within a minute' : 'Off');

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Money Check</h1>
          <p className="text-sm text-muted-foreground">
            The DMS, riders' entries, Fonepay and the bank against each other, every night at nine.
            {s.enabled && ` ${checking ? 'Checking now.' : s.last_run_at ? `Last checked ${when(s.last_run_at)}.` : ''}`}
          </p>
          {s.note && <p className="text-xs text-destructive">{s.note}</p>}
        </div>
        {s.enabled && (
          <div className="flex gap-2">
            {canEdit && (
              <Button variant="outline" disabled={busy || checking} onClick={() => act(() => api.post(`${base}/run`), 'It checks within a minute')}>
                <RefreshCw className="mr-2 h-4 w-4" /> Check now
              </Button>
            )}
            {canSwitch && <Button variant="ghost" disabled={busy} onClick={() => turn(false)}>Switch off</Button>}
          </div>
        )}
      </div>

      {!s.enabled && (
        <Card><EmptyState
          title="The money check is off"
          action={canSwitch && <Button disabled={busy} onClick={() => turn(true)}>Switch on</Button>}
        >
          It only reads what is already here and lists what does not agree. No entry is changed or approved.
        </EmptyState></Card>
      )}

      {data.checks.length > 0 && (
        <Card>
          <CardContent className="divide-y p-0">
            {data.checks.map((c) => (
              <button
                key={c.name}
                type="button"
                disabled={c.open === 0}
                aria-pressed={only === c.name}
                onClick={() => setOnly(only === c.name ? null : c.name)}
                className={cn('flex w-full items-start justify-between gap-4 px-4 py-3 text-left sm:px-5', c.open > 0 && 'hover:bg-muted/50', only === c.name && 'bg-muted')}
              >
                <span className="min-w-0">
                  <span className="block text-sm font-medium">{CHECKS[c.name].title}</span>
                  <span className="block text-sm text-muted-foreground">{CHECKS[c.name].what}</span>
                  <span className="block text-xs text-muted-foreground">{checkLine(c)}</span>
                </span>
                {(c.can || c.open > 0) && (
                  <span className="shrink-0 text-right text-sm tabular-nums">
                    <span className="block font-semibold">{c.open === 0 ? 'All agree' : `${c.open} to look at`}</span>
                    {c.missing > 0 && <span className="block text-xs text-red-600">{formatCurrency(c.missing)} missing</span>}
                    {c.extra > 0 && <span className="block text-xs text-muted-foreground">{formatCurrency(c.extra)} extra</span>}
                  </span>
                )}
              </button>
            ))}
          </CardContent>
        </Card>
      )}

      {data.checks.length > 0 && (
        <Card>
          <CardHeader className="pb-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <CardTitle className="text-base">{only ? CHECKS[only].title : 'What to look at'}</CardTitle>
              {only && <Button size="sm" variant="ghost" onClick={() => setOnly(null)}>Show all</Button>}
            </div>
            {data.oldest && <p className="text-sm text-muted-foreground">The oldest is from {shortDate(data.oldest)}. Each line is a question to ask, not a fault.</p>}
          </CardHeader>
          <CardContent>
            {groups.length === 0 ? (
              <p className="py-4 text-sm text-muted-foreground">Everything that could be checked agrees.</p>
            ) : (
              <div className="divide-y">
                {groups.map((g) => (
                  <section key={g.key} className="py-3 first:pt-0">
                    <div className="flex items-baseline justify-between gap-3">
                      <h2 className="min-w-0 break-words text-sm font-semibold capitalize">{g.subject}</h2>
                      {g.gaps.length > 1 && <span className="shrink-0 text-xs tabular-nums text-muted-foreground">{g.gaps.length} lines, {formatCurrency(Math.abs(g.net))} {g.net < 0 ? 'missing' : 'extra'} in all</span>}
                    </div>
                    {g.gaps.map((gap) => (
                      <GapRow key={gap.id} gap={gap} canEdit={canEdit} busy={busy}
                        onExplain={(why) => act(() => api.put(`${base}/gaps/${gap.id}`, { explanation: why }), 'Moved to Explained')} />
                    ))}
                  </section>
                ))}
              </div>
            )}
          </CardContent>
        </Card>
      )}

      <MoneyFeeds base={base} companyId={companyId!} feeds={data.feeds} canEdit={canSwitch} onChange={(feeds) => setData((d) => (d ? { ...d, feeds } : d))} reload={load} />

      {data.explained.length > 0 && (
        <details className="group rounded-lg border bg-card">
          <summary className="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-medium sm:px-5">
            Explained ({data.explained.length})
            <ChevronDown className="h-4 w-4 transition-transform group-open:rotate-180" />
          </summary>
          <div className="divide-y border-t px-4 sm:px-5">
            {data.explained.map((g) => (
              <div key={g.id} className="flex items-start justify-between gap-3 py-3 text-sm">
                <div className="min-w-0">
                  <p><span className="font-medium capitalize">{g.subject}</span>. {sentence(g)}</p>
                  <p className="break-words text-muted-foreground">{g.explanation}{g.explained_by && ` (${g.explained_by})`}</p>
                </div>
                {canEdit && (
                  <Button size="sm" variant="ghost" disabled={busy} onClick={() => act(() => api.put(`${base}/gaps/${g.id}`, { explanation: '' }), 'Back on the list')}>Put back</Button>
                )}
              </div>
            ))}
          </div>
        </details>
      )}
    </div>
  );
}

function GapRow({ gap, canEdit, busy, onExplain }: { gap: Gap; canEdit: boolean; busy: boolean; onExplain: (why: string) => void }) {
  const [open, setOpen] = useState(false);
  const [why, setWhy] = useState('');

  return (
    <div className="py-2 text-sm">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0 space-y-1">
          <p>{sentence(gap)}</p>
          {gap.detail.note && <p className="break-words text-muted-foreground">Note: {gap.detail.note}</p>}
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
            {gap.detail.pending && <Badge>pending</Badge>}
            {gap.detail.reference && <span>Settlement {gap.detail.reference}</span>}
            {gap.detail.number && <span>Fonepay number {gap.detail.number}</span>}
            {gap.detail.not_linked && <span>This DMS name is not linked to a staff member. Link it on Rider COD Check.</span>}
            {canEdit && !open && (
              <button type="button" className="tap-text font-medium text-primary hover:underline" onClick={() => setOpen(true)}>Explain</button>
            )}
          </div>
        </div>
        <span className={cn('shrink-0 font-medium tabular-nums', gap.difference < 0 || gap.what === 'paid_twice' ? 'text-red-600' : 'text-foreground')}>{amount(gap)}</span>
      </div>
      {open && (
        <form className="mt-2 flex flex-wrap gap-2" onSubmit={(e) => { e.preventDefault(); if (why.trim()) onExplain(why.trim()); }}>
          <Input autoFocus aria-label="Why this is all right" placeholder="Why is this all right?" maxLength={500} value={why} onChange={(e) => setWhy(e.target.value)} className="min-w-0 flex-1 basis-56" />
          <Button type="submit" variant="outline" disabled={busy || !why.trim()}>Save</Button>
          <Button type="button" variant="ghost" onClick={() => setOpen(false)}>Cancel</Button>
        </form>
      )}
    </div>
  );
}
