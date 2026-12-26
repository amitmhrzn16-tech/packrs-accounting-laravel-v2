import { useEffect, useState } from 'react';
import { Check, Copy, KeyRound, Loader2, Pause, Play, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LoadingRows } from '@/components/ui/loading-rows';

interface VendorKey {
  id: string;
  name: string;
  vendor: string | null;
  ends_with: string;
  tools: string[];
  daily_limit: number;
  used_today?: number;
  state: 'on' | 'paused' | 'ended';
  last_used_at: string | null;
  name_is_shared: boolean;
}

interface Tool {
  name: string;
  title: string;
  about: string;
  writes: boolean;
}

interface Shown {
  token: string;
  vendor: string | null;
}

const NEW = 'new';

/**
 * Companies outside Packrs that get a key of their own. Each is a vendor record
 * with a few ticked tools: no login here, and no module it could open.
 */
export default function VendorKeysCard({ companyId }: { companyId: string }) {
  const [keys, setKeys] = useState<VendorKey[]>([]);
  const [tools, setTools] = useState<Tool[]>([]);
  const [vendors, setVendors] = useState<{ id: string; name: string }[]>([]);
  const [address, setAddress] = useState('');
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [shown, setShown] = useState<Shown | null>(null);
  const [copied, setCopied] = useState(false);
  const [vendorId, setVendorId] = useState('');
  const [company, setCompany] = useState('');
  const [phone, setPhone] = useState('');
  const [ticked, setTicked] = useState<string[]>([]);

  const base = `/companies/${companyId}/vendor-keys`;

  async function load() {
    try {
      const res = await api.get(base);
      setKeys(res.data?.data ?? []);
      setTools(res.data?.tools ?? []);
      setVendors(res.data?.vendors ?? []);
      setAddress(res.data?.address ?? '');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not load the vendor companies');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  async function change(work: () => Promise<any>, done: string) {
    try {
      setBusy(true);
      const res = await work();
      if (res.data?.token) {
        setShown({ token: res.data.token, vendor: res.data.vendor });
        setCopied(false);
      }
      toast.success(done);
      await load();

      return true;
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');

      return false;
    } finally {
      setBusy(false);
    }
  }

  async function add() {
    const name = vendorId === NEW ? company.trim() : vendors.find((v) => v.id === vendorId)?.name;
    if (!name) {
      toast.error('Choose a vendor, or type the new company’s name.');
      return;
    }
    const made = await change(
      () =>
        api.post(base, {
          name: `${name} key`,
          tools: ticked,
          ...(vendorId === NEW ? { new_vendor: { name, phone: phone.trim() || null } } : { vendor_id: vendorId }),
        }),
      'Key made',
    );
    if (made) {
      setVendorId('');
      setCompany('');
      setPhone('');
      setTicked([]);
    }
  }

  function toggle(key: VendorKey, tool: string) {
    const next = key.tools.includes(tool) ? key.tools.filter((t) => t !== tool) : [...key.tools, tool];
    change(() => api.put(`${base}/${key.id}`, { tools: next }), 'Saved');
  }

  function replace(key: VendorKey) {
    if (!confirm(`Make a new key for ${key.vendor}? The old one stops working at once.`)) return;
    change(() => api.post(`${base}/${key.id}/replace`), 'The old key has stopped');
  }

  function end(key: VendorKey) {
    if (!confirm(`End ${key.vendor}’s key for good?`)) return;
    change(() => api.post(`${base}/${key.id}/end`), 'Key ended');
  }

  function limit(key: VendorKey, value: string) {
    const uses = Number(value);
    if (!Number.isInteger(uses) || uses < 1 || uses === key.daily_limit) return;
    change(() => api.put(`${base}/${key.id}`, { daily_limit: uses }), 'Saved');
  }

  function copy(text: string) {
    navigator.clipboard.writeText(text).then(
      () => setCopied(true),
      () => toast.error('Could not copy. Select it and copy by hand.'),
    );
  }

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <KeyRound className="h-5 w-5" /> Add a vendor company
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          <p className="text-sm text-muted-foreground">
            The company gets a key for its own system. It has no login here and no modules, and it only ever
            sees its own records. Nothing is allowed until you tick it.
          </p>
          <div className="flex flex-wrap items-end gap-3">
            <div className="space-y-2">
              <Label htmlFor="key-vendor">Company</Label>
              <select
                id="key-vendor"
                value={vendorId}
                onChange={(e) => setVendorId(e.target.value)}
                className="h-10 min-w-56 rounded-md border border-input bg-background px-3 text-sm"
              >
                <option value="">Choose a vendor</option>
                <option value={NEW}>A new company</option>
                {vendors.map((v) => (
                  <option key={v.id} value={v.id}>
                    {v.name}
                  </option>
                ))}
              </select>
            </div>
            {vendorId === NEW && (
              <>
                <div className="space-y-2">
                  <Label htmlFor="key-company">Its name, as the DMS writes it</Label>
                  <Input id="key-company" value={company} onChange={(e) => setCompany(e.target.value)} />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="key-phone">Phone</Label>
                  <Input id="key-phone" value={phone} onChange={(e) => setPhone(e.target.value)} />
                </div>
              </>
            )}
          </div>
          <div className="grid gap-2 sm:grid-cols-2">
            {tools.map((t) => (
              <label key={t.name} className="flex items-start gap-2 text-sm">
                <input
                  type="checkbox"
                  className="mt-1"
                  checked={ticked.includes(t.name)}
                  onChange={() =>
                    setTicked((now) => (now.includes(t.name) ? now.filter((n) => n !== t.name) : [...now, t.name]))
                  }
                />
                <span>
                  <span className="font-medium">{t.title}</span>
                  {t.writes && <Badge variant="outline" className="ml-2">sends</Badge>}
                  <span className="block text-xs text-muted-foreground">{t.about}</span>
                </span>
              </label>
            ))}
          </div>
          <Button onClick={add} disabled={busy || !vendorId}>
            {busy ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Plus className="mr-2 h-4 w-4" />}
            Make the key
          </Button>
        </CardContent>
      </Card>

      {shown && (
        <Card className="border-emerald-300 bg-emerald-50/50">
          <CardHeader>
            <CardTitle>{shown.vendor}’s key</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3 text-sm">
            <p>
              Copy it now and give it to the vendor yourself. It is shown once, and a lost key can only be replaced.
            </p>
            <div className="flex gap-2">
              <code className="min-w-0 flex-1 break-all rounded-md border bg-background px-3 py-2 font-mono text-xs">
                {shown.token}
              </code>
              <Button variant="outline" size="sm" onClick={() => copy(shown.token)} aria-label="Copy the key">
                {copied ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
              </Button>
            </div>
            <p className="break-all text-xs text-muted-foreground">
              Address for its system: {address}. For its own Claude: {address}/claude
            </p>
            <Button variant="outline" size="sm" onClick={() => setShown(null)}>
              I have copied it
            </Button>
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Vendor companies</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <LoadingRows />
          ) : keys.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">None yet. Add one above.</p>
          ) : (
            <ul className="divide-y">
              {keys.map((k) => (
                <li key={k.id} className="space-y-3 py-4">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{k.vendor}</span>
                    <Badge variant={k.state === 'on' ? 'default' : 'secondary'}>{k.state}</Badge>
                    <span className="text-xs text-muted-foreground">
                      ends in {k.ends_with} · {k.used_today ?? 0} uses today ·{' '}
                      {k.last_used_at ? `last used ${new Date(k.last_used_at).toLocaleString()}` : 'never used'}
                    </span>
                  </div>
                  {k.name_is_shared && k.state !== 'ended' && (
                    <p className="text-xs text-amber-800">
                      Another vendor has the same name, so payments and COD stay shut for this key. Rename one of them.
                    </p>
                  )}
                  {k.state !== 'ended' && (
                    <>
                      <div className="flex flex-wrap gap-x-4 gap-y-1">
                        {tools.map((t) => (
                          <label key={t.name} className="flex items-center gap-1.5 text-xs">
                            <input
                              type="checkbox"
                              checked={k.tools.includes(t.name)}
                              disabled={busy}
                              onChange={() => toggle(k, t.name)}
                            />
                            {t.title}
                          </label>
                        ))}
                      </div>
                      <div className="flex flex-wrap items-center gap-2">
                        <label className="flex items-center gap-2 text-xs">
                          Uses a day
                          <Input
                            type="number"
                            min={1}
                            max={20000}
                            defaultValue={k.daily_limit}
                            className="h-8 w-24"
                            onBlur={(e) => limit(k, e.target.value)}
                          />
                        </label>
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={busy}
                          onClick={() =>
                            change(
                              () => api.put(`${base}/${k.id}`, { paused: k.state === 'on' }),
                              k.state === 'on' ? 'Paused' : 'On again',
                            )
                          }
                        >
                          {k.state === 'on' ? <Pause className="mr-1 h-4 w-4" /> : <Play className="mr-1 h-4 w-4" />}
                          {k.state === 'on' ? 'Pause' : 'Switch on'}
                        </Button>
                        <Button variant="outline" size="sm" disabled={busy} onClick={() => replace(k)}>
                          <RefreshCw className="mr-1 h-4 w-4" /> Replace
                        </Button>
                        <Button variant="ghost" size="sm" className="text-red-600" disabled={busy} onClick={() => end(k)}>
                          <Trash2 className="mr-1 h-4 w-4" /> End
                        </Button>
                      </div>
                    </>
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
