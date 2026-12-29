import { useEffect, useState } from 'react';
import { Loader2, MessageCircle } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Mode = 'practice' | 'test' | 'live';
type Facts = Record<'phone' | 'whatsapp' | 'cod_payout' | 'office_phones', string>;

interface Settings {
  mode: Mode;
  replies_on: boolean;
  day_on: boolean;
  paid_on: boolean;
  day_hour: number;
  send_by: 'both' | 'sms';
  has_whatchimp_token: boolean;
  has_aakash_token: boolean;
  whatchimp_phone_number_id: string | null;
  test_phone: string | null;
  facts: Facts;
  webhook_in: string;
  webhook_out: string;
  webhook_last_at: string | null;
  webhook_unread: string | null;
  last_problem: string | null;
  counted_at: string | null;
  count_problem: string | null;
  timezone: string;
  vendors: number;
  vendors_with_phone: number;
  today: { whatsapp: number; sms: number; held: number; failed: number };
  needs_person: { id: string; phone: string; vendor_name: string; needs_person_at: string; needs_person_why: string | null }[];
  recent: {
    id: string;
    vendor_name: string;
    direction: 'in' | 'out';
    channel: string;
    status: string;
    body: string | null;
    note: string | null;
    created_at: string;
  }[];
}

const MODES: { value: Mode; label: string; hint: string }[] = [
  { value: 'practice', label: 'Practice', hint: 'Nothing is sent. The list below shows what would have gone.' },
  { value: 'test', label: 'Test', hint: 'Only the test phone gets anything.' },
  { value: 'live', label: 'Live', hint: 'Vendors get the messages.' },
];

const SWITCHES: { key: 'replies_on' | 'day_on' | 'paid_on'; label: string; hint: string }[] = [
  { key: 'replies_on', label: 'Answer vendors on WhatsApp', hint: 'After the team has had two minutes to answer.' },
  { key: 'day_on', label: 'Evening report', hint: 'New parcels, delivered and COD with NCM included, late parcels, and those waiting for the vendor.' },
  { key: 'paid_on', label: 'COD paid', hint: 'Ten minutes after a cash-out is completed.' },
];

const blank = { whatchimp_token: '', whatchimp_phone_number_id: '', aakash_token: '', test_phone: '', whatsapp: '', cod_payout: '' };

/**
 * WhatsApp and SMS to vendors: keys, switches and what became of each message.
 * Saves by itself, apart from the Settings form around it, so the keys never
 * sit in that form.
 */
export default function VendorMessagesCard({ companyId }: { companyId: string }) {
  const [settings, setSettings] = useState<Settings | null>(null);
  const [form, setForm] = useState(blank);
  const [busy, setBusy] = useState<string | null>(null);
  const [report, setReport] = useState<string[]>([]);

  const url = `/companies/${companyId}/integrations/vendor-messages`;

  function show(data: Settings) {
    setSettings(data);
    setForm({
      ...blank,
      whatchimp_phone_number_id: data.whatchimp_phone_number_id ?? '',
      test_phone: data.test_phone ?? '',
      whatsapp: data.facts.whatsapp,
      cod_payout: data.facts.cod_payout,
    });
  }

  useEffect(() => {
    setReport([]);
    api
      .get(url)
      .then((res) => show(res.data))
      // Admins only; for anybody else the card is not there.
      .catch(() => setSettings(null));
  }, [companyId]);

  async function act(name: string, call: () => Promise<any>, done?: string) {
    setBusy(name);
    setReport([]);
    try {
      const res = await call();
      if (res.data?.mode) show(res.data);
      if (done) toast.success(done);
      return res.data;
    } catch (err: any) {
      const data = err?.response?.data;
      setReport(Array.isArray(data?.problems) ? data.problems : [data?.message || 'That did not work']);
      return null;
    } finally {
      setBusy(null);
    }
  }

  if (!settings) return null;

  const time = (iso: string) =>
    new Date(iso).toLocaleString('en-GB', {
      timeZone: settings.timezone,
      day: 'numeric',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
    });

  const save = () =>
    act(
      'save',
      () =>
        api.put(url, {
          whatchimp_phone_number_id: form.whatchimp_phone_number_id.trim() || null,
          test_phone: form.test_phone.trim() || null,
          facts: { whatsapp: form.whatsapp.trim(), cod_payout: form.cod_payout.trim() },
          ...(form.whatchimp_token.trim() ? { whatchimp_token: form.whatchimp_token.trim() } : {}),
          ...(form.aakash_token.trim() ? { aakash_token: form.aakash_token.trim() } : {}),
        }),
      'Saved',
    );

  async function check() {
    if (!(await save())) return;
    const found = await act('check', () => api.post(`${url}/check`));
    if (!found) return;
    setReport([
      ...Object.entries((found.templates ?? {}) as Record<string, string>).map(([name, state]) => `Template ${name}: ${state}`),
      ...(found.sms_left === null ? [] : [`SMS left at Aakash: ${found.sms_left}`]),
      ...found.problems,
    ]);
  }

  const field = (key: keyof typeof blank, label: string, more: { type?: string; placeholder?: string } = {}) => (
    <div className="space-y-1">
      <Label htmlFor={`vendor-messages-${key}`}>{label}</Label>
      <Input
        id={`vendor-messages-${key}`}
        autoComplete="off"
        value={form[key]}
        onChange={(e) => setForm({ ...form, [key]: e.target.value })}
        className="text-xs"
        {...more}
      />
    </div>
  );

  return (
    <div className="space-y-3 rounded-md border p-3">
      <div className="flex items-center gap-2">
        <MessageCircle className="h-4 w-4" />
        <span className="text-sm font-semibold">WhatsApp and SMS to vendors</span>
        <Badge variant={settings.mode === 'live' ? 'secondary' : 'outline'}>
          {MODES.find((m) => m.value === settings.mode)?.label}
        </Badge>
      </div>
      <p className="text-xs text-muted-foreground">
        Messages go only to the number on a vendor's own DMS record. People who receive parcels get none.
        {` ${settings.vendors_with_phone} of ${settings.vendors} vendors have a number.`}
      </p>

      <div className="grid gap-3 sm:grid-cols-2">
        {field('whatchimp_token', 'WhatChimp API key', {
          type: 'password',
          placeholder: settings.has_whatchimp_token ? 'Saved. Paste a new one to replace it' : '',
        })}
        {field('whatchimp_phone_number_id', 'WhatChimp phone number ID (older keys only)', {
          placeholder: 'Leave empty if the key starts with wc_live_',
        })}
        {field('aakash_token', 'Aakash SMS auth token', {
          type: 'password',
          placeholder: settings.has_aakash_token ? 'Saved. Paste a new one to replace it' : '',
        })}
        {field('whatsapp', 'WhatsApp number on WhatChimp', { placeholder: '98…' })}
        {field('test_phone', 'Your own number, for tests', { placeholder: '98…' })}
        {field('cod_payout', 'When COD is paid', { placeholder: 'Every Sunday and Wednesday' })}
      </div>

      <div className="space-y-1 text-xs">
        <p className="font-semibold">Web addresses for WhatChimp</p>
        <p className="break-all">
          Incoming: <code>{settings.webhook_in}</code>
        </p>
        <p className="break-all">
          Outgoing: <code>{settings.webhook_out}</code>
        </p>
        <p className="text-muted-foreground">
          With a key that starts with wc_live_, WhatChimp needs only the incoming one, for message.incoming and message.outgoing. Treat them like a password.{' '}
          {settings.webhook_last_at ? `Last message ${time(settings.webhook_last_at)}.` : 'No message has come in yet.'}
          {settings.webhook_unread ? ` One could not be read. Its fields: ${settings.webhook_unread}` : ''}
        </p>
      </div>

      <div className="space-y-2">
        {SWITCHES.map((s) => (
          <label key={s.key} className="flex cursor-pointer items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-0.5 h-4 w-4"
              checked={settings[s.key]}
              disabled={busy !== null}
              onChange={(e) => {
                const on = e.target.checked;
                act(s.key, () => api.put(url, { [s.key]: on }), on ? 'Switched on' : 'Switched off');
              }}
            />
            <span>
              {s.label}
              <span className="block text-xs text-muted-foreground">{s.hint}</span>
            </span>
          </label>
        ))}
        <div className="flex flex-wrap gap-3 text-sm">
          <label className="flex items-center gap-2">
            Send by
            <select
              className="rounded border bg-background px-2 py-1 text-xs"
              value={settings.send_by}
              disabled={busy !== null}
              onChange={(e) => {
                const send_by = e.target.value;
                act('send_by', () => api.put(url, { send_by }), 'Saved');
              }}
            >
              <option value="both">WhatsApp, and SMS if it does not arrive</option>
              <option value="sms">SMS only</option>
            </select>
          </label>
          <label className="flex items-center gap-2">
            Evening report at
            <select
              className="rounded border bg-background px-2 py-1 text-xs"
              value={settings.day_hour}
              disabled={busy !== null}
              onChange={(e) => {
                const day_hour = Number(e.target.value);
                act('day_hour', () => api.put(url, { day_hour }), 'Saved');
              }}
            >
              {[19, 20].map((h) => (
                <option key={h} value={h}>
                  {h - 12} PM
                </option>
              ))}
            </select>
          </label>
        </div>
      </div>

      <div className="space-y-1">
        <div className="flex flex-wrap gap-2">
          {MODES.map((m) => (
            <Button
              key={m.value}
              type="button"
              size="sm"
              variant={settings.mode === m.value ? 'default' : 'outline'}
              disabled={busy !== null || settings.mode === m.value}
              onClick={() => act('mode', () => api.put(url, { mode: m.value }), `${m.label} mode`)}
            >
              {m.label}
            </Button>
          ))}
        </div>
        <p className="text-xs text-muted-foreground">{MODES.find((m) => m.value === settings.mode)?.hint}</p>
      </div>

      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant="outline" disabled={busy !== null} onClick={check}>
          {(busy === 'save' || busy === 'check') && <Loader2 className="mr-1 h-3 w-3 animate-spin" />}
          Save and check connection
        </Button>
        <Button
          type="button"
          size="sm"
          variant="outline"
          disabled={busy !== null}
          onClick={() => act('phones', () => api.post(`${url}/phones`, {}, { timeout: 600000 }), 'Vendor numbers read')}
        >
          {busy === 'phones' && <Loader2 className="mr-1 h-3 w-3 animate-spin" />}
          Read vendor numbers from the DMS
        </Button>
        {(['sms', 'whatsapp'] as const).map((channel) => (
          <Button
            key={channel}
            type="button"
            size="sm"
            variant="outline"
            disabled={busy !== null || settings.mode !== 'test'}
            onClick={() => act('test', () => api.post(`${url}/test`, { channel }), 'Sent to your test phone')}
          >
            {channel === 'sms' ? 'Send me a test SMS' : 'Send me a test WhatsApp'}
          </Button>
        ))}
      </div>

      {(report.length > 0 || settings.last_problem || settings.count_problem) && (
        <ul className="list-disc space-y-1 rounded bg-muted p-2 pl-6 text-xs">
          {settings.count_problem && <li>{settings.count_problem}</li>}
          {settings.last_problem && <li className="text-red-600">{settings.last_problem}</li>}
          {report.map((line) => (
            <li key={line}>{line}</li>
          ))}
        </ul>
      )}

      {settings.needs_person.length > 0 && (
        <div className="space-y-1">
          <p className="text-xs font-semibold">Waiting for a person</p>
          <ul className="space-y-1 text-xs">
            {settings.needs_person.map((c) => (
              <li key={c.id} className="flex items-center justify-between gap-2">
                <span>
                  {c.vendor_name} ({c.phone}) · {time(c.needs_person_at)} · {c.needs_person_why}
                </span>
                <Button
                  type="button"
                  size="sm"
                  variant="ghost"
                  disabled={busy !== null}
                  onClick={() => act('done', () => api.post(`${url}/chats/${c.id}/done`))}
                >
                  Done
                </Button>
              </li>
            ))}
          </ul>
        </div>
      )}

      {settings.recent.length > 0 && (
        <div className="space-y-1">
          <p className="text-xs font-semibold">
            Today: {settings.today.whatsapp} WhatsApp, {settings.today.sms} SMS, {settings.today.held} not sent (practice),{' '}
            {settings.today.failed} failed
          </p>
          <ul className="max-h-64 space-y-1 overflow-y-auto text-xs text-muted-foreground">
            {settings.recent.map((m) => (
              <li key={m.id} className="whitespace-pre-line">
                {time(m.created_at)} · {m.direction === 'in' ? 'from' : 'to'} {m.vendor_name} · {m.channel} · {m.status}
                {m.note ? ` (${m.note})` : ''}: {m.body}
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}
