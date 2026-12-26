import { useState } from 'react';
import { Copy } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { shortDate, type Feeds, type MailFeed, type StatementAccount, type StatementFile } from '@/lib/moneyCheck';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/** A script that has been quiet for this long has most likely stopped. */
const QUIET_MS = 2 * 60 * 60 * 1000;

const MAILS = {
  fonepay: { title: 'Fonepay mails', what: 'Payments coming in', mailbox: 'the Gmail that gets Fonepay\'s "PAYMENT" mails' },
  corporatepay: { title: 'CorporatePAY mails', what: 'Payments going out, and the bank statements it mails you', mailbox: 'the Gmail that gets CorporatePAY\'s "Transaction Alert" and "Account Statement" mails' },
};

interface Props {
  base: string;
  companyId: string;
  feeds: Feeds;
  canEdit: boolean;
  onChange: (feeds: Feeds) => void;
  reload: () => Promise<unknown>;
}

/**
 * Where the money check gets Fonepay, CorporatePAY and the bank statement from.
 * Each is off until an admin starts it. None of them writes an entry.
 */
export function MoneyFeeds({ base, companyId, feeds, canEdit, onChange, reload }: Props) {
  const [busy, setBusy] = useState(false);
  const [script, setScript] = useState<{ kind: keyof typeof MAILS; text: string } | null>(null);
  const [slackOpen, setSlackOpen] = useState(false);
  const [token, setToken] = useState('');
  const [channel, setChannel] = useState(feeds.slack.channel_id ?? '');
  const [problems, setProblems] = useState<string[]>([]);

  async function act(call: () => Promise<any>, done?: string) {
    setBusy(true);
    setProblems([]);
    try {
      const res = await call();
      if (res.data?.feeds) onChange(res.data.feeds);
      if (done) toast.success(done);
      return res.data;
    } catch (err: any) {
      const data = err?.response?.data;
      if (data?.feeds) onChange(data.feeds);
      if (Array.isArray(data?.problems)) setProblems(data.problems);
      else toast.error(data?.message || 'That did not work');
      return null;
    } finally {
      setBusy(false);
    }
  }

  async function getScript(kind: keyof typeof MAILS) {
    const data = await act(() => api.post(`${base}/feeds/${kind}/script`));
    if (data) setScript({ kind, text: data.script });
  }

  async function saveSlack(enabled: boolean) {
    const data = await act(
      () => api.put(`${base}/feeds/slack`, { enabled, slack_channel_id: channel.trim() || null, ...(token.trim() ? { slack_bot_token: token.trim() } : {}) }),
      enabled ? 'On. It looks every five minutes' : 'Off',
    );
    if (data) {
      setSlackOpen(false);
      setToken('');
    }
  }

  async function takeBack(importId: string) {
    await act(() => api.delete(`/companies/${companyId}/bank-reconciliation/imports/${importId}`), 'Its lines are gone');
    reload();
  }

  const slack = feeds.slack;

  return (
    <Card>
      <CardHeader className="pb-3">
        <CardTitle className="text-base">Where it reads from</CardTitle>
        <p className="text-sm text-muted-foreground">
          {feeds.statements.length === 0
            ? 'No bank account is in the app yet. Add it under Bank Reconciliation.'
            : feeds.statements.map((s) => `${s.account}${s.ends ? ` ending ${s.ends}` : ''}: ${s.to ? `statement up to ${shortDate(s.to)}` : 'no statement yet'}`).join('. ')}
        </p>
        {feeds.statements.filter((s) => s.heading === null).map((s) => (
          <Heading key={s.id} account={s} busy={busy} canEdit={canEdit}
            onChoose={async (method) => { await act(() => api.put(`/companies/${companyId}/payment-methods/${method}`, { bank_account_id: s.id }), 'Linked'); reload(); }} />
        ))}
      </CardHeader>
      <CardContent className="divide-y pt-0">
        {(Object.keys(MAILS) as (keyof typeof MAILS)[]).map((kind) => (
          <div key={kind} className="space-y-3 py-3">
            <Row title={MAILS[kind].title} what={MAILS[kind].what} on={feeds[kind].on} line={mailLine(feeds[kind])} note={feeds[kind].note}>
              {canEdit && (
                <>
                  <Button size="sm" variant="outline" disabled={busy} onClick={() => getScript(kind)}>{feeds[kind].on ? 'New script' : 'Set up'}</Button>
                  {feeds[kind].on && <Button size="sm" variant="ghost" disabled={busy} onClick={() => act(() => api.delete(`${base}/feeds/${kind}`), 'Off')}>Switch off</Button>}
                </>
              )}
            </Row>
            {script?.kind === kind && <Script text={script.text} mailbox={MAILS[kind].mailbox} onClose={() => { setScript(null); reload(); }} />}
            {kind === 'corporatepay' && <Files files={feeds.corporatepay.files} busy={busy} onTakeBack={canEdit ? takeBack : undefined} />}
          </div>
        ))}

        <div className="space-y-3 py-3">
          <Row title="Bank statements from Slack" what="A statement dropped in the channel is read within five minutes" on={slack.on}
            line={slack.on ? (slack.heard_at ? `Last looked ${when(slack.heard_at)}` : 'It has not looked yet') : ''} note={slack.note}>
            {canEdit && !slackOpen && (
              slack.on
                ? <Button size="sm" variant="ghost" disabled={busy} onClick={() => saveSlack(false)}>Switch off</Button>
                : <Button size="sm" variant="outline" disabled={busy} onClick={() => setSlackOpen(true)}>Set up</Button>
            )}
          </Row>
          {slackOpen && (
            <form className="grid gap-3 sm:grid-cols-2" onSubmit={(e) => { e.preventDefault(); saveSlack(true); }}>
              <div className="space-y-1">
                <Label htmlFor="feed-channel">Channel id</Label>
                <Input id="feed-channel" value={channel} onChange={(e) => setChannel(e.target.value)} placeholder="C…" autoComplete="off" />
              </div>
              <div className="space-y-1">
                <Label htmlFor="feed-token">Slack bot token</Label>
                <Input id="feed-token" type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} placeholder={slack.has_token ? 'Saved. Leave empty to keep it' : 'xoxb-…'} />
              </div>
              {problems.length > 0 && <ul className="space-y-1 text-sm text-destructive sm:col-span-2">{problems.map((p) => <li key={p}>{p}</li>)}</ul>}
              <div className="flex gap-2 sm:col-span-2">
                <Button type="submit" size="sm" disabled={busy}>Check and switch on</Button>
                <Button type="button" size="sm" variant="ghost" onClick={() => { setSlackOpen(false); setProblems([]); }}>Cancel</Button>
              </div>
            </form>
          )}
          <Files files={slack.files} busy={busy} onTakeBack={canEdit ? takeBack : undefined} />
        </div>
      </CardContent>
    </Card>
  );
}

/** Asks which heading in the books an account is, when the statement and the entries do not settle it. */
function Heading({ account, busy, canEdit, onChoose }: { account: StatementAccount; busy: boolean; canEdit: boolean; onChoose: (method: string) => void }) {
  const [method, setMethod] = useState('');
  const id = `heading-${account.id}`;
  return (
    <div className="space-y-2 rounded-md border p-3 text-sm">
      <Label htmlFor={id}>Which payment method in your books is the account ending {account.ends}?</Label>
      {account.choices.length === 0 ? (
        <p className="text-muted-foreground">None fits yet. Add one under Settings, Payment Methods.</p>
      ) : canEdit && (
        <div className="flex flex-wrap gap-2">
          <select id={id} className="h-10 min-w-0 flex-1 rounded-md border bg-background px-3" value={method} onChange={(e) => setMethod(e.target.value)}>
            <option value="">Choose one</option>
            {account.choices.map((c) => <option key={c.id} value={c.id}>{c.label}</option>)}
          </select>
          <Button size="sm" className="h-10" disabled={busy || !method} onClick={() => onChoose(method)}>Link</Button>
        </div>
      )}
      <p className="text-muted-foreground">It changes no entry and no balance.</p>
    </div>
  );
}

/** Statements that came by themselves, and what became of each. */
function Files({ files, busy, onTakeBack }: { files: StatementFile[]; busy: boolean; onTakeBack?: (importId: string) => void }) {
  if (files.length === 0) return null;
  const days = (f: StatementFile) => (f.from && f.to ? `, ${f.from === f.to ? shortDate(f.from) : `${shortDate(f.from)} to ${shortDate(f.to)}`}` : '');
  return (
    <ul className="divide-y text-sm">
      {files.map((f) => (
        <li key={f.id} className="flex items-start justify-between gap-3 py-2">
          <div className="min-w-0">
            <p className="break-words">{f.name} <span className="text-muted-foreground">{when(f.posted_at)}</span></p>
            <p className={f.status === 'refused' ? 'text-destructive' : 'text-muted-foreground'}>
              {f.status === 'read' ? `${f.added} new, ${f.already_there} already there${days(f)}.${f.matched ? ` ${f.matched} matched by themselves.` : ''}${f.note ? ` ${f.note}` : ''}` : f.note}
            </p>
          </div>
          {onTakeBack && f.import_id && <Button size="sm" variant="ghost" disabled={busy} onClick={() => onTakeBack(f.import_id!)}>Take back</Button>}
        </li>
      ))}
    </ul>
  );
}

function mailLine(feed: MailFeed): string {
  if (!feed.on) return '';
  if (!feed.heard_at) return 'The script has not been heard from yet';
  const last = feed.last_payment_at ? `, latest ${when(feed.last_payment_at)}` : '';
  const quiet = Date.now() - new Date(feed.heard_at).getTime() > QUIET_MS ? `. The script was last heard ${when(feed.heard_at)}` : '';
  return `${feed.payments.toLocaleString('en-IN')} read${last}${quiet}`;
}

function Row({ title, what, on, line, note, children }: { title: string; what: string; on: boolean; line: string; note: string | null; children: React.ReactNode }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div className="min-w-0">
        <p className="flex items-center gap-2 text-sm font-medium">{title} <Badge>{on ? 'On' : 'Off'}</Badge></p>
        <p className="text-sm text-muted-foreground">{what}</p>
        {line && <p className="text-xs text-muted-foreground">{line}</p>}
        {note && <p className="text-xs text-destructive">{note}</p>}
      </div>
      <div className="flex gap-2">{children}</div>
    </div>
  );
}

function Script({ text, mailbox, onClose }: { text: string; mailbox: string; onClose: () => void }) {
  return (
    <div className="space-y-3 rounded-md border p-3 text-sm">
      <ol className="list-decimal space-y-1 pl-5">
        <li>On a computer, sign in to {mailbox}, and open script.google.com.</li>
        <li>Press New project, clear what is there, and paste the script.</li>
        <li>Press Save, choose <strong>start</strong> beside Run, and press Run.</li>
        <li>Allow it. Google asks for the whole mailbox and says that the app is not verified, because the script is your own. It only looks for these mails, and changes nothing.</li>
      </ol>
      <p className="text-muted-foreground">The key is inside, so don't send the script to anybody. It is shown this once.</p>
      <div className="flex gap-2">
        <Button size="sm" onClick={async () => {
          try {
            await navigator.clipboard.writeText(text);
            toast.success('Copied');
          } catch {
            toast.error('Select the script and copy it by hand');
          }
        }}><Copy className="mr-2 h-4 w-4" /> Copy script</Button>
        <Button size="sm" variant="ghost" onClick={onClose}>Done</Button>
      </div>
      <textarea readOnly aria-label="Script" value={text} rows={6} className="w-full rounded-md border bg-muted p-2 font-mono text-xs" onFocus={(e) => e.target.select()} />
    </div>
  );
}
