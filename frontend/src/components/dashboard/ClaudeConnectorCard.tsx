import { useEffect, useState } from 'react';
import { Bot, Check, Copy, Loader2, PencilLine, Plus, ShieldCheck, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Connection {
  id: string;
  name: string;
  /** 'hr_agent', 'label_reader' and 'support_site' are the small ones, for one job each. */
  scope?: string | null;
  is_active: boolean;
  can_write: boolean;
  last_used_at: string | null;
  created_at: string | null;
  is_mine: boolean;
  owner: string | null;
}

interface Tool {
  name: string;
  title: string;
  allowed: boolean;
  reason: string | null;
}

interface Issued {
  token: string;
  url: string;
  name: string;
  scope?: string | null;
  tools: Tool[];
  allowed_count: number;
}

/**
 * Issuing a Claude connector without a terminal.
 *
 * The artisan command came first and assumed a shell. Plenty of people who run
 * these books have a browser and a deploy pipeline and nothing else, which made
 * the one feature they had asked for the one they could not reach.
 *
 * A connector carries its owner's access and not one permission more, so this
 * issues one for whoever is signed in and never asks who it is for.
 */
export default function ClaudeConnectorCard({ companyId }: { companyId: string }) {
  const [connections, setConnections] = useState<Connection[]>([]);
  const [seesEveryone, setSeesEveryone] = useState(false);
  const [canAllowWriting, setCanAllowWriting] = useState(false);
  const [switching, setSwitching] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [name, setName] = useState('');
  const [scope, setScope] = useState('');
  const [issuing, setIssuing] = useState(false);
  const [issued, setIssued] = useState<Issued | null>(null);
  const [copied, setCopied] = useState<string | null>(null);

  async function load() {
    try {
      const res = await api.get(`/companies/${companyId}/mcp-connections`);
      setConnections(res.data?.data ?? []);
      setSeesEveryone(!!res.data?.sees_everyone);
      setCanAllowWriting(!!res.data?.can_allow_writing);
    } catch {
      toast.error('Failed to load connectors');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    if (companyId) load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  async function issue() {
    if (!name.trim()) {
      toast.error('Give it a name, so it can be told apart when revoking.');
      return;
    }
    try {
      setIssuing(true);
      const res = await api.post(`/companies/${companyId}/mcp-connections`, { name: name.trim(), scope: scope || null });
      setIssued(res.data);
      setName('');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to issue connector');
    } finally {
      setIssuing(false);
    }
  }

  async function revoke(c: Connection) {
    if (!confirm(`Revoke "${c.name}"? It stops working on its next request.`)) return;
    try {
      await api.post(`/companies/${companyId}/mcp-connections/${c.id}/revoke`);
      toast.success('Connector revoked');
      await load();
    } catch {
      toast.error('Failed to revoke');
    }
  }

  async function setWriting(c: Connection, enabled: boolean) {
    if (
      enabled &&
      !confirm(
        c.scope === 'label_reader' ? `Let "${c.name}" hand in labels? What is entered is decided on the WhatsApp Labels page.` :
        c.scope ? `Let "${c.name}" make hiring and joining links? It still cannot approve anybody or see their forms.` :
        `Let "${c.name}" add and approve entries as ${c.is_mine ? 'you' : c.owner ?? 'its owner'}? ` +
          'Claude asks before each change, and every change is in the audit log.',
      )
    )
      return;
    try {
      setSwitching(c.id);
      const res = await api.post(`/companies/${companyId}/mcp-connections/${c.id}/writing`, { enabled });
      toast.success(res.data?.message ?? 'Saved');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to change it');
    } finally {
      setSwitching(null);
    }
  }

  function copy(text: string, what: string) {
    navigator.clipboard.writeText(text).then(
      () => {
        setCopied(what);
        setTimeout(() => setCopied(null), 2000);
      },
      () => toast.error('Could not copy — select it and copy by hand.'),
    );
  }

  const addCommand = issued
    ? `claude mcp add --transport http ${issued.scope === 'label_reader' ? 'packrs-labels' : 'packrs'} ${issued.url} --header "Authorization: Bearer ${issued.token}"`
    : '';

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <Bot className="h-5 w-5" /> Claude connector
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <p className="text-sm text-muted-foreground">
            Lets Claude read this company&rsquo;s books, from the financial statements to
            vouchers, COD, attendance and stock. It can never see more than you can see in this
            app, so a connector you issue carries your own access and nothing more.
          </p>
          <p className="text-sm text-muted-foreground">
            A new connector only reads. A company admin can also let one add and approve entries,
            below. It then follows the same rules as the screens, including two people for a
            voucher. It cannot delete, post to the ledger or pay anybody.
          </p>

          <div className="flex flex-wrap items-end gap-3">
            <div className="min-w-56 flex-1 space-y-2">
              <Label htmlFor="connector-name">What is it for?</Label>
              <Input
                id="connector-name"
                value={name}
                placeholder="My laptop"
                onChange={(e) => setName(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && issue()}
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="connector-scope">What may it use?</Label>
              <select
                id="connector-scope"
                value={scope}
                onChange={(e) => setScope(e.target.value)}
                className="h-10 rounded-md border border-input bg-background px-3 text-sm"
              >
                <option value="">Everything I can see</option>
                <option value="hr_agent">HR agent: onboarding links and staff totals</option>
                <option value="label_reader">Label reader: hands in WhatsApp labels</option>
                {seesEveryone && <option value="support_site">Support system: vendors&rsquo; parcels, COD and problems</option>}
              </select>
            </div>
            <Button onClick={issue} disabled={issuing}>
              {issuing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Plus className="mr-2 h-4 w-4" />}
              Issue connector
            </Button>
          </div>
        </CardContent>
      </Card>

      {/* The token, once. Kept on screen until it is dismissed rather than
          shown in a toast: it cannot be recovered, and a message that fades
          after four seconds is how it gets lost. */}
      {issued && (
        <Card className="border-emerald-300 bg-emerald-50/50">
          <CardHeader>
            <CardTitle className="flex items-center gap-2 text-emerald-900">
              <ShieldCheck className="h-5 w-5" /> &ldquo;{issued.name}&rdquo; is ready
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-4 text-sm">
            <div className="rounded-md border border-amber-300 bg-amber-50 p-3 text-amber-900">
              <strong>Copy this now.</strong> It is shown once and never again — only a
              fingerprint of it is stored, so if you lose it you will need to issue another.
            </div>

            <div className="space-y-2">
              <Label>Token</Label>
              <div className="flex gap-2">
                <code className="min-w-0 flex-1 truncate rounded-md border bg-background px-3 py-2 font-mono text-xs">
                  {issued.token}
                </code>
                <Button variant="outline" size="sm" onClick={() => copy(issued.token, 'token')}>
                  {copied === 'token' ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
                </Button>
              </div>
            </div>

            {issued.scope === 'support_site' ? (
              <p>
                In the support system, open <strong>Automation</strong>, paste this token under{' '}
                <strong>Accounting</strong> and press <strong>Save and test</strong>. It reads each vendor&rsquo;s
                parcels, COD and WhatsApp problems, and nothing else.
              </p>
            ) : (<>
            <div className="space-y-2">
              <Label>In Claude Code, run this</Label>
              <div className="flex gap-2">
                <code className="min-w-0 flex-1 truncate rounded-md border bg-background px-3 py-2 font-mono text-xs">
                  {addCommand}
                </code>
                <Button variant="outline" size="sm" onClick={() => copy(addCommand, 'command')}>
                  {copied === 'command' ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
                </Button>
              </div>
              <p className="text-xs text-muted-foreground">
                On claude.ai instead: Settings, Connectors, Add custom connector, with the URL{' '}
                <code className="font-mono">{issued.url}</code> and that token as the credential.
              </p>
            </div>

            {/* What it will actually answer. A connector issued to somebody
                without the grants is empty, and from Claude's end empty looks
                exactly like broken — so the gate that closed is named here,
                where somebody can still do something about it. */}
            <div className="space-y-1">
              <Label>
                It can answer {issued.allowed_count} of {issued.tools.length}
              </Label>
              <ul className="space-y-1">
                {issued.tools.map((t) => (
                  <li key={t.name} className="flex flex-wrap items-baseline gap-2 text-xs">
                    <Badge variant={t.allowed ? 'default' : 'secondary'}>
                      {t.allowed ? 'yes' : 'no'}
                    </Badge>
                    <span className="font-medium">{t.title}</span>
                    {t.reason && <span className="text-muted-foreground">— {t.reason}</span>}
                  </li>
                ))}
              </ul>
              {issued.allowed_count === 0 && (
                <p className="pt-1 text-xs text-amber-800">
                  This connector will answer nothing until those are granted. It is not broken —
                  it carries your access, and you do not have those yet.
                </p>
              )}
            </div>
            </>)}

            <Button variant="outline" size="sm" onClick={() => setIssued(null)}>
              I have copied it
            </Button>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle>{seesEveryone ? 'All connectors' : 'Your connectors'}</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <LoadingRows />
          ) : connections.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              None yet. Issue one above.
            </p>
          ) : (
            <ul className="divide-y">
              {connections.map((c) => (
                <li key={c.id} className="flex flex-wrap items-center gap-3 py-3">
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-2">
                      <span className="truncate font-medium">{c.name}</span>
                      {c.scope && <Badge variant="outline" className="whitespace-nowrap">{c.scope === 'label_reader' ? 'Label reader only' : c.scope === 'support_site' ? 'Support system only' : 'HR agent only'}</Badge>}
                      {!c.is_active && <Badge variant="secondary">revoked</Badge>}
                      {c.is_active && (
                        <Badge variant={c.can_write ? 'default' : 'secondary'} className="whitespace-nowrap">
                          {c.can_write ? 'can make changes' : 'reads only'}
                        </Badge>
                      )}
                      {c.owner && !c.is_mine && (
                        <Badge variant="outline" className="whitespace-nowrap">{c.owner}</Badge>
                      )}
                    </div>
                    <p className="text-xs text-muted-foreground">
                      {c.last_used_at ? `Last used ${c.last_used_at}` : 'Never used'}
                    </p>
                  </div>
                  {c.is_active && c.scope !== 'support_site' && (c.can_write || canAllowWriting) && (
                    <Button
                      variant="outline"
                      size="sm"
                      disabled={switching === c.id}
                      onClick={() => setWriting(c, !c.can_write)}
                    >
                      <PencilLine className="mr-1 h-4 w-4" />
                      {c.can_write ? 'Stop changes' : 'Allow changes'}
                    </Button>
                  )}
                  {c.is_active && (
                    <Button
                      variant="ghost"
                      size="sm"
                      className="text-red-600 hover:text-red-700"
                      onClick={() => revoke(c)}
                    >
                      <Trash2 className="mr-1 h-4 w-4" /> Revoke
                    </Button>
                  )}
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
