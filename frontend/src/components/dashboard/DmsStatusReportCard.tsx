import { useEffect, useState } from 'react';
import { Loader2, Truck } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Run {
  id: string;
  slot_at: string;
  manual: boolean;
  status: string;
  attempts: number;
  next_attempt_at: string | null;
  scanned: number | null;
  note: string | null;
}

interface Settings {
  enabled: boolean;
  has_token: boolean;
  slack_channel_id: string;
  wait_for_mac: boolean;
  slots: string[];
  timezone: string;
  runs: Run[];
}

const STATUS: Record<string, { label: string; className: string }> = {
  queued: { label: 'Waiting to start', className: 'text-muted-foreground' },
  running: { label: 'Reading the DMS', className: 'text-muted-foreground' },
  retrying: { label: 'Failed, trying again', className: 'text-amber-600' },
  posted: { label: 'Posted', className: 'text-green-600' },
  skipped: { label: 'Not needed', className: 'text-muted-foreground' },
  failed: { label: 'Failed', className: 'text-red-600' },
};

const BUSY = ['queued', 'running', 'retrying'];

/**
 * The DMS status report to Slack: switch, bot token, channel, and what became
 * of each report. Saves by itself, apart from the Settings form around it, so
 * the token never sits in that form.
 */
export default function DmsStatusReportCard({ companyId }: { companyId: string }) {
  const [settings, setSettings] = useState<Settings | null>(null);
  const [token, setToken] = useState('');
  const [channel, setChannel] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const [problems, setProblems] = useState<string[] | null>(null);

  const url = `/companies/${companyId}/integrations/dms-status-report`;

  async function load() {
    try {
      const res = await api.get(url);
      setSettings(res.data);
      setChannel((current) => current || res.data.slack_channel_id);
    } catch {
      // Admins only; for anybody else the card is not there.
      setSettings(null);
    }
  }

  useEffect(() => {
    setChannel('');
    load();
  }, [companyId]);

  const working = settings?.runs.some((r) => BUSY.includes(r.status)) ?? false;

  useEffect(() => {
    if (!working) return;
    const timer = setInterval(load, 15000);
    return () => clearInterval(timer);
  }, [working, companyId]);

  async function act(name: string, call: () => Promise<any>, done?: string) {
    setBusy(name);
    setProblems(null);
    try {
      const res = await call();
      if (res.data?.runs) setSettings(res.data);
      if (Array.isArray(res.data?.problems) && res.data.problems.length > 0) {
        setProblems(res.data.problems);
      } else if (done) {
        toast.success(done);
      }
      setToken('');
    } catch (err: any) {
      const data = err?.response?.data;
      if (Array.isArray(data?.problems)) {
        setProblems(data.problems);
        setToken('');
        await load();
      } else {
        toast.error(data?.message || 'That did not work');
      }
    } finally {
      setBusy(null);
    }
  }

  if (!settings) return null;

  const form = () => ({
    slack_channel_id: channel.trim(),
    ...(token.trim() ? { slack_bot_token: token.trim() } : {}),
  });

  const time = (iso: string) =>
    new Date(iso).toLocaleString('en-GB', {
      timeZone: settings.timezone,
      day: 'numeric',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
    });

  return (
    <div className="space-y-3 rounded-md border p-3">
      <div className="flex items-center gap-2">
        <Truck className="h-4 w-4" />
        <span className="text-sm font-semibold">DMS status report to Slack</span>
        <Badge variant={settings.enabled ? 'secondary' : 'outline'}>{settings.enabled ? 'On' : 'Off'}</Badge>
      </div>
      <p className="text-xs text-muted-foreground">
        Posts the package check and its PDF every day at {settings.slots.join(' and ')}, from this server.
        If the DMS or Slack is down it tries again for about 40 minutes.
      </p>

      <div className="grid gap-3 sm:grid-cols-2">
        <div className="space-y-1">
          <Label htmlFor="dms-report-token">Slack bot token</Label>
          <Input
            id="dms-report-token"
            type="password"
            autoComplete="off"
            value={token}
            onChange={(e) => setToken(e.target.value)}
            placeholder={settings.has_token ? 'Saved. Paste a new one to replace it' : 'xoxb-…'}
            className="font-mono text-xs"
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="dms-report-channel">Slack channel ID</Label>
          <Input
            id="dms-report-channel"
            value={channel}
            onChange={(e) => setChannel(e.target.value)}
            className="font-mono text-xs"
          />
        </div>
      </div>

      <label className="flex cursor-pointer items-start gap-2 text-sm">
        <input
          type="checkbox"
          className="mt-0.5 h-4 w-4"
          checked={settings.wait_for_mac}
          disabled={busy !== null}
          onChange={(e) => {
            const wait_for_mac = e.target.checked;
            act('mac', () => api.put(url, { wait_for_mac }), 'Saved');
          }}
        />
        <span>
          The Mac mini may still post
          <span className="block text-xs text-muted-foreground">
            Starts 12 minutes after the hour, and posts only if the Mac has not.
          </span>
        </span>
      </label>

      <div className="flex flex-wrap gap-2">
        <Button
          type="button"
          size="sm"
          variant="outline"
          disabled={busy !== null}
          onClick={() =>
            act(
              'check',
              async () => {
                await api.put(url, form());
                await load();
                return api.post(`${url}/check`);
              },
              'Everything works. Nothing was posted.',
            )
          }
        >
          {busy === 'check' && <Loader2 className="mr-1 h-3 w-3 animate-spin" />}
          Save and check connection
        </Button>
        <Button
          type="button"
          size="sm"
          variant="outline"
          disabled={busy !== null || working || !settings.has_token}
          onClick={() => act('send', () => api.post(`${url}/send`), 'Started. It takes a few minutes to reach Slack.')}
        >
          Send a report now
        </Button>
        <Button
          type="button"
          size="sm"
          variant={settings.enabled ? 'ghost' : 'default'}
          disabled={busy !== null}
          onClick={() =>
            act(
              'switch',
              () => api.put(url, settings.enabled ? { enabled: false } : { ...form(), enabled: true }),
              settings.enabled ? 'Switched off' : 'Switched on',
            )
          }
        >
          {busy === 'switch' && <Loader2 className="mr-1 h-3 w-3 animate-spin" />}
          {settings.enabled ? 'Switch off' : 'Switch on'}
        </Button>
      </div>

      {problems && problems.length > 0 && (
        <ul className="list-disc space-y-1 rounded bg-muted p-2 pl-6 text-xs text-red-600">
          {problems.map((p) => (
            <li key={p}>{p}</li>
          ))}
        </ul>
      )}

      {settings.runs.length > 0 && (
        <div className="space-y-1">
          <p className="text-xs font-semibold">Recent reports</p>
          <ul className="space-y-0.5 text-xs text-muted-foreground">
            {settings.runs.map((r) => (
              <li key={r.id}>
                {time(r.slot_at)}
                {r.manual ? ' (sent by hand)' : ''} ·{' '}
                <span className={STATUS[r.status]?.className}>{STATUS[r.status]?.label ?? r.status}</span>
                {r.status === 'posted' && r.scanned !== null ? ` · ${r.scanned} packages` : ''}
                {r.note ? ` · ${r.note}` : ''}
                {r.status === 'retrying' && r.next_attempt_at ? ` · next try ${time(r.next_attempt_at)}` : ''}
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}
