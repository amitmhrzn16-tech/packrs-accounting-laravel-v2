import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import {
  Plus,
  Pencil,
  Trash2,
  UserCheck,
  Power,
  Users as UsersIcon,
  Banknote,
  HandCoins,
  Search,
  Upload,
  Activity,
  Eye,
  EyeOff,
} from 'lucide-react';
import { StaffActivityDialog } from '@/components/dashboard/StaffActivityDialog';
import { DeliveryAreaPicker } from '@/components/dashboard/DeliveryAreaPicker';
import { ImportDialog } from '@/components/dashboard/ImportDialog';
import { Combobox } from '@/components/ui/combobox';
import AttachmentsInput, { uploadPendingAttachments } from '@/components/AttachmentsInput';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { toast } from 'sonner';
import { WEEKDAYS } from '@/lib/weekdays';
import api from '@/lib/api';
import type { DeliveryArea, RiderPlaces } from '@/lib/parcelSorting';
import { hasLeftBy, isActive, tenureLabel } from '@/lib/staffTenure';
import { formatCurrency, formatDate } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface Staff {
  id: number;
  name: string;
  phone: string;
  email?: string;
  position: string;
  requires_office_checkin?: boolean;
  check_in_time?: string | null;
  check_out_time?: string | null;
  weekly_off_days?: number[] | null;
  designation?: string;
  salary: number;
  join_date?: string;
  left_on?: string | null;
  status?: 'active' | 'inactive';
  is_active?: boolean;
  emergency_contact?: string;
  bank_name?: string;
  bank_account?: string;
  address?: string;
  permanent_address?: string;
  citizenship_no?: string;
  notes?: string;
  last_salary_date?: string | null;
  last_salary_month?: string | null;
  can_login?: boolean;
  last_login_at?: string | null;
  delivery_area_id?: string | null;
  is_relief_rider?: boolean;
}

const emptyForm = {
  name: '',
  phone: '',
  email: '',
  position: 'Rider',
  designation: '',
  salary: '',
  join_date: '',
  left_on: '',
  emergency_contact: '',
  bank_name: '',
  bank_account: '',
  address: '',
  permanent_address: '',
  citizenship_no: '',
  notes: '',
  can_login: false,
  password: '',
  requires_office_checkin: false,
  check_in_time: '',
  check_out_time: '',
  // Null is the company's days off.
  weekly_off_days: null as number[] | null,
  delivery_area_id: '',
  is_relief_rider: false,
};

export default function StaffPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canAdd = can('staff', 'add');
  const canEdit = can('staff', 'edit');
  const canDelete = can('staff', 'delete');
  const [staff, setStaff] = useState<Staff[]>([]);
  const [advancesDue, setAdvancesDue] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [search, setSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState('all');
  const [showInactive, setShowInactive] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [pendingFiles, setPendingFiles] = useState<File[]>([]);
  const [activityStaff, setActivityStaff] = useState<Staff | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const [areas, setAreas] = useState<DeliveryArea[]>([]);
  const [riderPlaces, setRiderPlaces] = useState<Record<string, RiderPlaces>>({});

  useEffect(() => {
    loadStaff();
    loadAreas();
  }, [companyId]);

  // Where each rider really delivers takes a moment to work out, so it comes
  // after the list and only for somebody who can set an area.
  useEffect(() => {
    if (!canEdit) return;
    api.get(`/companies/${companyId}/delivery-areas/suggestions`)
      .then((res) => setRiderPlaces(res.data?.data ?? {}))
      .catch(() => {});
  }, [companyId, canEdit]);

  async function loadAreas() {
    const res = await api.get(`/companies/${companyId}/delivery-areas`).catch(() => null);
    setAreas(res?.data?.data ?? []);
  }

  const areaName = (s: Staff) => s.is_relief_rider ? 'Relief rider' : areas.find((a) => a.id === s.delivery_area_id)?.name;

  async function loadStaff() {
    try {
      setIsLoading(true);
      // Backend paginates at 20/page (max 100). Walk every page so the UI
      // shows the full staff list regardless of how many were imported.
      const all: Staff[] = [];
      let page = 1;
      while (true) {
        const res = await api.get(`/companies/${companyId}/staff`, {
          // Always pull inactive rows too — the "Show Inactive" toggle filters
          // them client-side, and they must be present so a deactivated
          // staff/rider can be reactivated from the list.
          params: { per_page: 100, page, include_inactive: 1 },
        });
        const body = res.data;
        const rows: Staff[] = Array.isArray(body?.data) ? body.data : Array.isArray(body) ? body : [];
        all.push(...rows);
        const lastPage = Number(body?.last_page ?? 1);
        if (!Number.isFinite(lastPage) || page >= lastPage || rows.length === 0) break;
        page += 1;
      }
      const advRes = await api
        .get(`/companies/${companyId}/advance-payments`)
        .catch(() => null);
      setStaff(all);
      if (advRes) {
        const a = advRes.data?.data ?? advRes.data;
        const list: any[] = Array.isArray(a) ? a : [];
        setAdvancesDue(list.reduce((s, x) => s + Number(x.remaining ?? 0), 0));
      }
    } catch {
      toast.error('Failed to load staff');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate() {
    setEditingId(null);
    setForm(emptyForm);
    setPendingFiles([]);
    setModalOpen(true);
  }

  function openEdit(s: Staff) {
    setEditingId(s.id);
    setForm({
      name: s.name,
      phone: s.phone,
      email: s.email || '',
      position: s.position || 'Rider',
      requires_office_checkin: Boolean((s as any).requires_office_checkin),
      check_in_time: ((s as any).check_in_time ?? '').slice(0, 5),
      check_out_time: ((s as any).check_out_time ?? '').slice(0, 5),
      weekly_off_days: s.weekly_off_days ?? null,
      delivery_area_id: s.delivery_area_id ?? '',
      is_relief_rider: !!s.is_relief_rider,
      designation: s.designation || '',
      salary: String(s.salary),
      join_date: s.join_date ? String(s.join_date).split('T')[0] : '',
      left_on: s.left_on ? String(s.left_on).split('T')[0] : '',
      emergency_contact: s.emergency_contact || '',
      bank_name: s.bank_name || '',
      bank_account: s.bank_account || '',
      address: s.address || '',
      permanent_address: s.permanent_address || '',
      citizenship_no: s.citizenship_no || '',
      notes: s.notes || '',
      can_login: !!s.can_login,
      password: '',
    });
    setPendingFiles([]);
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    try {
      setSaving(true);
      const payload: Record<string, unknown> = {
        name: form.name,
        phone: form.phone,
        email: form.email || null,
        position: form.position,
        designation: form.designation || null,
        salary: parseFloat(form.salary) || 0,
        emergency_contact: form.emergency_contact || null,
        bank_name: form.bank_name || null,
        bank_account: form.bank_account || null,
        address: form.address || null,
        permanent_address: form.permanent_address || null,
        citizenship_no: form.citizenship_no || null,
        notes: form.notes || null,
        can_login: form.can_login,
        requires_office_checkin: form.requires_office_checkin,
        check_in_time: form.check_in_time || null,
        check_out_time: form.check_out_time || null,
        weekly_off_days: form.weekly_off_days,
        delivery_area_id: form.position === 'Rider' ? form.delivery_area_id || null : null,
        is_relief_rider: form.position === 'Rider' && form.is_relief_rider,
      };
      if (form.password) payload.password = form.password;
      if (form.join_date) payload.join_date = form.join_date;
      // Always sent, unlike join_date: an empty value has to be able to clear a
      // leaving date, for somebody marked as leaving who then stayed.
      payload.left_on = form.left_on || null;
      let savedId: string | number | undefined = editingId ?? undefined;
      if (editingId) {
        await api.put(`/companies/${companyId}/staff/${editingId}`, payload);
        toast.success('Staff updated');
      } else {
        const res = await api.post(`/companies/${companyId}/staff`, payload);
        savedId = res.data?.id ?? res.data?.data?.id;
        toast.success('Staff created');
      }
      if (savedId && pendingFiles.length > 0) {
        try {
          await uploadPendingAttachments('staff', savedId, pendingFiles);
          toast.success(`${pendingFiles.length} attachment(s) uploaded`);
        } catch {
          toast.error('Failed to upload some attachments');
        }
      }
      setModalOpen(false);
      setPendingFiles([]);
      await Promise.all([loadStaff(), loadAreas()]);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save staff');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this staff member?')) return;
    try {
      await api.delete(`/companies/${companyId}/staff/${id}`);
      toast.success('Staff deleted');
      await loadStaff();
    } catch {
      toast.error('Failed to delete');
    }
  }

  async function handleToggleStatus(s: Staff) {
    const nextActive = !(s.is_active ?? s.status === 'active');
    try {
      await api.put(`/companies/${companyId}/staff/${s.id}`, { is_active: nextActive });
      toast.success(nextActive ? 'Staff activated' : 'Staff deactivated');
      await loadStaff();
    } catch {
      toast.error('Failed to update status');
    }
  }

  const filtered = useMemo(() => {
    return staff.filter((s) => {
      if (!showInactive && !isActive(s)) return false;
      if (roleFilter !== 'all' && (s.position || '').toLowerCase() !== roleFilter.toLowerCase())
        return false;
      if (search) {
        const q = search.toLowerCase();
        if (
          !s.name.toLowerCase().includes(q) &&
          !(s.phone ?? '').toLowerCase().includes(q) &&
          !(s.email ?? '').toLowerCase().includes(q)
        )
          return false;
      }
      return true;
    });
  }, [staff, search, roleFilter, showInactive]);

  /*
   | The headline numbers are about the people who are here.
   |
   | Somebody past their last working day is neither a head to count nor a
   | salary to budget for, and they are not necessarily deactivated either —
   | the row stays active while a final payment is still owed. So the count,
   | the rider count and the payroll total all ask both questions.
   */
  const onTheBooks = staff.filter((s) => isActive(s) && !hasLeftBy(s));

  const totalStaff = onTheBooks.length;
  const riders = onTheBooks.filter(
    (s) => (s.position ?? '').toLowerCase().includes('rider')
  ).length;
  const monthlyPayroll = onTheBooks.reduce((sum, s) => sum + Number(s.salary ?? 0), 0);

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Staff &amp; Riders</h1>
          <p className="text-sm text-muted-foreground">
            Manage your riders, drivers, and office staff
          </p>
        </div>
        <div className="flex gap-2">
          {canAdd && (
            <Button variant="outline" onClick={() => setImportOpen(true)}>
              <Upload className="mr-2 h-4 w-4" /> Import
            </Button>
          )}
          {canAdd && (
            <Button onClick={openCreate}>
              <Plus className="mr-2 h-4 w-4" /> Add Staff
            </Button>
          )}
        </div>
      </div>
      <ImportDialog
        open={importOpen}
        onClose={() => setImportOpen(false)}
        onImported={loadStaff}
        title="Bulk import staff / riders"
        description="Upload an .xlsx, .xls, or .csv file. Headers must match the template."
        uploadPath={`/companies/${companyId}/staff/import`}
        templatePath={`/companies/${companyId}/staff/import/template`}
        templateFileName="staff_import_template.csv"
        expectedColumns={['name', 'phone', 'email', 'position', 'designation', 'salary', 'join_date', 'left_on', 'emergency_contact', 'bank_name', 'bank_account', 'address', 'permanent_address', 'citizenship_no', 'notes']}
      />

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Total Staff" value={String(totalStaff)} icon={<UsersIcon className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Riders" value={String(riders)} icon={<UserCheck className="h-4 w-4 text-emerald-500" />} />
        <StatCard
          title="Monthly Payroll"
          value={formatCurrency(monthlyPayroll)}
          icon={<Banknote className="h-4 w-4 text-indigo-500" />}
        />
        <StatCard
          title="Advances Due"
          value={formatCurrency(advancesDue)}
          icon={<HandCoins className={`h-4 w-4 ${advancesDue > 0 ? 'text-red-500' : 'text-muted-foreground'}`} />}
        />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3">
            <div className="relative md:col-span-2">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Search by name, phone, email..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Combobox
              value={roleFilter}
              onChange={setRoleFilter}
              placeholder="Role..."
              options={[
                { value: 'all', label: 'All Roles' },
                { value: 'Rider', label: 'Rider' },
                { value: 'Driver', label: 'Driver' },
                { value: 'Office', label: 'Office Staff' },
                { value: 'Manager', label: 'Manager' },
                { value: 'Accountant', label: 'Accountant' },
              ]}
            />
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={showInactive}
                onChange={(e) => setShowInactive(e.target.checked)}
                className="h-4 w-4 rounded border-input"
              />
              Show Inactive
            </label>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <UserCheck className="h-4 w-4" /> Staff Directory
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-12 rounded bg-muted animate-pulse" />)}
            </div>
          ) : filtered.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <UserCheck className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">
                {staff.length === 0 ? 'No staff found. Add your first rider or staff member!' : 'No matches'}
              </p>
            </div>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Role</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Phone</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Email</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Salary</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Last Salary</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filtered.map((s) => {
                    const active = isActive(s);
                    return (
                      <tr key={s.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-medium">{s.name}</td>
                        <td className="py-3 px-3 text-muted-foreground">
                          {s.position}
                          {s.designation && <span className="text-xs text-muted-foreground"> · {s.designation}</span>}
                          {areaName(s) && <span className="block text-xs">{areaName(s)}</span>}
                          {/* Who the office rules actually apply to. Without
                              this the only way to tell was to open each record,
                              which is how "it isn't enforcing" stays a mystery. */}
                          {s.requires_office_checkin && (
                            <span className="ml-1 whitespace-nowrap rounded border border-blue-200 bg-blue-50 px-1 py-0.5 text-[10px] text-blue-800">
                              office
                              {s.check_in_time ? ` ${String(s.check_in_time).slice(0, 5)}` : ''}
                              {s.check_out_time ? `–${String(s.check_out_time).slice(0, 5)}` : ''}
                              {s.weekly_off_days ? ` · ${7 - s.weekly_off_days.length} days/week` : ''}
                            </span>
                          )}
                        </td>
                        <td className="py-3 px-3 text-muted-foreground">{s.phone}</td>
                        <td className="py-3 px-3 text-muted-foreground">{s.email ?? '—'}</td>
                        <td className="py-3 px-3 text-right">{formatCurrency(Number(s.salary))}</td>
                        <td className="py-3 px-3 text-muted-foreground">
                          {s.last_salary_date ? (
                            <div className="flex flex-col gap-0.5 text-xs">
                              <span>{s.last_salary_date}</span>
                              {s.last_salary_month && (
                                <span className="text-[11px]">({s.last_salary_month})</span>
                              )}
                            </div>
                          ) : (
                            <span className="text-xs">—</span>
                          )}
                        </td>
                        <td className="py-3 px-3">
                          <div className="flex flex-col items-start gap-1">
                            <Badge variant={active ? 'default' : 'secondary'}>
                              {active ? 'active' : 'inactive'}
                            </Badge>
                            {/* The leaving date, which is what takes somebody
                                off the attendance sheet. Shown here because it
                                is otherwise invisible until you open the row,
                                and "why is this person still on attendance" is
                                answered by its absence. */}
                            {(() => {
                              const tenure = tenureLabel(s);
                              if (!tenure) return null;
                              return (
                                <Badge variant="outline" className="whitespace-nowrap text-xs">
                                  {tenure.state === 'left' ? 'left' : 'leaving'} {formatDate(tenure.on)}
                                </Badge>
                              );
                            })()}
                          </div>
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            <Button
                              size="sm"
                              variant="ghost"
                              onClick={() => setActivityStaff(s)}
                              title="View activity"
                            >
                              <Activity className="h-3.5 w-3.5" />
                            </Button>
                            {canEdit && (
                              <Button size="sm" variant="ghost" onClick={() => handleToggleStatus(s)} title="Toggle status">
                                <Power className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            {canEdit && (
                              <Button size="sm" variant="ghost" onClick={() => openEdit(s)}>
                                <Pencil className="h-3.5 w-3.5" />
                              </Button>
                            )}
                            {canDelete && (
                            <Button
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => handleDelete(s.id)}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {filtered.map((s) => {
                const active = isActive(s);
                return (
                  <div key={s.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{s.name}</p>
                        <p className="text-xs text-muted-foreground">
                          {s.position}
                          {s.designation && <span> · {s.designation}</span>}
                          {areaName(s) && <span> · {areaName(s)}</span>}
                          {s.requires_office_checkin && (
                            <span className="ml-1 whitespace-nowrap rounded border border-blue-200 bg-blue-50 px-1 py-0.5 text-[10px] text-blue-800">
                              office
                            </span>
                          )}
                        </p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums">{formatCurrency(Number(s.salary))}</p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Phone: {s.phone}</span>
                      <span>Email: {s.email ?? '—'}</span>
                      <span>
                        Last Salary:{' '}
                        {s.last_salary_date ? (
                          <>
                            {s.last_salary_date}
                            {s.last_salary_month && <span> ({s.last_salary_month})</span>}
                          </>
                        ) : (
                          '—'
                        )}
                      </span>
                      <Badge variant={active ? 'default' : 'secondary'}>
                        {active ? 'active' : 'inactive'}
                      </Badge>
                      {(() => {
                        const tenure = tenureLabel(s);
                        if (!tenure) return null;
                        return (
                          <Badge variant="outline" className="whitespace-nowrap text-xs">
                            {tenure.state === 'left' ? 'left' : 'leaving'} {formatDate(tenure.on)}
                          </Badge>
                        );
                      })()}
                    </div>
                    <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setActivityStaff(s)}
                        title="View activity"
                      >
                        <Activity className="h-3.5 w-3.5" />
                      </Button>
                      {canEdit && (
                        <Button size="sm" variant="ghost" onClick={() => handleToggleStatus(s)} title="Toggle status">
                          <Power className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      {canEdit && (
                        <Button size="sm" variant="ghost" onClick={() => openEdit(s)}>
                          <Pencil className="h-3.5 w-3.5" />
                        </Button>
                      )}
                      {canDelete && (
                        <Button
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => handleDelete(s.id)}
                        >
                          <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Staff' : 'Add New Staff'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Name</Label>
                <Input
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Role</Label>
                <Select value={form.position} onValueChange={(v) => setForm({ ...form, position: v })}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="Rider">🚴 Rider</SelectItem>
                    <SelectItem value="Driver">🚗 Driver</SelectItem>
                    <SelectItem value="Office">🏢 Office Staff</SelectItem>
                    <SelectItem value="Manager">👔 Manager</SelectItem>
                    <SelectItem value="Accountant">📒 Accountant</SelectItem>
                    <SelectItem value="Other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>

            {form.position === 'Rider' && (
              <DeliveryAreaPicker
                companyId={companyId}
                areas={areas}
                value={form.delivery_area_id}
                suggestion={editingId ? riderPlaces[String(editingId)] : undefined}
                onChange={(id) => setForm((f) => ({ ...f, delivery_area_id: id }))}
                relief={form.is_relief_rider}
                onRelief={(relief) => setForm((f) => ({ ...f, is_relief_rider: relief }))}
                onUpdated={(area) => setAreas((all) => all.map((a) => (a.id === area.id ? area : a)))}
                onCreated={(area) => setAreas((all) => [...all, area])}
              />
            )}

            {/* Shift rules. Riders are exempt by default — they work wherever
                the parcels are — and this is the switch that says so per person
                rather than guessing from the role above. */}
            <div className="rounded-md border p-3 space-y-3">
              <label className="flex items-start gap-2">
                <input
                  type="checkbox"
                  className="mt-0.5"
                  checked={form.requires_office_checkin}
                  onChange={(e) =>
                    setForm({ ...form, requires_office_checkin: e.target.checked })
                  }
                />
                <span className="text-sm">
                  <span className="font-medium">Must check in at the office</span>
                  <span className="block text-xs text-muted-foreground">
                    Check-in is refused away from the office pin, and late arrival, overtime and
                    absence follow the rules in Settings. Leave off for riders.
                  </span>
                </span>
              </label>

              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-2">
                  <Label>Starts at</Label>
                  <Input
                    type="time"
                    value={form.check_in_time}
                    onChange={(e) => setForm({ ...form, check_in_time: e.target.value })}
                  />
                </div>
                <div className="space-y-2">
                  <Label>Finishes at</Label>
                  <Input
                    type="time"
                    value={form.check_out_time}
                    onChange={(e) => setForm({ ...form, check_out_time: e.target.value })}
                  />
                </div>
              </div>
              <div className="space-y-2">
                <Label>Working days</Label>
                <div className="flex flex-wrap gap-1.5">
                  <Button
                    type="button"
                    size="sm"
                    variant={form.weekly_off_days === null ? 'default' : 'outline'}
                    className="h-7 text-xs"
                    onClick={() =>
                      setForm({ ...form, weekly_off_days: form.weekly_off_days === null ? [6] : null })
                    }
                  >
                    Same as company
                  </Button>
                  {form.weekly_off_days !== null &&
                    WEEKDAYS.map((day) => {
                      const off = form.weekly_off_days ?? [];
                      const works = !off.includes(day.iso);
                      return (
                        <Button
                          key={day.iso}
                          type="button"
                          size="sm"
                          variant={works ? 'default' : 'outline'}
                          className="h-7 text-xs"
                          aria-pressed={works}
                          // Somebody has to work at least one day.
                          disabled={works && off.length >= 6}
                          onClick={() =>
                            setForm({
                              ...form,
                              weekly_off_days: works
                                ? [...off, day.iso].sort()
                                : off.filter((d) => d !== day.iso),
                            })
                          }
                        >
                          {day.label}
                        </Button>
                      );
                    })}
                </div>
                <p className="text-xs text-muted-foreground">
                  {form.weekly_off_days === null
                    ? 'Press the button to choose their own days.'
                    : `Works ${7 - form.weekly_off_days.length} days a week. Never absent or late on the other days.`}
                </p>
              </div>
              <p className="text-xs text-muted-foreground">
                Blank hours use the company hours from Settings → Office Check-in. With neither set,
                nobody is ever late. Hours can be filled in before the switch above is turned on —
                they simply do nothing until it is.
              </p>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Phone</Label>
                <Input
                  value={form.phone}
                  onChange={(e) => setForm({ ...form, phone: e.target.value })}
                  placeholder="98XXXXXXXX"
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Email</Label>
                <Input
                  type="email"
                  value={form.email}
                  onChange={(e) => setForm({ ...form, email: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Designation</Label>
                <Input
                  value={form.designation}
                  onChange={(e) => setForm({ ...form, designation: e.target.value })}
                  placeholder="e.g. Senior Rider"
                />
              </div>
              <div className="space-y-2">
                <Label>Monthly Salary</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={form.salary}
                  onChange={(e) => setForm({ ...form, salary: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Join Date</Label>
                <Input
                  type="date"
                  value={form.join_date}
                  onChange={(e) => setForm({ ...form, join_date: e.target.value })}
                />
              </div>
              {/* Their last working day, which is what takes them off the
                  attendance sheet — from the day after, not retroactively, so
                  the month they left in can still be completed. Separate from
                  Can Login and from the active switch on purpose: somebody
                  working out their notice is still here. */}
              <div className="space-y-2">
                <Label>Last Working Day</Label>
                <Input
                  type="date"
                  value={form.left_on}
                  min={form.join_date || undefined}
                  onChange={(e) => setForm({ ...form, left_on: e.target.value })}
                />
                <p className="text-xs text-muted-foreground">
                  {form.left_on
                    ? 'Off the attendance sheet from the next day. Earlier days stay markable.'
                    : 'Set this when someone leaves to drop them from attendance. Leave blank if they are still here.'}
                </p>
              </div>
              <div className="space-y-2">
                <Label>Emergency Contact</Label>
                <Input
                  value={form.emergency_contact}
                  onChange={(e) => setForm({ ...form, emergency_contact: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Bank Name</Label>
                <Input
                  value={form.bank_name}
                  onChange={(e) => setForm({ ...form, bank_name: e.target.value })}
                  placeholder="e.g. Kumari Bank"
                />
              </div>
              <div className="space-y-2">
                <Label>Bank Account</Label>
                <Input
                  value={form.bank_account}
                  onChange={(e) => setForm({ ...form, bank_account: e.target.value })}
                />
              </div>
            </div>
            {/* Current and permanent kept apart, and the citizenship number
                beside them: the employment agreement names all three, twice in
                the case of the citizenship number, and they were being looked
                up on paper every time a contract was drawn up. */}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="space-y-2">
                <Label>Current Address</Label>
                <Input
                  value={form.address}
                  onChange={(e) => setForm({ ...form, address: e.target.value })}
                />
              </div>
              <div className="space-y-2">
                <Label>Permanent Address</Label>
                <Input
                  value={form.permanent_address}
                  onChange={(e) => setForm({ ...form, permanent_address: e.target.value })}
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label>Citizenship No.</Label>
              <Input
                value={form.citizenship_no}
                onChange={(e) => setForm({ ...form, citizenship_no: e.target.value })}
                placeholder="e.g. 27-01-77-00986"
              />
            </div>
            <div className="space-y-2">
              <Label>Notes</Label>
              <Textarea
                value={form.notes}
                onChange={(e) => setForm({ ...form, notes: e.target.value })}
                rows={2}
              />
            </div>
            <div className="rounded-md border p-3 space-y-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                Rider Portal Login
              </div>
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={form.can_login}
                  onChange={(e) => setForm({ ...form, can_login: e.target.checked })}
                  className="h-4 w-4 rounded border-input"
                />
                Allow this person to log in to the rider portal
              </label>
              <div className="space-y-2">
                <Label>{editingId ? 'Reset Password' : 'Password'}</Label>
                <div className="relative">
                  <Input
                    type={showPassword ? 'text' : 'password'}
                    value={form.password}
                    onChange={(e) => setForm({ ...form, password: e.target.value })}
                    placeholder={editingId ? 'Leave blank to keep current password' : 'At least 6 characters'}
                    autoComplete="new-password"
                    className="pr-10"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((v) => !v)}
                    className="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                    tabIndex={-1}
                  >
                    {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
                  </button>
                </div>
                <p className="text-xs text-muted-foreground">
                  Email + this password are used to sign in at <code>/login</code>. Stored hashed —
                  the existing password can't be retrieved; only set a new one here.
                </p>
              </div>
            </div>
            <div className="space-y-2">
              <Label>Attachments</Label>
              <AttachmentsInput
                entityType="staff"
                entityId={editingId ?? null}
                pendingFiles={pendingFiles}
                onPendingChange={setPendingFiles}
              />
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setModalOpen(false)} disabled={saving}>
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Add Staff'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <StaffActivityDialog
        companyId={companyId}
        staff={activityStaff}
        open={activityStaff !== null}
        onOpenChange={(v) => !v && setActivityStaff(null)}
      />
    </div>
  );
}
