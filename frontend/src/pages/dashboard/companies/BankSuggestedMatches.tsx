import { useCallback, useEffect, useMemo, useState } from 'react';
import { AlertTriangle, CheckCircle2, Loader2, RefreshCw, Search } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import {
  byState, gaps, inBatches, lineAmount, matchAmount, needsNote, toConfirm,
  type BankReview, type ConfirmRequest, type MatchedEntry, type StatementLine, type SuggestedMatch,
} from '@/lib/bankMatches';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

interface Props {
  companyId?: string;
  accounts: { id: string | number; bank_name?: string; account_name?: string }[];
  /** The account just uploaded to, so its matches are what opens. */
  preferred?: string;
  canEdit: boolean;
  /** Something was confirmed, so the page's own list is out of date. */
  onChanged: () => void;
}

const SHOWN = 15;

/**
 * What each line of a statement looks to be for, and a person's yes to it.
 *
 * Nothing here changes a settlement or any other entry. Confirming records that
 * a line and an entry are the same money, and can be taken back.
 */
export default function BankSuggestedMatches({ companyId, accounts, preferred, canEdit, onChanged }: Props) {
  const [accountId, setAccountId] = useState(preferred ?? '');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [review, setReview] = useState<BankReview | null>(null);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [asking, setAsking] = useState<SuggestedMatch | null>(null);
  const [note, setNote] = useState('');
  const [choosingFor, setChoosingFor] = useState<StatementLine | null>(null);

  useEffect(() => {
    if (!accountId && accounts.length === 1) setAccountId(String(accounts[0].id));
  }, [accounts, accountId]);

  const load = useCallback(async () => {
    if (!accountId) return;
    try {
      setLoading(true);
      const params: Record<string, string> = { bank_account_id: accountId };
      if (from) params.start_date = from;
      if (to) params.end_date = to;
      const res = await api.get<BankReview>(`/companies/${companyId}/bank-reconciliation/review`, { params });
      setReview(res.data);
    } catch (err: any) {
      setReview(null);
      toast.error(err?.response?.data?.message || 'Could not work out the matches');
    } finally {
      setLoading(false);
    }
  }, [accountId, companyId, from, to]);

  useEffect(() => {
    load();
  }, [load]);

  const groups = useMemo(() => byState(review?.groups ?? []), [review]);
  const missing = useMemo(() => (review ? gaps(review) : []), [review]);

  async function confirm(matches: ConfirmRequest[]) {
    try {
      setSaving(true);
      let confirmed = 0;
      const refused: string[] = [];
      for (const batch of inBatches(matches)) {
        const res = await api.post(
          `/companies/${companyId}/bank-reconciliation/confirm`,
          { bank_account_id: accountId, matches: batch },
          // A batch refused whole still says why, line by line.
          { validateStatus: (status: number) => status === 200 || status === 422 },
        );
        if (!Array.isArray(res.data?.refused)) throw { response: res };
        confirmed += res.data.confirmed;
        refused.push(...res.data.refused.map((r: { message: string }) => r.message));
      }
      if (confirmed) toast.success(`Confirmed ${confirmed} ${confirmed === 1 ? 'match' : 'matches'}`);
      if (refused.length) toast.error(refused.length === 1 ? refused[0] : `${refused.length} were not confirmed. ${refused[0]}`);
      if (confirmed) {
        setAsking(null);
        setChoosingFor(null);
        setNote('');
        onChanged();
        await load();
      }
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not confirm');
    } finally {
      setSaving(false);
    }
  }

  function confirmOne(match: SuggestedMatch) {
    if (needsNote(match)) {
      setNote('');
      setAsking(match);
    } else {
      confirm([toConfirm(match)]);
    }
  }

  function confirmAll(matches: SuggestedMatch[]) {
    const total = matches.reduce((sum, m) => sum + matchAmount(m), 0);
    if (!window.confirm(`Confirm ${matches.length} matches, ${formatCurrency(total)} in all? No entry is changed, and each can be taken back.`)) return;
    confirm(matches.map((m) => toConfirm(m)));
  }

  const section = { canEdit, saving, onConfirm: confirmOne, onConfirmAll: confirmAll };

  return (
    <div className="space-y-4">
      <Card>
        <CardContent className="grid grid-cols-1 gap-3 pt-6 md:grid-cols-4">
          <div className="space-y-2">
            <Label>Bank Account</Label>
            <Select value={accountId} onValueChange={setAccountId}>
              <SelectTrigger><SelectValue placeholder="Select bank account" /></SelectTrigger>
              <SelectContent>
                {accounts.map((a) => (
                  <SelectItem key={String(a.id)} value={String(a.id)}>{a.bank_name || a.account_name || `Account ${a.id}`}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-2">
            <Label>From</Label>
            <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          </div>
          <div className="space-y-2">
            <Label>To</Label>
            <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
          </div>
          <div className="flex items-end">
            <Button type="button" variant="outline" className="w-full" onClick={load} disabled={!accountId || loading}>
              {loading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <RefreshCw className="mr-2 h-4 w-4" />}
              Check again
            </Button>
          </div>
          {review?.from && (
            <p className="text-xs text-muted-foreground md:col-span-4">
              {formatDate(review.from)} to {formatDate(review.to ?? '')}: {review.lines} statement lines, {review.already_matched} already matched.
              {!from && ' Choose dates to see further back.'}
              {missing.length > 0 && (
                <span className="text-amber-700 dark:text-amber-400">
                  {' '}No statement uploaded for {missing.map((g) => (g.from === g.to ? formatDate(g.from) : `${formatDate(g.from)} to ${formatDate(g.to)}`)).join(', ')}.
                </span>
              )}
            </p>
          )}
        </CardContent>
      </Card>

      {!accountId && <Empty text="Choose a bank account to see what its statement matches." />}
      {accountId && loading && !review && <div className="h-24 animate-pulse rounded bg-muted" />}
      {review && !loading && !review.lines && <Empty text="No statement lines for these dates. Upload the statement in the Import tab." />}

      {review && Boolean(review.lines) && (
        <>
          <Matches {...section} title="Possible double payments" matches={groups.repeat} warn
            about="The settlement on this line was already paid. Check with the vendor before asking for the money back." />
          <Matches {...section} title="Certain" matches={groups.certain} all
            about="The settlement number and amount agree, or the amount, date and name do." />
          <Matches {...section} title="Likely" matches={groups.likely} about="The name, amount and date agree, without a number to prove it." />
          <Matches {...section} title="Needs a look" matches={groups.check} about="More than one entry fits. The nearest by date is shown." />
          <Matches {...section} title="Amount differs" matches={groups.differs} about="The bank and the entry show different amounts. Confirming needs a short note." />
          <Matches {...section} title="Sent back by the bank" matches={groups.returned} all about="A payment and the line that returned it. They cancel out." />
          <Lines lines={review.unmatched} canEdit={canEdit} onChoose={setChoosingFor} />
          <Unpaid cashouts={review.cashouts_without_payment} />
        </>
      )}

      <Dialog open={!!asking} onOpenChange={(open) => { if (!open && !saving) setAsking(null); }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Match it anyway?</DialogTitle></DialogHeader>
          {asking && (
            <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); confirm([toConfirm(asking, note)]); }}>
              <Pair match={asking} />
              <div className="space-y-2">
                <Label htmlFor="match-note">Why is this right?</Label>
                <Input id="match-note" value={note} maxLength={500} autoFocus onChange={(e) => setNote(e.target.value)}
                  placeholder={asking.state === 'repeat' ? 'e.g. vendor kept it against the next settlement' : 'e.g. part payment, rest on the next day'} />
              </div>
              <Button type="submit" className="w-full" disabled={saving || !note.trim()}>
                {saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />} Match with this note
              </Button>
            </form>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={!!choosingFor} onOpenChange={(open) => { if (!open && !saving) setChoosingFor(null); }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Which settlement is this for?</DialogTitle></DialogHeader>
          {choosingFor && review && (
            <Choose key={choosingFor.id} line={choosingFor} cashouts={review.cashouts_without_payment} saving={saving}
              onDone={(entries, why) => confirm([{ lines: [choosingFor.id], entries, ...(why ? { note: why } : {}) }])} />
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

function Empty({ text }: { text: string }) {
  return <p className="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground">{text}</p>;
}

function LineText({ line }: { line: StatementLine }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <div className="min-w-0">
        <p className="break-words text-sm">{line.description || '—'}</p>
        <p className="text-xs text-muted-foreground">{formatDate(line.date)}</p>
      </div>
      <p className={`shrink-0 text-sm font-medium tabular-nums ${line.debit ? 'text-red-600' : 'text-emerald-600'}`}>
        {formatCurrency(lineAmount(line))}
      </p>
    </div>
  );
}

function EntryText({ entry }: { entry: MatchedEntry }) {
  return (
    <div className="flex items-start justify-between gap-3">
      <div className="min-w-0">
        <p className="break-words text-sm">
          {entry.title}{entry.reference && <span className="text-muted-foreground"> · {entry.reference}</span>}
        </p>
        <p className="text-xs text-muted-foreground">
          {formatDate(entry.date)}{entry.status === 'pending' && ' · still waiting for approval'}
        </p>
      </div>
      <p className="shrink-0 text-sm font-medium tabular-nums">{formatCurrency(entry.amount)}</p>
    </div>
  );
}

/** The bank's side and the app's side of one match. */
function Pair({ match }: { match: SuggestedMatch }) {
  return (
    <div className="grid gap-3 md:grid-cols-2">
      <div className="space-y-2">
        <p className="text-xs font-semibold text-muted-foreground">On the statement</p>
        {match.lines.map((l) => <LineText key={l.id} line={l} />)}
      </div>
      <div className="space-y-2">
        <p className="text-xs font-semibold text-muted-foreground">In the app</p>
        {match.entries.map((e) => <EntryText key={e.id} entry={e} />)}
        {match.entries.length === 0 && <p className="text-sm text-muted-foreground">No entry needed</p>}
        {match.earlier.length > 0 && (
          <div className="rounded-md bg-amber-50 p-2 dark:bg-amber-900/20">
            <p className="text-xs font-semibold text-amber-800 dark:text-amber-400">Already paid by</p>
            {match.earlier.map((l) => <LineText key={l.id} line={l} />)}
          </div>
        )}
      </div>
    </div>
  );
}

function Matches({ title, about, matches, all, warn, canEdit, saving, onConfirm, onConfirmAll }: {
  title: string; about: string; matches: SuggestedMatch[]; all?: boolean; warn?: boolean;
  canEdit: boolean; saving: boolean;
  onConfirm: (match: SuggestedMatch) => void; onConfirmAll: (matches: SuggestedMatch[]) => void;
}) {
  const [shown, setShown] = useState(SHOWN);
  if (matches.length === 0) return null;
  const total = matches.reduce((sum, m) => sum + matchAmount(m), 0);

  return (
    <Card className={warn ? 'border-amber-400' : undefined}>
      <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3 space-y-0">
        <div>
          <CardTitle className="flex items-center gap-2 text-base">
            {warn && <AlertTriangle className="h-4 w-4 text-amber-600" />}
            {title} <Badge variant={warn ? 'warning' : 'secondary'}>{matches.length}</Badge>
          </CardTitle>
          <p className="mt-1 text-xs text-muted-foreground">{about} {formatCurrency(total)} in all.</p>
        </div>
        {all && canEdit && (
          <Button type="button" size="sm" disabled={saving} onClick={() => onConfirmAll(matches)}>
            {saving ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <CheckCircle2 className="mr-2 h-4 w-4" />}
            Confirm all {matches.length}
          </Button>
        )}
      </CardHeader>
      <CardContent className="divide-y">
        {matches.slice(0, shown).map((m) => (
          <div key={m.lines[0].id} className="py-3 first:pt-0">
            <Pair match={m} />
            <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs text-muted-foreground">
                {m.reason}
                {m.state === 'differs' && `. The bank shows ${formatCurrency(Math.abs(m.difference))} ${m.difference > 0 ? 'more' : 'less'}`}
              </p>
              {canEdit && (
                <Button type="button" size="sm" variant="outline" className="h-10 sm:h-8" disabled={saving} onClick={() => onConfirm(m)}>
                  {needsNote(m) ? 'Match with a note' : 'Confirm'}
                </Button>
              )}
            </div>
          </div>
        ))}
        <More total={matches.length} shown={shown} onMore={() => setShown(shown + 50)} />
      </CardContent>
    </Card>
  );
}

function More({ total, shown, onMore }: { total: number; shown: number; onMore: () => void }) {
  if (total <= shown) return null;
  return (
    <Button type="button" variant="ghost" size="sm" className="mt-2 w-full" onClick={onMore}>
      Show more ({total - shown} left)
    </Button>
  );
}

function Lines({ lines, canEdit, onChoose }: { lines: StatementLine[]; canEdit: boolean; onChoose: (line: StatementLine) => void }) {
  const [shown, setShown] = useState(SHOWN);
  if (lines.length === 0) return null;
  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">On the statement, not in the app <Badge variant="secondary">{lines.length}</Badge></CardTitle>
        <p className="text-xs text-muted-foreground">
          Add the missing entry in the app, or add it as income or expense from the Reconciliation tab.
        </p>
      </CardHeader>
      <CardContent className="divide-y">
        {lines.slice(0, shown).map((l) => (
          <div key={l.id} className="py-3 first:pt-0">
            <LineText line={l} />
            {canEdit && l.debit > 0 && (
              <div className="mt-1 flex justify-end">
                <Button type="button" size="sm" variant="outline" className="h-10 sm:h-8" onClick={() => onChoose(l)}>Choose settlement</Button>
              </div>
            )}
          </div>
        ))}
        <More total={lines.length} shown={shown} onMore={() => setShown(shown + 50)} />
      </CardContent>
    </Card>
  );
}

function Unpaid({ cashouts }: { cashouts: MatchedEntry[] }) {
  const [shown, setShown] = useState(SHOWN);
  if (cashouts.length === 0) return null;
  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">Settlements with no payment on the statement <Badge variant="secondary">{cashouts.length}</Badge></CardTitle>
        <p className="text-xs text-muted-foreground">
          Marked paid by bank in the app, on days this statement covers. They may have been paid from another account or together with others.
        </p>
      </CardHeader>
      <CardContent className="space-y-3">
        {cashouts.slice(0, shown).map((c) => <EntryText key={c.id} entry={c} />)}
        <More total={cashouts.length} shown={shown} onMore={() => setShown(shown + 50)} />
      </CardContent>
    </Card>
  );
}

/** Picking by hand, for a payment that carries no number or covers many settlements. */
function Choose({ line, cashouts, saving, onDone }: {
  line: StatementLine; cashouts: MatchedEntry[]; saving: boolean;
  onDone: (entries: { type: string; id: string }[], note: string) => void;
}) {
  const [search, setSearch] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const [note, setNote] = useState('');

  const found = useMemo(() => {
    const wanted = search.trim().toLowerCase();
    return cashouts
      .filter((c) => chosen.includes(c.id) || !wanted || `${c.title} ${c.reference ?? ''} ${c.amount}`.toLowerCase().includes(wanted))
      .slice(0, 60);
  }, [cashouts, search, chosen]);
  const total = cashouts.filter((c) => chosen.includes(c.id)).reduce((sum, c) => sum + c.amount, 0);
  const difference = line.debit - total;
  // The bank adds up to Rs 12 for the transfer itself.
  const agrees = chosen.length > 0 && difference >= -1 && difference <= 12.01;

  return (
    <div className="space-y-3">
      <LineText line={line} />
      <div className="relative">
        <Search className="absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
        <Input className="pl-9" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Vendor, number or amount" />
      </div>
      <div className="max-h-64 space-y-2 overflow-y-auto rounded-md border p-3">
        {found.map((c) => (
          <label key={c.id} className="flex cursor-pointer items-start gap-3">
            <input type="checkbox" className="mt-1" checked={chosen.includes(c.id)}
              onChange={() => setChosen((now) => (now.includes(c.id) ? now.filter((id) => id !== c.id) : [...now, c.id]))} />
            <div className="min-w-0 flex-1"><EntryText entry={c} /></div>
          </label>
        ))}
        {found.length === 0 && <p className="text-sm text-muted-foreground">No settlement without a payment fits that.</p>}
      </div>
      <p className="text-sm">
        Chosen {formatCurrency(total)} of {formatCurrency(line.debit)}
        {chosen.length > 0 && !agrees && <span className="text-amber-700 dark:text-amber-400">, {formatCurrency(Math.abs(difference))} {difference > 0 ? 'left over' : 'too much'}</span>}
      </p>
      {chosen.length > 0 && !agrees && (
        <Input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} placeholder="The amounts differ. Why is this right?" />
      )}
      <Button type="button" className="w-full" disabled={saving || chosen.length === 0 || (!agrees && !note.trim())}
        onClick={() => onDone(chosen.map((id) => ({ type: 'cod_cashout', id })), agrees ? '' : note.trim())}>
        {saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />} Match
      </Button>
    </div>
  );
}
