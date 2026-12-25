import { useEffect, useState } from 'react';
import { Check, Copy, Loader2, MessageSquare } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';

interface Link {
  id: string;
  slack_team_id: string;
  slack_user_id: string;
  slack_user_name: string | null;
  linked_at: string | null;
}

interface Action {
  id: string;
  slack_user_name: string | null;
  kind: string;
  name: string;
  outcome: string;
  message: string | null;
  created_at: string | null;
}

/**
 * Link your own Slack user to your login here, and see what Slack has done.
 *
 * The code is made here, where you are signed in, and typed into Slack, where
 * Slack vouches for who you are there. Neither half alone links anybody.
 */
export default function SlackLinkCard({ companyId }: { companyId: string }) {
  const [links, setLinks] = useState<Link[]>([]);
  const [actions, setActions] = useState<Action[]>([]);
  const [code, setCode] = useState<{ command: string; expires_at: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [copied, setCopied] = useState(false);
  const [hasSecret, setHasSecret] = useState(false);
  const [secret, setSecret] = useState('');
  const [savingSecret, setSavingSecret] = useState(false);

  async function load() {
    try {
      const [me, log] = await Promise.all([
        api.get(`/companies/${companyId}/integrations/slack/me`),
        api.get(`/companies/${companyId}/integrations/slack/actions`),
      ]);
      setLinks(me.data?.data ?? []);
      setHasSecret(!!me.data?.has_signing_secret);
      setActions((log.data?.data ?? []).slice(0, 15));
    } catch {
      // The card is optional; the rest of Settings still works.
    }
  }

  useEffect(() => {
    load();
  }, [companyId]);

  async function getCode() {
    setBusy(true);
    try {
      const res = await api.post(`/companies/${companyId}/integrations/slack/link-code`);
      setCode({ command: res.data.command, expires_at: res.data.expires_at });
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not make a code');
    } finally {
      setBusy(false);
    }
  }

  async function saveSecret() {
    setSavingSecret(true);
    try {
      await api.put(`/companies/${companyId}/integrations/slack/signing-secret`, {
        signing_secret: secret.trim() || null,
      });
      setSecret('');
      toast.success(secret.trim() ? 'Slack signing secret saved' : 'Slack signing secret removed');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not save it');
    } finally {
      setSavingSecret(false);
    }
  }

  async function unlink() {
    setBusy(true);
    try {
      await api.post(`/companies/${companyId}/integrations/slack/me/unlink`);
      toast.success('Slack unlinked');
      setCode(null);
      await load();
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-3 rounded-md border p-3">
      <div className="flex items-center gap-2">
        <MessageSquare className="h-4 w-4" />
        <span className="text-sm font-semibold">Your Slack link</span>
        {links.length > 0 ? (
          <Badge variant="secondary">Linked as @{links[0].slack_user_name || links[0].slack_user_id}</Badge>
        ) : (
          <Badge variant="outline">Not linked</Badge>
        )}
      </div>

      <div className="space-y-1">
        <p className="text-xs font-semibold">
          Slack app signing secret{' '}
          {hasSecret ? <Badge variant="secondary">Saved</Badge> : <Badge variant="outline">Not set</Badge>}
        </p>
        <p className="text-xs text-muted-foreground">
          From the Slack app&apos;s Basic Information page, under App Credentials. Company admins only. It is
          stored encrypted and never shown again.
        </p>
        <div className="flex gap-2">
          <input
            type="password"
            autoComplete="off"
            className="h-8 flex-1 rounded border bg-background px-2 font-mono text-xs"
            placeholder={hasSecret ? 'Paste a new one to replace it' : 'Paste the signing secret'}
            value={secret}
            onChange={(e) => setSecret(e.target.value)}
          />
          <Button type="button" size="sm" variant="outline" disabled={savingSecret || !secret.trim()} onClick={saveSecret}>
            {savingSecret ? 'Saving…' : 'Save'}
          </Button>
        </div>
      </div>

      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant="outline" disabled={busy} onClick={getCode}>
          {busy ? <Loader2 className="mr-1 h-3 w-3 animate-spin" /> : null}
          Get a Slack link code
        </Button>
        {links.length > 0 && (
          <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={unlink}>
            Unlink Slack
          </Button>
        )}
      </div>

      {code && (
        <div className="space-y-1 rounded bg-muted p-2">
          <p className="text-xs text-muted-foreground">
            Type this in Slack within 10 minutes. It works once.
          </p>
          <div className="flex items-center gap-2">
            <code className="font-mono text-sm">{code.command}</code>
            <Button
              type="button"
              size="sm"
              variant="ghost"
              onClick={async () => {
                await navigator.clipboard.writeText(code.command);
                setCopied(true);
                setTimeout(() => setCopied(false), 1500);
              }}
            >
              {copied ? <Check className="h-3 w-3" /> : <Copy className="h-3 w-3" />}
            </Button>
          </div>
        </div>
      )}

      {actions.length > 0 && (
        <div className="space-y-1">
          <p className="text-xs font-semibold">Recent Slack activity</p>
          <ul className="space-y-0.5 text-xs text-muted-foreground">
            {actions.map((a) => (
              <li key={a.id}>
                {a.created_at?.replace('T', ' ').slice(0, 16)} · @{a.slack_user_name || '?'} · {a.name} ·{' '}
                <span className={a.outcome === 'ok' ? 'text-green-600' : 'text-amber-600'}>{a.outcome}</span>
                {a.message ? ` · ${a.message}` : ''}
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}
