import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, XCircle, CalendarDays, Save, Users, Lock, MailQuestion } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { isOnAttendanceSheet } from '@/lib/staffTenure';
import { formatMinutes } from '@/lib/minutes';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { LoadingRows } from '@/components/ui/loading-rows';

type Status = 'present' | 'absent' | 'half_day' | 'leave' | 'holiday' | 'weekend';
type HalfPeriod = 'first_half' | 'second_half';

interface Staff {
  id: string;
  name: string;
  position?: string;
  is_active?: boolean;
  // Deliberately no left_on: the picker does not serve it (see the fetch
  // below), so `as_of` is what keeps leavers off the sheet.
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
  late_minutes?: number;
  overtime_minutes?: number;
  overtime_status?: 'pending' | 'approved' | 'rejected' | null;
  overtime_approved_minutes?: number | null;
  distance_km?: number | string | null;
  last_lat?: number | string | null;
  last_lng?: number | string | null;
}

interface RequestDraft {
  staff: Staff;
  attendance_id: string;
  current: AttendanceRow;
  status: Status;
  half_day_period: HalfPeriod;
  check_in: string;
  check_out: string;
  hours: string;
  notes: string;
  reason: string;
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
  const canMark = can('attendance', 'add') || can('attendance', 'edit');
  const canApprove = can('attendance', 'approve');
  // Approvers can edit anything; non-approvers can only fill in unmarked rows.
  const canEdit = canMark;

  const [date, setDate] = useState<string>(todayStr());
  const [staff, setStaff] = useState<Staff[]>([]);
  const [rowsByStaff, setRowsByStaff] = useState<Record<string, AttendanceRow>>({});
  const [savedStaffIds, setSavedStaffIds] = useState<Set<string>>(new Set());
  // Rows somebody changed on this page. Only these are saved: sending the rest
  // would write back times that were read before the latest punch arrived.
  const [touched, setTouched] = useState<Set<string>>(new Set());
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [draft, setDraft] = useState<RequestDraft | null>(null);
  const [submittingDraft, setSubmittingDraft] = useState(false);

  useEffect(() => {
    if (!companyId || !date) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      try {
        /*
         | The sheet asks about a day, so the staff list has to as well.
         |
         | Somebody who left in August is not on September's sheet and is still
         | on August's — their last days were worked and may not be marked yet,
         | and once the name is gone from the sheet nobody can ever go back and
         | mark them.
         |
         | `as_of` is where that is decided, server-side. The picker does not
         | serve the leaving date — it is readable without the Staff module, so
         | it says who, never why — which is why the filter below can only
         | re-check the active flag. The date is the server's answer, not this
         | page's to second-guess.
         */
        const all = await fetchAllPages<Staff>(`/companies/${companyId}/staff/options`, {
          per_page: 100,
          as_of: date,
        });
        if (cancelled) return;
        const onSheet = all
          .filter((s) => isOnAttendanceSheet(s, date))
          .sort((a, b) => a.name.localeCompare(b.name));
        setStaff(onSheet);
      } catch {
        if (!cancelled) toast.error('Failed to load staff list');
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, date]);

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
        const saved = new Set<string>();
        for (const r of list) {
          map[r.staff_id] = r;
          if (r.id) saved.add(r.staff_id);
        }
        setRowsByStaff(map);
        setSavedStaffIds(saved);
        setTouched(new Set());
      } catch {
        if (!cancelled) toast.error('Failed to load attendance');
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, date]);

  function isLockedFor(staffId: string): boolean {
    return !canApprove && savedStaffIds.has(staffId);
  }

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
    setTouched((prev) => new Set(prev).add(staffId));
    setRowsByStaff((prev) => {
      const existing = prev[staffId] ?? { staff_id: staffId, status: 'present' as Status };
      return { ...prev, [staffId]: { ...existing, ...patch } };
    });
  }

  function markAll(status: Status) {
    if (!canEdit) return;
    setTouched(new Set(staff.filter((s) => !isLockedFor(s.id)).map((s) => s.id)));
    setRowsByStaff((prev) => {
      const next: Record<string, AttendanceRow> = { ...prev };
      for (const s of staff) {
        if (isLockedFor(s.id)) continue;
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
      .filter((s) => touched.has(s.id) && !isLockedFor(s.id))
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
      toast.error('Nothing has been changed. Locked rows need a change request.');
      return;
    }

    setSaving(true);
    try {
      const res = await api.post(`/companies/${companyId}/attendance/bulk`, { date, entries });
      toast.success(`Saved attendance for ${entries.length} staff`);
      setTouched(new Set());
      // Re-mark these rows as saved/locked for non-approvers.
      const saved = res.data?.data ?? [];
      setSavedStaffIds((prev) => {
        const next = new Set(prev);
        for (const r of saved) if (r?.staff_id) next.add(r.staff_id);
        return next;
      });
      setRowsByStaff((prev) => {
        const next = { ...prev };
        for (const r of saved) if (r?.staff_id) next[r.staff_id] = r;
        return next;
      });
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Failed to save attendance');
    } finally {
      setSaving(false);
    }
  }

  async function reviewOvertime(row: AttendanceRow, action: 'approve' | 'reject', minutes?: number) {
    try {
      const res = await api.post(`/companies/${companyId}/attendance/${row.id}/overtime`, { action, minutes });
      // Only the overtime: the rest of the row may hold edits not saved yet.
      const { overtime_status, overtime_minutes, overtime_approved_minutes } = res.data;
      setRowsByStaff((prev) => ({
        ...prev,
        [row.staff_id]: {
          ...prev[row.staff_id],
          overtime_status,
          overtime_minutes,
          overtime_approved_minutes,
        },
      }));
      toast.success(action === 'approve' ? 'Overtime approved' : 'Overtime rejected');
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Failed to save the overtime decision');
    }
  }

  function openRequestDialog(s: Staff) {
    const row = rowsByStaff[s.id];
    if (!row?.id) return;
    setDraft({
      staff: s,
      attendance_id: row.id,
      current: row,
      status: row.status,
      half_day_period: row.half_day_period ?? 'first_half',
      check_in: row.check_in ?? '',
      check_out: row.check_out ?? '',
      hours: row.hours == null ? '' : String(row.hours),
      notes: row.notes ?? '',
      reason: '',
    });
  }

  async function submitChangeRequest() {
    if (!companyId || !draft) return;
    const changes: Record<string, unknown> = {};
    if (draft.status !== draft.current.status) changes.status = draft.status;
    if (draft.status === 'half_day' && draft.half_day_period !== (draft.current.half_day_period ?? 'first_half')) {
      changes.half_day_period = draft.half_day_period;
    }
    if ((draft.check_in || '') !== (draft.current.check_in ?? '')) {
      changes.check_in = draft.check_in || null;
    }
    if ((draft.check_out || '') !== (draft.current.check_out ?? '')) {
      changes.check_out = draft.check_out || null;
    }
    const currentHours = draft.current.hours == null ? '' : String(draft.current.hours);
    if (draft.hours !== currentHours) {
      changes.hours = draft.hours === '' ? null : Number(draft.hours);
    }
    if ((draft.notes || '') !== (draft.current.notes ?? '')) {
      changes.notes = draft.notes || null;
    }

    if (Object.keys(changes).length === 0) {
      toast.error('Change at least one field before requesting.');
      return;
    }

    setSubmittingDraft(true);
    try {
      await api.post(`/companies/${companyId}/attendance/change-requests`, {
        attendance_id: draft.attendance_id,
        reason: draft.reason || null,
        requested_changes: changes,
      });
      toast.success('Change request sent to admin');
      setDraft(null);
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Failed to send change request');
    } finally {
      setSubmittingDraft(false);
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
        <div className="overflow-x-auto hidden sm:block">
          <table className="w-full text-sm">
            <thead className="border-b text-left text-xs text-muted-foreground">
              <tr>
                <th className="px-3 py-2">Staff</th>
                <th className="px-3 py-2">Position</th>
                <th className="px-3 py-2">Status</th>
                <th className="px-3 py-2">Half day</th>
                <th className="px-3 py-2">In</th>
                <th className="px-3 py-2">Out</th>
                <th className="px-3 py-2">Hours</th>
                <th className="px-3 py-2">Late</th>
                <th className="px-3 py-2">Overtime</th>
                <th className="px-3 py-2 text-right">Km</th>
                <th className="px-3 py-2">Notes</th>
                <th className="px-3 py-2 text-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={12} className="p-6 text-center text-gray-500">
                    Loading...
                  </td>
                </tr>
              ) : staff.length === 0 ? (
                <tr>
                  <td colSpan={12} className="p-6 text-center text-gray-500">
                    No active staff.
                  </td>
                </tr>
              ) : (
                staff.map((s) => {
                  const row = rowsByStaff[s.id];
                  const status = row?.status ?? 'present';
                  const tone = STATUS_OPTIONS.find((o) => o.value === status)?.tone ?? '';
                  const locked = isLockedFor(s.id);
                  const inputsDisabled = !canEdit || locked;
                  return (
                    <tr key={s.id} className={`border-t hover:bg-gray-50/40 ${locked ? 'bg-amber-50/40' : ''}`}>
                      <td className="px-3 py-2 font-medium">
                        <div className="flex items-center gap-2">
                          {s.name}
                          {locked && <Lock className="h-3 w-3 text-amber-600" aria-label="Locked — saved" />}
                        </div>
                      </td>
                      <td className="px-3 py-2 capitalize text-gray-500">{s.position ?? '—'}</td>
                      <td className="px-3 py-2">
                        {canEdit && !locked ? (
                          <Select
                            value={status}
                            onValueChange={(v) =>
                              setRow(s.id, {
                                status: v as Status,
                                half_day_period: v === 'half_day' ? row?.half_day_period ?? 'first_half' : null,
                              })
                            }
                          >
                            <SelectTrigger className="h-10 sm:h-8 w-32">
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
                          canEdit && !locked ? (
                            <Select
                              value={row?.half_day_period ?? 'first_half'}
                              onValueChange={(v) => setRow(s.id, { half_day_period: v as HalfPeriod })}
                            >
                              <SelectTrigger className="h-10 sm:h-8 w-24">
                                <SelectValue />
                              </SelectTrigger>
                              <SelectContent>
                                <SelectItem value="first_half">AM</SelectItem>
                                <SelectItem value="second_half">PM</SelectItem>
                              </SelectContent>
                            </Select>
                          ) : (
                            <span className="text-xs text-gray-600">
                              {row?.half_day_period === 'second_half' ? 'PM' : 'AM'}
                            </span>
                          )
                        ) : (
                          <span className="text-gray-300">—</span>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          type="time"
                          value={row?.check_in ?? ''}
                          onChange={(e) => setRow(s.id, { check_in: e.target.value })}
                          disabled={inputsDisabled}
                          className="h-8 w-28"
                        />
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          type="time"
                          value={row?.check_out ?? ''}
                          onChange={(e) => setRow(s.id, { check_out: e.target.value })}
                          disabled={inputsDisabled}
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
                          disabled={inputsDisabled}
                          className="h-8 w-20"
                        />
                      </td>
                      <td className="whitespace-nowrap px-3 py-2 text-xs tabular-nums">
                        <LateText minutes={row?.late_minutes} />
                      </td>
                      <td className="px-3 py-2">
                        <OvertimeCell key={`${date}-${row?.overtime_minutes}-${row?.overtime_status}`} row={row} canApprove={canApprove} onReview={reviewOvertime} />
                      </td>
                      <td className="px-3 py-2 text-right text-xs tabular-nums">
                        {row?.distance_km != null && Number(row.distance_km) > 0 ? (
                          <span className="inline-flex items-center gap-1">
                            <span className="font-medium text-emerald-600">
                              {Number(row.distance_km).toFixed(2)}
                            </span>
                            {row.last_lat != null && row.last_lng != null && (
                              <a
                                href={`https://www.google.com/maps?q=${row.last_lat},${row.last_lng}`}
                                target="_blank"
                                rel="noreferrer"
                                className="text-blue-600 underline"
                                title="Last known location"
                              >
                                map
                              </a>
                            )}
                          </span>
                        ) : (
                          <span className="text-gray-300">—</span>
                        )}
                      </td>
                      <td className="px-3 py-2">
                        <Input
                          value={row?.notes ?? ''}
                          onChange={(e) => setRow(s.id, { notes: e.target.value })}
                          disabled={inputsDisabled}
                          placeholder=""
                          className="h-8"
                        />
                      </td>
                      <td className="px-3 py-2 text-right">
                        {locked ? (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => openRequestDialog(s)}
                            title="Request change from admin"
                          >
                            <MailQuestion className="mr-1 h-3.5 w-3.5" />
                            Request change
                          </Button>
                        ) : (
                          <span className="text-xs text-gray-300">—</span>
                        )}
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        <div className="space-y-3 p-3 sm:hidden">
          {loading ? (
            <LoadingRows />
          ) : staff.length === 0 ? (
            <div className="p-6 text-center text-gray-500">No active staff.</div>
          ) : (
            staff.map((s) => {
              const row = rowsByStaff[s.id];
              const status = row?.status ?? 'present';
              const tone = STATUS_OPTIONS.find((o) => o.value === status)?.tone ?? '';
              const locked = isLockedFor(s.id);
              const inputsDisabled = !canEdit || locked;
              return (
                <div
                  key={s.id}
                  className={`rounded-lg border bg-card p-3 ${locked ? 'bg-amber-50/40' : ''}`}
                >
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="flex items-center gap-2 break-words font-medium">
                        {s.name}
                        {locked && <Lock className="h-3 w-3 text-amber-600" aria-label="Locked — saved" />}
                      </p>
                      <p className="text-xs capitalize text-muted-foreground">
                        Position: {s.position ?? '—'}
                      </p>
                    </div>
                    <div className="shrink-0 text-right">
                      {canEdit && !locked ? (
                        <Select
                          value={status}
                          onValueChange={(v) =>
                            setRow(s.id, {
                              status: v as Status,
                              half_day_period: v === 'half_day' ? row?.half_day_period ?? 'first_half' : null,
                            })
                          }
                        >
                          <SelectTrigger className="h-10 sm:h-8 w-32">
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
                    </div>
                  </div>

                  <div className="mt-3 grid grid-cols-2 gap-3">
                    <div>
                      <Label className="text-xs text-muted-foreground">Half day</Label>
                      {status === 'half_day' ? (
                        canEdit && !locked ? (
                          <Select
                            value={row?.half_day_period ?? 'first_half'}
                            onValueChange={(v) => setRow(s.id, { half_day_period: v as HalfPeriod })}
                          >
                            <SelectTrigger className="h-10 sm:h-8 w-full">
                              <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                              <SelectItem value="first_half">AM</SelectItem>
                              <SelectItem value="second_half">PM</SelectItem>
                            </SelectContent>
                          </Select>
                        ) : (
                          <p className="text-sm text-gray-600">
                            {row?.half_day_period === 'second_half' ? 'PM' : 'AM'}
                          </p>
                        )
                      ) : (
                        <p className="text-sm text-gray-300">—</p>
                      )}
                    </div>
                    <div>
                      <Label className="text-xs text-muted-foreground">Hours</Label>
                      <Input
                        type="number"
                        step="0.25"
                        min="0"
                        max="24"
                        value={row?.hours ?? ''}
                        onChange={(e) =>
                          setRow(s.id, { hours: e.target.value === '' ? null : Number(e.target.value) })
                        }
                        disabled={inputsDisabled}
                        className="h-8 w-full"
                      />
                    </div>
                    <div>
                      <Label className="text-xs text-muted-foreground">In</Label>
                      <Input
                        type="time"
                        value={row?.check_in ?? ''}
                        onChange={(e) => setRow(s.id, { check_in: e.target.value })}
                        disabled={inputsDisabled}
                        className="h-8 w-full"
                      />
                    </div>
                    <div>
                      <Label className="text-xs text-muted-foreground">Out</Label>
                      <Input
                        type="time"
                        value={row?.check_out ?? ''}
                        onChange={(e) => setRow(s.id, { check_out: e.target.value })}
                        disabled={inputsDisabled}
                        className="h-8 w-full"
                      />
                    </div>
                  </div>

                  <div className="mt-3 grid grid-cols-2 gap-3">
                    <div>
                      <Label className="text-xs text-muted-foreground">Late</Label>
                      <p className="text-sm"><LateText minutes={row?.late_minutes} /></p>
                    </div>
                    <div>
                      <Label className="text-xs text-muted-foreground">Overtime</Label>
                      <OvertimeCell key={`${date}-${row?.overtime_minutes}-${row?.overtime_status}`} row={row} canApprove={canApprove} onReview={reviewOvertime} />
                    </div>
                  </div>

                  <div className="mt-3">
                    <Label className="text-xs text-muted-foreground">Notes</Label>
                    <Input
                      value={row?.notes ?? ''}
                      onChange={(e) => setRow(s.id, { notes: e.target.value })}
                      disabled={inputsDisabled}
                      placeholder=""
                      className="h-8"
                    />
                  </div>

                  <div className="mt-3 flex items-center justify-end gap-1 border-t pt-2">
                    {locked ? (
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => openRequestDialog(s)}
                        title="Request change from admin"
                      >
                        <MailQuestion className="mr-1 h-3.5 w-3.5" />
                        Request change
                      </Button>
                    ) : (
                      <span className="text-xs text-gray-300">—</span>
                    )}
                  </div>
                </div>
              );
            })
          )}
        </div>
      </Card>

      <Dialog open={draft !== null} onOpenChange={(v) => !v && setDraft(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              Request attendance change{draft ? ` — ${draft.staff.name}` : ''}
            </DialogTitle>
          </DialogHeader>
          {draft && (
            <div className="space-y-4">
              <p className="text-xs text-gray-500">
                Saved attendance is locked. Submit your proposed changes — an admin will review.
              </p>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <Label className="text-xs">Status</Label>
                  <Select
                    value={draft.status}
                    onValueChange={(v) => setDraft({ ...draft, status: v as Status })}
                  >
                    <SelectTrigger className="h-11 sm:h-9">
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
                </div>
                {draft.status === 'half_day' && (
                  <div>
                    <Label className="text-xs">Half day</Label>
                    <Select
                      value={draft.half_day_period}
                      onValueChange={(v) => setDraft({ ...draft, half_day_period: v as HalfPeriod })}
                    >
                      <SelectTrigger className="h-11 sm:h-9">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="first_half">AM</SelectItem>
                        <SelectItem value="second_half">PM</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                )}
                <div>
                  <Label className="text-xs">Check in</Label>
                  <Input
                    type="time"
                    value={draft.check_in}
                    onChange={(e) => setDraft({ ...draft, check_in: e.target.value })}
                  />
                </div>
                <div>
                  <Label className="text-xs">Check out</Label>
                  <Input
                    type="time"
                    value={draft.check_out}
                    onChange={(e) => setDraft({ ...draft, check_out: e.target.value })}
                  />
                </div>
                <div>
                  <Label className="text-xs">Hours</Label>
                  <Input
                    type="number"
                    step="0.25"
                    min="0"
                    max="24"
                    value={draft.hours}
                    onChange={(e) => setDraft({ ...draft, hours: e.target.value })}
                  />
                </div>
                <div>
                  <Label className="text-xs">Notes</Label>
                  <Input
                    value={draft.notes}
                    onChange={(e) => setDraft({ ...draft, notes: e.target.value })}
                  />
                </div>
              </div>

              <div>
                <Label className="text-xs">Reason for change</Label>
                <Textarea
                  rows={3}
                  value={draft.reason}
                  onChange={(e) => setDraft({ ...draft, reason: e.target.value })}
                  placeholder="Explain why this change is needed"
                />
              </div>

              <div className="flex justify-end gap-2">
                <Button variant="outline" onClick={() => setDraft(null)} disabled={submittingDraft}>
                  Cancel
                </Button>
                <Button onClick={submitChangeRequest} disabled={submittingDraft}>
                  {submittingDraft ? 'Sending...' : 'Send to admin'}
                </Button>
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

function LateText({ minutes }: { minutes?: number }) {
  return minutes ? (
    <span className="font-medium text-amber-700">{formatMinutes(minutes)}</span>
  ) : (
    <span className="text-gray-300">—</span>
  );
}

/** A day's overtime, and the decision on it. Fewer minutes may be approved. */
function OvertimeCell({
  row,
  canApprove,
  onReview,
}: {
  row?: AttendanceRow;
  canApprove: boolean;
  onReview: (row: AttendanceRow, action: 'approve' | 'reject', minutes?: number) => Promise<void>;
}) {
  const worked = row?.overtime_minutes ?? 0;
  const [minutes, setMinutes] = useState(String(worked));
  const [busy, setBusy] = useState(false);

  if (!row?.id || !worked) return <span className="text-gray-300">—</span>;

  const review = async (action: 'approve' | 'reject') => {
    setBusy(true);
    await onReview(row, action, action === 'approve' ? Number(minutes) : undefined);
    setBusy(false);
  };
  const valid = Number.isInteger(Number(minutes)) && Number(minutes) >= 1 && Number(minutes) <= worked;

  if (row.overtime_status === 'pending') {
    return (
      <div className="space-y-1">
        <div className="whitespace-nowrap text-xs font-medium">{formatMinutes(worked)} pending</div>
        {canApprove && (
          <div className="flex items-center gap-1">
            <Input
              type="number"
              min="1"
              max={worked}
              value={minutes}
              onChange={(e) => setMinutes(e.target.value)}
              className="h-7 w-16 text-xs"
              aria-label="Overtime minutes to approve"
            />
            <Button size="sm" className="h-10 sm:h-7 px-2 text-xs" disabled={busy || !valid} onClick={() => review('approve')}>
              Approve
            </Button>
            <Button size="sm" variant="outline" className="h-10 sm:h-7 px-2 text-xs" disabled={busy} onClick={() => review('reject')}>
              Reject
            </Button>
          </div>
        )}
      </div>
    );
  }

  return row.overtime_status === 'approved' ? (
    <span className="whitespace-nowrap text-xs font-medium text-emerald-700">
      {formatMinutes(row.overtime_approved_minutes ?? 0)} approved
    </span>
  ) : (
    <span className="whitespace-nowrap text-xs text-gray-500">{formatMinutes(worked)} rejected</span>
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
