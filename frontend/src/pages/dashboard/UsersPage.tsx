import { useEffect, useMemo, useState } from 'react';
import { Building2, KeyRound, Pencil, Plus, ShieldAlert, Trash2, Users as UsersIcon, X } from 'lucide-react';
import { toast } from 'sonner';
import { useAuth } from '@/contexts/AuthContext';
import api, { fetchAllPages } from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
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
import { LoadingRows } from '@/components/ui/loading-rows';

interface User {
  id: number;
  name: string;
  email: string;
  phone?: string | null;
  role: 'super_admin' | 'company_admin' | 'accountant' | 'viewer';
  created_at: string;
  totp_enabled_at?: string | null;
}

interface UserCompany {
  id: string;
  name: string;
  user_role: string;
}

interface CompanyOption {
  id: string;
  name: string;
}

const roleVariant: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
  super_admin: 'destructive',
  company_admin: 'default',
  accountant: 'secondary',
  viewer: 'outline',
};

const roleDisplayNames: Record<string, string> = {
  super_admin: 'Super Admin',
  company_admin: 'Company Admin',
  accountant: 'Accountant',
  viewer: 'Viewer',
};

const emptyForm = {
  name: '',
  phone: '',
  email: '',
  password: '',
  role: 'accountant' as User['role'],
};

const emptyEditForm = {
  name: '',
  phone: '',
  email: '',
  role: 'accountant' as User['role'],
  password: '',
};

export default function UsersPage() {
  const { user: currentUser } = useAuth();
  const [users, setUsers] = useState<User[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [updatingUserId, setUpdatingUserId] = useState<number | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [editingUser, setEditingUser] = useState<User | null>(null);
  const [editForm, setEditForm] = useState(emptyEditForm);
  const [editSaving, setEditSaving] = useState(false);

  const [assignUser, setAssignUser] = useState<User | null>(null);
  const [assignCompanies, setAssignCompanies] = useState<UserCompany[]>([]);
  const [assignAllCompanies, setAssignAllCompanies] = useState<CompanyOption[]>([]);
  const [assignLoading, setAssignLoading] = useState(false);
  const [assignSaving, setAssignSaving] = useState(false);
  const [assignCompanyId, setAssignCompanyId] = useState<string>('');
  const [assignRole, setAssignRole] = useState<string>('');
  const [assignRoleOptions, setAssignRoleOptions] = useState<string[]>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    loadUsers();
  }, []);

  useEffect(() => {
    setPage(1);
  }, [perPage]);

  const pageRows = useMemo(
    () => users.slice((page - 1) * perPage, page * perPage),
    [users, page, perPage],
  );

  async function loadUsers() {
    try {
      setIsLoading(true);
      setError(null);
      const res = await api.get('/users');
      const payload = res.data?.data ?? res.data;
      setUsers(Array.isArray(payload) ? payload : []);
    } catch {
      setError('Failed to load users. Please try again.');
    } finally {
      setIsLoading(false);
    }
  }

  async function handleCreate(e: React.FormEvent) {
    e.preventDefault();
    if (form.password.length < 6) {
      toast.error('Password must be at least 6 characters');
      return;
    }
    try {
      setSaving(true);
      await api.post('/users', form);
      toast.success('User created');
      setModalOpen(false);
      setForm(emptyForm);
      setPage(1);
      await loadUsers();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to create user');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(userId: number) {
    if (!confirm('Delete this user? This cannot be undone.')) return;
    try {
      await api.delete(`/users/${userId}`);
      toast.success('User deleted');
      await loadUsers();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to delete user');
    }
  }

  async function handleTwoFactorReset(u: User) {
    if (
      !confirm(
        `Turn off two-step sign-in for ${u.name}?\n\nOnly do this once you are sure it is really them asking. They are signed out everywhere, and their password alone signs them in until they set it up again.`,
      )
    ) {
      return;
    }
    try {
      await api.post(`/users/${u.id}/two-factor/reset`);
      toast.success(`Two-step sign-in is off for ${u.name}`);
      await loadUsers();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to turn off two-step sign-in');
    }
  }

  function openEdit(u: User) {
    setEditingUser(u);
    setEditForm({
      name: u.name,
      phone: u.phone ?? '',
      email: u.email,
      role: u.role,
      password: '',
    });
  }

  async function handleEditSave(e: React.FormEvent) {
    e.preventDefault();
    if (!editingUser) return;
    if (editForm.password && editForm.password.length < 6) {
      toast.error('Password must be at least 6 characters');
      return;
    }
    try {
      setEditSaving(true);
      const payload: Record<string, unknown> = {
        name: editForm.name,
        phone: editForm.phone || null,
        email: editForm.email,
        role: editForm.role,
      };
      if (editForm.password) payload.password = editForm.password;
      await api.put(`/users/${editingUser.id}`, payload);
      toast.success(editForm.password ? 'User updated & password reset' : 'User updated');
      setEditingUser(null);
      await loadUsers();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to update user');
    } finally {
      setEditSaving(false);
    }
  }

  async function openAssign(u: User) {
    setAssignUser(u);
    setAssignCompanies([]);
    setAssignAllCompanies([]);
    setAssignCompanyId('');
    setAssignRole('');
    setAssignRoleOptions([]);
    setAssignLoading(true);
    try {
      const [membershipsRes, allCoRows] = await Promise.all([
        api.get(`/users/${u.id}/companies`),
        fetchAllPages<CompanyOption>('/companies'),
      ]);
      const memData = (membershipsRes.data?.data ?? membershipsRes.data ?? []) as UserCompany[];
      setAssignCompanies(Array.isArray(memData) ? memData : []);
      setAssignAllCompanies(allCoRows);
    } catch {
      toast.error('Failed to load companies');
    } finally {
      setAssignLoading(false);
    }
  }

  async function loadRolesForCompany(companyId: string) {
    if (!companyId) {
      setAssignRoleOptions([]);
      setAssignRole('');
      return;
    }
    try {
      const res = await api.get(`/companies/${companyId}/company-users`);
      const roles = (res.data?.available_roles ?? []) as string[];
      setAssignRoleOptions(roles);
      setAssignRole(roles[0] ?? '');
    } catch {
      setAssignRoleOptions([]);
      setAssignRole('');
    }
  }

  async function handleAssignAdd() {
    if (!assignUser || !assignCompanyId || !assignRole) {
      toast.error('Pick a company and role');
      return;
    }
    try {
      setAssignSaving(true);
      await api.post(`/companies/${assignCompanyId}/company-users`, {
        user_id: assignUser.id,
        role: assignRole,
        modules: {},
      });
      toast.success('User added to company');
      await openAssign(assignUser);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add user to company');
    } finally {
      setAssignSaving(false);
    }
  }

  async function handleAssignRemove(companyId: string) {
    if (!assignUser) return;
    if (!confirm('Remove this user from the company?')) return;
    try {
      await api.delete(`/companies/${companyId}/company-users/${assignUser.id}`);
      toast.success('Removed');
      await openAssign(assignUser);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to remove');
    }
  }

  async function handleRoleChange(userId: number, newRole: string) {
    try {
      setUpdatingUserId(userId);
      await api.put(`/users/${userId}`, { role: newRole });
      setUsers((prev) =>
        prev.map((u) => (u.id === userId ? { ...u, role: newRole as User['role'] } : u))
      );
    } catch {
      setError('Failed to update user role.');
    } finally {
      setUpdatingUserId(null);
    }
  }

  if (currentUser?.role !== 'super_admin') {
    return (
      <Card>
        <CardContent className="flex flex-col items-center justify-center py-20 text-center">
          <ShieldAlert className="h-12 w-12 text-red-500 mb-3" />
          <h2 className="text-xl font-bold mb-1">Access Denied</h2>
          <p className="text-sm text-muted-foreground">
            Only super admins can access user management
          </p>
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">User Management</h1>
          <p className="text-sm text-muted-foreground">Manage system users and their roles</p>
        </div>
        <Button onClick={() => setModalOpen(true)}>
          <Plus className="mr-2 h-4 w-4" /> Create User
        </Button>
      </div>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Create New User</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleCreate} className="space-y-4">
            <div className="space-y-2">
              <Label>Name</Label>
              <Input
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Phone</Label>
              <Input
                value={form.phone}
                onChange={(e) => setForm({ ...form, phone: e.target.value })}
                placeholder="Optional"
              />
            </div>
            <div className="space-y-2">
              <Label>Email</Label>
              <Input
                type="email"
                value={form.email}
                onChange={(e) => setForm({ ...form, email: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Role</Label>
              <Select
                value={form.role}
                onValueChange={(v) => setForm({ ...form, role: v as User['role'] })}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="super_admin">Super Admin</SelectItem>
                  <SelectItem value="company_admin">Company Admin</SelectItem>
                  <SelectItem value="accountant">Accountant</SelectItem>
                  <SelectItem value="viewer">Viewer</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Initial Password</Label>
              <Input
                type="password"
                value={form.password}
                onChange={(e) => setForm({ ...form, password: e.target.value })}
                placeholder="At least 6 characters"
                required
              />
              <p className="text-xs text-muted-foreground">
                The user can change this from their Account page after signing in.
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setModalOpen(false)}
                disabled={saving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Creating...' : 'Create User'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={editingUser !== null} onOpenChange={(v) => !v && setEditingUser(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit User</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleEditSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Name</Label>
              <Input
                value={editForm.name}
                onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Phone</Label>
              <Input
                value={editForm.phone}
                onChange={(e) => setEditForm({ ...editForm, phone: e.target.value })}
                placeholder="Optional"
              />
            </div>
            <div className="space-y-2">
              <Label>Email</Label>
              <Input
                type="email"
                value={editForm.email}
                onChange={(e) => setEditForm({ ...editForm, email: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Role</Label>
              <Select
                value={editForm.role}
                onValueChange={(v) =>
                  setEditForm({ ...editForm, role: v as User['role'] })
                }
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="super_admin">Super Admin</SelectItem>
                  <SelectItem value="company_admin">Company Admin</SelectItem>
                  <SelectItem value="accountant">Accountant</SelectItem>
                  <SelectItem value="viewer">Viewer</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Reset Password</Label>
              <Input
                type="password"
                value={editForm.password}
                onChange={(e) => setEditForm({ ...editForm, password: e.target.value })}
                placeholder="Leave blank to keep current password"
              />
              <p className="text-xs text-muted-foreground">
                Enter a new password (≥6 chars) only if you want to reset it.
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setEditingUser(null)}
                disabled={editSaving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={editSaving}>
                {editSaving ? 'Saving...' : 'Save Changes'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={assignUser !== null} onOpenChange={(v) => !v && setAssignUser(null)}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle>Companies — {assignUser?.name}</DialogTitle>
          </DialogHeader>
          {assignLoading ? (
            <LoadingRows />
          ) : (
            <div className="space-y-6">
              <div>
                <div className="text-sm font-semibold mb-2">Current memberships</div>
                {assignCompanies.length === 0 ? (
                  <div className="text-sm text-muted-foreground">Not a member of any company.</div>
                ) : (
                  <div className="space-y-2">
                    {assignCompanies.map((c) => (
                      <div
                        key={c.id}
                        className="flex items-center justify-between rounded-md border px-3 py-2 text-sm"
                      >
                        <div>
                          <div className="font-medium">{c.name}</div>
                          <div className="text-xs text-muted-foreground">
                            Role: <Badge variant="secondary">{c.user_role}</Badge>
                          </div>
                        </div>
                        <Button aria-label="Remove from this company"
                          size="sm"
                          variant="ghost"
                          className="text-red-600 hover:text-red-700"
                          onClick={() => handleAssignRemove(c.id)}
                        >
                          <X className="h-4 w-4" />
                        </Button>
                      </div>
                    ))}
                  </div>
                )}
              </div>

              <div className="border-t pt-4 space-y-3">
                <div className="text-sm font-semibold">Add to a company</div>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                  <div className="space-y-2">
                    <Label>Company</Label>
                    <Select
                      value={assignCompanyId}
                      onValueChange={(v) => {
                        setAssignCompanyId(v);
                        loadRolesForCompany(v);
                      }}
                    >
                      <SelectTrigger>
                        <SelectValue placeholder="Select company…" />
                      </SelectTrigger>
                      <SelectContent>
                        {assignAllCompanies
                          .filter((c) => !assignCompanies.some((m) => m.id === c.id))
                          .map((c) => (
                            <SelectItem key={c.id} value={c.id}>
                              {c.name}
                            </SelectItem>
                          ))}
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="space-y-2">
                    <Label>Role</Label>
                    <Select
                      value={assignRole}
                      onValueChange={setAssignRole}
                      disabled={!assignCompanyId || assignRoleOptions.length === 0}
                    >
                      <SelectTrigger>
                        <SelectValue placeholder="Select role…" />
                      </SelectTrigger>
                      <SelectContent>
                        {assignRoleOptions.map((r) => (
                          <SelectItem key={r} value={r}>
                            {r}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>
                <p className="text-xs text-muted-foreground">
                  Module-level permissions can be fine-tuned from the company's Settings → Users page.
                </p>
                <div className="flex justify-end">
                  <Button
                    onClick={handleAssignAdd}
                    disabled={assignSaving || !assignCompanyId || !assignRole}
                  >
                    {assignSaving ? 'Adding…' : 'Add to Company'}
                  </Button>
                </div>
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>

      {error && (
        <div className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <UsersIcon className="h-4 w-4" /> All Users
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : users.length === 0 ? (
            <div className="flex flex-col items-center py-10 text-center">
              <UsersIcon className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">No users found</p>
            </div>
          ) : (
            <>
            <div className="overflow-x-auto hidden sm:block">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Email</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Role</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Created</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Change Role</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {pageRows.map((u) => (
                    <tr key={u.id} className="border-b last:border-0 hover:bg-muted/40">
                      <td className="py-3 px-3 font-medium">{u.name}</td>
                      <td className="py-3 px-3 text-muted-foreground">{u.email}</td>
                      <td className="py-3 px-3">
                        <Badge variant={roleVariant[u.role]}>{roleDisplayNames[u.role]}</Badge>
                      </td>
                      <td className="py-3 px-3 text-muted-foreground">{formatDate(u.created_at)}</td>
                      <td className="py-3 px-3">
                        <Select
                          value={u.role}
                          onValueChange={(value) => handleRoleChange(u.id, value)}
                          disabled={updatingUserId === u.id}
                        >
                          <SelectTrigger className="w-40">
                            <SelectValue />
                          </SelectTrigger>
                          <SelectContent>
                            <SelectItem value="super_admin">Super Admin</SelectItem>
                            <SelectItem value="company_admin">Company Admin</SelectItem>
                            <SelectItem value="accountant">Accountant</SelectItem>
                            <SelectItem value="viewer">Viewer</SelectItem>
                          </SelectContent>
                        </Select>
                      </td>
                      <td className="py-3 px-3 text-right">
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openAssign(u)}
                          title="Manage companies"
                        >
                          <Building2 className="h-3.5 w-3.5" />
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => openEdit(u)}
                          title="Edit user"
                        >
                          <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        {u.totp_enabled_at && u.id !== (currentUser as any)?.id && (
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => handleTwoFactorReset(u)}
                            title="Lost their phone: turn off two-step sign-in"
                            aria-label={`Turn off two-step sign-in for ${u.name}`}
                          >
                            <KeyRound className="h-3.5 w-3.5" />
                          </Button>
                        )}
                        {u.id !== (currentUser as any)?.id && (
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => handleDelete(u.id)}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="space-y-3 sm:hidden">
              {pageRows.map((u) => (
                <div key={u.id} className="rounded-lg border bg-card p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="break-words font-medium">{u.name}</p>
                      <p className="break-words text-xs text-muted-foreground">{u.email}</p>
                    </div>
                    <Badge variant={roleVariant[u.role]} className="shrink-0">
                      {roleDisplayNames[u.role]}
                    </Badge>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                    <span>Created: {formatDate(u.created_at)}</span>
                  </div>
                  <div className="mt-2 space-y-2">
                    <Label className="text-xs text-muted-foreground">Change Role</Label>
                    <Select
                      value={u.role}
                      onValueChange={(value) => handleRoleChange(u.id, value)}
                      disabled={updatingUserId === u.id}
                    >
                      <SelectTrigger className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="super_admin">Super Admin</SelectItem>
                        <SelectItem value="company_admin">Company Admin</SelectItem>
                        <SelectItem value="accountant">Accountant</SelectItem>
                        <SelectItem value="viewer">Viewer</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                  <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => openAssign(u)}
                      title="Manage companies"
                    >
                      <Building2 className="h-3.5 w-3.5" />
                    </Button>
                    <Button
                      size="sm"
                      variant="ghost"
                      onClick={() => openEdit(u)}
                      title="Edit user"
                    >
                      <Pencil className="h-3.5 w-3.5" />
                    </Button>
                    {u.totp_enabled_at && u.id !== (currentUser as any)?.id && (
                      <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => handleTwoFactorReset(u)}
                        title="Lost their phone: turn off two-step sign-in"
                        aria-label={`Turn off two-step sign-in for ${u.name}`}
                      >
                        <KeyRound className="h-3.5 w-3.5" />
                      </Button>
                    )}
                    {u.id !== (currentUser as any)?.id && (
                      <Button aria-label="Delete"
                        size="sm"
                        variant="ghost"
                        className="text-red-600 hover:text-red-700"
                        onClick={() => handleDelete(u.id)}
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    )}
                  </div>
                </div>
              ))}
            </div>

            <Pagination
              page={page}
              perPage={perPage}
              total={users.length}
              onPageChange={setPage}
              onPerPageChange={setPerPage}
            />
            </>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
