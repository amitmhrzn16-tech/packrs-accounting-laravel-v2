import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, XCircle, CalendarDays, Save, Users } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useCompanyFeatures } from '@/hooks/use-company-features';

type Status = 'present' | 'absent' | 'half_day' | 'leave' | 'holiday' | 'weekend';
type HalfPeriod = 'first_half' | 'second_half';

interface Staff {
  id: string;
  name: string;
  position?: string;
  is_active?: boolean;
}

interface AttendanceRow {
  id?: string;
  staff_id: string;
  status: Status;
  half_day_period?: HalfPeriod | null;
  check_in?: string | null;
  check_out?: string | null;
  hours?: number | null;
  notes?: string | null;
  paid_factor?: number;
}

const STATUS_OPTIONS: { value: Status; label: string; tone: string }[] = [
  { value: 'present', label: 'Present', tone: 'bg-emerald-100 text-emerald-800' },
  { value: 'absent', label: 'Absent', tone: 'bg-red-100 text-red-800' },
  { value: 'half_day', label: 'Half day', tone: 'bg-amber-100 text-amber-800' },
  { value: 'leave', label: 'Leave', tone: 'bg-blue-100 text-blue-800' },
  { value: 'holiday', label: 'Holiday', tone: 'bg-purple-100 text-purple-800' },
  { value: 'weekend', label: 'Weekend', tone: 'bg-gray-100 text-gray-700' },
];

function todayStr() {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${d.getFullYear()}-${m}-${day}`;
}

export default function AttendancePage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('attendance', 'edit') || can('attendance', 'add');

  const [date, setDate] = useState<string>(todayStr());
  const [staff, setStaff] = useState<Staff[]>([]);
  const [rowsByStaff, setRowsByStaff] = useState<Record<string, AttendanceRow>>({});
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        const all = await fetchAllPages<Staff>(`/companies/${companyId}/staff`, { per_page: 100 });
        if (cancelled) return;
        const active = all.filter((s) => s.is_active !== false).sort((a, b) => a.name.localeCompare(b.name));
        setStaff(active);
      } catch {
        if (!cancelled) toast.error('Failed to load staff list');
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  useEffect(() => {
    if (!companyId || !date) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await api.get(`/companies/${companyId}/attendance`, {
          params: { from: date, to: date, per_page: 500 },
        });
        if (cancelled) return;
        const list: AttendanceRow[] = res.data?.data ?? [];
        const map: Record<string, AttendanceRow> = {};
        for (const r of list) map[r.staff_id] = r;
        setRowsByStaff(map);
      } catch {
        if (!cancelled) toast.error('Failed to load attendance');
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, date]);

  const counts = useMemo(() => {
    const init = { present: 0, absent: 0, half_day: 0, leave: 0, holiday: 0, weekend: 0, unmarked: 0 };
    for (const s of staff) {
      const row = rowsByStaff[s.id];
      if (!row) {
        init.unmarked++;
      } else {
        init[row.status] = (init[row.status] ?? 0) + 1;
      }
    }
    return init;
  }, [staff, rowsByStaff]);

  function setRow(staffId: string, patch: Partial<AttendanceRow>) {
    setRowsByStaff((prev) => {
      const existing = prev[staffId] ?? { staff_id: staffId, status: 'present' as Status };
      return { ...prev, [staffId]: { ...existing, ...patch } };
    });
  }

  function markAll(status: Status) {
    if (!canEdit) return;
    setRowsByStaff((prev) => {
      const next: Record<string, AttendanceRow> = { ...prev };
      for (const s of staff) {
        next[s.id] = {
          ...(next[s.id] ?? { staff_id: s.id, status }),
          staff_id: s.id,
          status,
          half_day_period: status === 'half_day' ? 'first_half' : null,
        };
      }
      return next;
    });
  }

  async function save() {
    if (!companyId || !canEdit) return;
    const entries = staff
      .map((s) => rowsByStaff[s.id])
      .filter(Boolean)
      .map((r) => ({
        staff_id: r.staff_id,
        status: r.status,
        half_day_period: r.status === 'half_day' ? r.half_day_period ?? 'first_half' : undefined,
        check_in: r.check_in || undefined,
        check_out: r.check_out || undefined,
        hours: r.hours ?? undefined,
        notes: r.notes || undefined,
      }));

    if (entries.length === 0) {
      toast.error('Mark at least one staff before saving.');
      return;
    }

    setSaving(true);
    try {
      await api.post(`/companies/${companyId}/attendance/bulk`, { date, entries });
      toast.success(`Saved attendance for ${entries.length} staff`);
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Failed to save attendance');
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Attendance</h1>
          <p className="text-sm text-gray-500">Mark daily attendance — present, absent, half day, leave or holiday.</p>
        </div>
        <div className="flex items-end gap-2">
          <div>
            <Label htmlFor="att-date" className="text-xs">
              Date
            </Label>
            <Input
              id="att-date"
              type="date"
              value={date}
              onChange={(e) => setDate(e.target.value)}
              className="w-40"
            />
          </div>
          {canEdit && (
            <Button onClick={save} disabled={saving}>
              <Save className="mr-1 h-4 w-4" />
              {saving ? 'Saving...' : 'Save'}
            </Button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-7">
        <SmallStat label="Total" value={staff.length} icon={<Users className="h-4 w-4" />} />
        <SmallStat label="Present" value={counts.present} icon={<CheckCircle2 className="h-4 w-4 text-emerald-600" />} />
        <SmallStat label="Half day" value={counts.half_day} icon={<CalendarDays className="h-4 w-4 text-amber-600" />} />
        <SmallStat label="Leave" value={counts.leave} icon={<CalendarDays className="h-4 w-4 text-blue-600" />} />
        <SmallStat label="Absent" value={counts.absent} icon={<XCircle className="h-4 w-4 text-red-600" />} />
        <SmallStat label="Holiday" value={counts.holiday} icon={<CalendarDays className="h-4 w-4 text-purple-600" />} />
        <SmallStat label="Unmarked" value={counts.unmarked} icon={<CalendarDays className="h-4 w-4 text-gray-500" />} />
      </div>

      {canEdit && (
        <div className="flex flex-wrap gap-2">
          <span className="text-sm text-gray-600">Quick mark:</span>
          {STATUS_OPTIONS.map((o) => (
            <Button key={o.value} size="sm" variant="outline" onClick={() => markAll(o.value)}>
              All {o.label}
            </Button>
          ))}
        </div>
      )}

      <Card className="p-0 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs uppercase text-gray-600">
              <tr>
                <th className="px-3 py-2">Staff</th>
                <th className="px-3 py-2">Position</th>
                <th className="px-3 py-2">Status</th>
                <th className="px-3 py-2">Half day</th>
                <th className="px-3 py-2">In</th>
                <th className="px-3 py-2">Out</th>
                <th className="px-3 py-2">Hours</th>
                <th className="px-3 py-2">Notes</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={8} className="p-6 text-center text-gray-500">
                    Loading...
                  </td>
                </tr>
              ) : staff.length === 0 ? (
                <tr>
                  <td colSpan={8} className="p-6 text-center text-gray-500">
                    No active staff.
                  </td>
                </tr>
              ) : (
                staff.map((s) => {
                  const row = rowsByStaff[s.id];
                  const status = row?.status ?? 'present';
                  const tone = STATUS_OPTIONS.find((o) => o.value === status)?.tone ?? '';
                  return (
                    <tr key={s.id} className="border-t hover:bg-gray-50/40">
                      <td className="px-3 py-2 font-medium">{s.name}</td>
                      <td className="px-3 py-2 capitalize text-gray-500">{s.position ?? '—'}</td>
                      <td className="px-3 py-2">
                        {canEdit ? (
                          <Select
                            value={status}
                            onValueChange={(v) =>
                              setRow(s.id, {
                                status: v as Status,
                                half_day_period: v === 'half_day' ? row?.half_day_period ?? 'first_half' : null,
                              })
                            }
                          >
                            <SelectTrigger className="h-8 w-32">
                              <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                              {STATUS_OPTIONS.map((o) => (
                                <SelectItem key={o.value} value={o.value}>
                                  {o.label}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        ) : (
                          <Badge className={tone}>{STATUS_OPTIONS.find((o) => o.value === status)?.label}</Badge>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        {status === 'half_day' ? (
                          <Select
                            value={row?.half_day_period ?? 'first_half'}
                            onValueChange={(v) => setRow(s.id, { half_day_period: v as HalfPeriod })}
                          >
                            <SelectTrigger className="h-8 w-24">
                              <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                              <SelectItem value="first_half">AM</SelectItem>
                              <SelectItem value="second_half">PM</SelectItem>
                            </SelectContent>
                          </Select>
                        ) : (
                          <span className="text-gray-300">—</span>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          type="time"
                          value={row?.check_in ?? ''}
                          onChange={(e) => setRow(s.id, { check_in: e.target.value })}
                          disabled={!canEdit}
                          className="h-8 w-28"
                        />
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          type="time"
                          value={row?.check_out ?? ''}
                          onChange={(e) => setRow(s.id, { check_out: e.target.value })}
                          disabled={!canEdit}
                          className="h-8 w-28"
                        />
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          type="number"
                          step="0.25"
                          min="0"
                          max="24"
                          value={row?.hours ?? ''}
                          onChange={(e) =>
                            setRow(s.id, { hours: e.target.value === '' ? null : Number(e.target.value) })
                          }
                          disabled={!canEdit}
                          className="h-8 w-20"
                        />
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          value={row?.notes ?? ''}
                          onChange={(e) => setRow(s.id, { notes: e.target.value })}
                          disabled={!canEdit}
                          placeholder=""
                          className="h-8"
                        />
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  );
}

function SmallStat({ label, value, icon }: { label: string; value: number; icon: React.ReactNode }) {
  return (
    <Card className="flex items-center gap-3 p-3">
      <div className="flex h-8 w-8 items-center justify-center rounded-md bg-gray-100">{icon}</div>
      <div>
        <div className="text-xs text-gray-500">{label}</div>
        <div className="text-lg font-semibold tabular-nums">{value}</div>
      </div>
    </Card>
  );
}
