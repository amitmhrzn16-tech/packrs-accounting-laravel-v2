import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Camera, Copy, Fingerprint, Plus, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { Pagination } from '@/components/dashboard/Pagination';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Combobox } from '@/components/ui/combobox';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';

interface Device {
  id: string;
  name: string;
  last_seen_at: string | null;
  clock_drift_seconds: number | null;
  users_count: number;
  punches_count: number;
}

interface DeviceUser {
  id: string;
  device_user_id: string;
  name: string | null;
  staff_id: string | null;
  staff?: { id: string; name: string; position?: string } | null;
  device?: { id: string; name: string } | null;
  punches: number;
  last_punch: string | null;
}

interface Punch {
  id: string;
  device_user_id: string;
  device_user_name: string | null;
  punched_at: string;
  staff?: { id: string; name: string } | null;
  device?: { id: string; name: string } | null;
  has_photo: boolean;
  has_clip: boolean;
  media_missing_reason: string | null;
  media_received_at: string | null;
}

const th = 'px-3 py-2 text-left font-semibold text-muted-foreground';

function ago(iso: string | null): string {
  if (!iso) return 'never';
  const mins = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
  if (mins < 2) return 'just now';
  if (mins < 60) return `${mins} min ago`;
  if (mins < 48 * 60) return `${Math.round(mins / 60)} h ago`;
  return `${Math.round(mins / 1440)} days ago`;
}

export default function FingerprintPunchesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canManage = can('fingerprint_punches', 'approve');
  const base = `/companies/${companyId}/biometric`;

  const [devices, setDevices] = useState<Device[]>([]);
  const [users, setUsers] = useState<DeviceUser[]>([]);
  const [staff, setStaff] = useState<{ id: string; name: string }[]>([]);
  const [punches, setPunches] = useState<Punch[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(50);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [staffFilter, setStaffFilter] = useState('all');

  const [adding, setAdding] = useState(false);
  const [newName, setNewName] = useState('Office fingerprint');
  const [newToken, setNewToken] = useState<string | null>(null);
  const [viewing, setViewing] = useState<Punch | null>(null);

  async function loadDevices() {
    try {
      const [d, u] = await Promise.all([api.get(`${base}/devices`), api.get(`${base}/users`)]);
      setDevices(d.data?.data ?? []);
      setUsers(u.data?.data ?? []);
    } catch {
      toast.error('Failed to load fingerprint devices');
    }
  }

  async function loadPunches() {
    try {
      const res = await api.get(`${base}/punches`, {
        params: {
          page,
          per_page: perPage,
          from: from || undefined,
          to: to || undefined,
          staff_id: staffFilter !== 'all' && staffFilter !== 'unlinked' ? staffFilter : undefined,
          unlinked: staffFilter === 'unlinked' ? 1 : undefined,
        },
      });
      setPunches(res.data?.data ?? []);
      setTotal(res.data?.total ?? 0);
    } catch {
      toast.error('Failed to load punches');
    }
  }

  useEffect(() => {
    loadDevices();
    fetchAllPages<{ id: string; name: string }>(`/companies/${companyId}/staff/options`, { per_page: 100 })
      .then((all) => setStaff(all.sort((a, b) => a.name.localeCompare(b.name))))
      .catch(() => toast.error('Failed to load staff list'));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId]);

  useEffect(() => {
    loadPunches();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, page, perPage, from, to, staffFilter]);

  async function addDevice() {
    try {
      const res = await api.post(`${base}/devices`, { name: newName });
      setNewToken(res.data.token);
      await loadDevices();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not add the device');
    }
  }

  async function revoke(d: Device) {
    if (!window.confirm(`Remove "${d.name}"? Its collector will stop being accepted.`)) return;
    try {
      await api.delete(`${base}/devices/${d.id}`);
      toast.success('Device removed');
      await loadDevices();
    } catch {
      toast.error('Could not remove the device');
    }
  }

  async function link(u: DeviceUser, staffId: string) {
    try {
      await api.put(`${base}/users/${u.id}`, { staff_id: staffId === 'none' ? null : staffId });
      toast.success(staffId === 'none' ? 'Unlinked' : 'Linked — attendance filled in from earlier punches');
      await Promise.all([loadDevices(), loadPunches()]);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not link');
    }
  }

  const staffOptions = useMemo(
    () => [{ value: 'none', label: '— Not linked —' }, ...staff.map((s) => ({ value: s.id, label: s.name }))],
    [staff],
  );
  const unlinked = users.filter((u) => !u.staff_id).length;

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold">Fingerprint Punches</h1>
          <p className="text-sm text-muted-foreground">
            Punches from the office fingerprint device, with a photo and short clip from the camera.
            Linked staff get their attendance filled in automatically.
          </p>
        </div>
        {canManage && (
          <Button onClick={() => { setAdding(true); setNewToken(null); }}>
            <Plus className="mr-1 h-4 w-4" /> Add device
          </Button>
        )}
      </div>

      <Tabs defaultValue="punches">
        <TabsList>
          <TabsTrigger value="punches">Punches</TabsTrigger>
          <TabsTrigger value="devices">
            Devices {unlinked > 0 && <Badge variant="secondary" className="ml-2">{unlinked} to link</Badge>}
          </TabsTrigger>
        </TabsList>

        <TabsContent value="punches" className="space-y-4">
          <Card>
            <CardContent className="grid gap-4 pt-6 sm:grid-cols-3">
              <div>
                <Label className="mb-2 block">From</Label>
                <Input type="date" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
              </div>
              <div>
                <Label className="mb-2 block">To</Label>
                <Input type="date" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
              </div>
              <div>
                <Label className="mb-2 block">Staff</Label>
                <Combobox
                  value={staffFilter}
                  onChange={(v) => { setStaffFilter(v); setPage(1); }}
                  options={[
                    { value: 'all', label: 'Everyone' },
                    { value: 'unlinked', label: 'Not linked to staff' },
                    ...staff.map((s) => ({ value: s.id, label: s.name })),
                  ]}
                />
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardContent className="pt-6">
              {punches.length === 0 ? (
                <p className="py-8 text-center text-sm text-muted-foreground">No punches yet.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className={th}>Time</th>
                        <th className={th}>Staff</th>
                        <th className={th}>On the device</th>
                        <th className={th}>Footage</th>
                      </tr>
                    </thead>
                    <tbody>
                      {punches.map((p) => (
                        <tr key={p.id} className="border-b last:border-0">
                          <td className="px-3 py-2 font-medium whitespace-nowrap">{p.punched_at}</td>
                          <td className="px-3 py-2">
                            {p.staff?.name ?? <span className="text-muted-foreground">Not linked</span>}
                          </td>
                          <td className="px-3 py-2 text-muted-foreground">
                            #{p.device_user_id} {p.device_user_name ?? ''}
                          </td>
                          <td className="px-3 py-2">
                            {p.has_photo ? (
                              <button type="button" onClick={() => setViewing(p)} className="block">
                                <img
                                  src={`/api${base}/punches/${p.id}/photo`}
                                  alt={`Punch at ${p.punched_at}`}
                                  loading="lazy"
                                  className="h-12 w-20 rounded object-cover"
                                />
                              </button>
                            ) : (
                              <span className="text-xs text-muted-foreground">
                                {p.media_missing_reason ?? (p.media_received_at ? 'None' : 'Waiting…')}
                              </span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <Pagination
                page={page}
                perPage={perPage}
                total={total}
                onPageChange={setPage}
                onPerPageChange={(n) => { setPerPage(n); setPage(1); }}
              />
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="devices" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base">
                <Fingerprint className="h-4 w-4" /> Devices
              </CardTitle>
            </CardHeader>
            <CardContent>
              {devices.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  No device yet. Choose <strong>Add device</strong> and put its token in the collector's config.ini.
                </p>
              ) : (
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className={th}>Name</th>
                      <th className={th}>Last heard from</th>
                      <th className={th}>Device clock</th>
                      <th className={th}>Users</th>
                      <th className={th}>Punches</th>
                      <th className={th} />
                    </tr>
                  </thead>
                  <tbody>
                    {devices.map((d) => {
                      const off = Math.abs(d.clock_drift_seconds ?? 0) > 60;
                      return (
                        <tr key={d.id} className="border-b last:border-0">
                          <td className="px-3 py-2 font-medium">{d.name}</td>
                          <td className="px-3 py-2">{ago(d.last_seen_at)}</td>
                          <td className={`px-3 py-2 ${off ? 'text-red-600' : 'text-muted-foreground'}`}>
                            {d.clock_drift_seconds === null
                              ? '—'
                              : off
                                ? `${d.clock_drift_seconds > 0 ? '+' : ''}${d.clock_drift_seconds}s out — correct it on the device`
                                : 'on time'}
                          </td>
                          <td className="px-3 py-2">{d.users_count}</td>
                          <td className="px-3 py-2">{d.punches_count}</td>
                          <td className="px-3 py-2 text-right">
                            {canManage && (
                              <Button size="sm" variant="ghost" className="text-red-600" onClick={() => revoke(d)} title="Remove">
                                <Trash2 className="h-4 w-4" />
                              </Button>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">People on the device</CardTitle>
              <p className="text-sm text-muted-foreground">
                Link each fingerprint user to a staff member. Punches already received are filled into attendance when you link.
              </p>
            </CardHeader>
            <CardContent>
              {users.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  The list appears once the collector has connected.
                </p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className={th}>No.</th>
                        <th className={th}>Name on device</th>
                        <th className={th}>Punches</th>
                        <th className={th}>Last punch</th>
                        <th className={th}>Staff member</th>
                      </tr>
                    </thead>
                    <tbody>
                      {users.map((u) => (
                        <tr key={u.id} className="border-b last:border-0">
                          <td className="px-3 py-2 text-muted-foreground">{u.device_user_id}</td>
                          <td className="px-3 py-2 font-medium">{u.name || '—'}</td>
                          <td className="px-3 py-2">{u.punches}</td>
                          <td className="px-3 py-2 text-muted-foreground whitespace-nowrap">{u.last_punch ?? '—'}</td>
                          <td className="px-3 py-2 min-w-[14rem]">
                            {canManage ? (
                              <Combobox
                                value={u.staff_id ?? 'none'}
                                onChange={(v) => link(u, v)}
                                options={staffOptions}
                                placeholder="Choose staff"
                              />
                            ) : (
                              u.staff?.name ?? <span className="text-muted-foreground">Not linked</span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={adding} onOpenChange={(o) => { if (!o) setAdding(false); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{newToken ? 'Device added' : 'Add fingerprint device'}</DialogTitle>
          </DialogHeader>
          {newToken ? (
            <div className="space-y-3">
              <p className="text-sm">
                Put this token in <code>config.ini</code> on the office PC, after <code>token =</code>.
                <strong> It is shown only once.</strong>
              </p>
              <div className="flex gap-2">
                <Input readOnly value={newToken} className="font-mono text-xs" onFocus={(e) => e.target.select()} />
                <Button
                  aria-label="Copy"
                  variant="outline"
                  onClick={() => navigator.clipboard.writeText(newToken).then(() => toast.success('Copied'))}
                >
                  <Copy className="h-4 w-4" />
                </Button>
              </div>
              <div className="flex justify-end">
                <Button onClick={() => setAdding(false)}>Done</Button>
              </div>
            </div>
          ) : (
            <div className="space-y-3">
              <Label htmlFor="device-name">Name</Label>
              <Input id="device-name" value={newName} onChange={(e) => setNewName(e.target.value)} />
              <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={() => setAdding(false)}>Cancel</Button>
                <Button onClick={addDevice} disabled={!newName.trim()}>Add</Button>
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>

      <Dialog open={!!viewing} onOpenChange={(o) => { if (!o) setViewing(null); }}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Camera className="h-4 w-4" />
              {viewing?.staff?.name ?? `#${viewing?.device_user_id} ${viewing?.device_user_name ?? ''}`} · {viewing?.punched_at}
            </DialogTitle>
          </DialogHeader>
          {viewing && (viewing.has_clip ? (
            <video
              src={`/api${base}/punches/${viewing.id}/clip`}
              poster={`/api${base}/punches/${viewing.id}/photo`}
              controls
              autoPlay
              muted
              className="w-full rounded"
            />
          ) : (
            <img src={`/api${base}/punches/${viewing.id}/photo`} alt="" className="w-full rounded" />
          ))}
        </DialogContent>
      </Dialog>
    </div>
  );
}
