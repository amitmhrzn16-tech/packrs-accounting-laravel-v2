import { useEffect, useState } from 'react';
import { Lock, AlertCircle, CheckCircle2, ShieldCheck } from 'lucide-react';
import { useAuth } from '@/contexts/AuthContext';
import api from '@/lib/api';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import { PinSetupDialog } from '@/components/pin/PinSetupDialog';
import PhoneBalanceLink from '@/components/dashboard/PhoneBalanceLink';
import TwoFactorCard from '@/components/two-factor/TwoFactorCard';

const roleBadgeVariant: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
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

export default function AccountPage() {
  const { user } = useAuth();
  const [passwordError, setPasswordError] = useState<string | null>(null);
  const [passwordSuccess, setPasswordSuccess] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [hasPin, setHasPin] = useState(false);
  const [pinDialogOpen, setPinDialogOpen] = useState(false);

  useEffect(() => {
    api
      .get('/user/pin')
      .then((res) => setHasPin(!!res.data?.hasPin))
      .catch(() => setHasPin(false));
  }, []);

  const [form, setForm] = useState({
    current_password: '',
    new_password: '',
    new_password_confirmation: '',
  });

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setPasswordError(null);
    setPasswordSuccess(false);

    if (!form.current_password) {
      setPasswordError('Current password is required');
      return;
    }
    if (form.new_password.length < 6) {
      setPasswordError('New password must be at least 6 characters');
      return;
    }
    if (form.new_password !== form.new_password_confirmation) {
      setPasswordError('Passwords do not match');
      return;
    }

    try {
      setIsLoading(true);
      await api.post('/auth/change-password', form);
      setPasswordSuccess(true);
      setForm({ current_password: '', new_password: '', new_password_confirmation: '' });
      setTimeout(() => setPasswordSuccess(false), 3000);
    } catch (err: any) {
      setPasswordError(err?.response?.data?.message || 'Failed to change password');
    } finally {
      setIsLoading(false);
    }
  }

  const role = user?.role || 'viewer';

  return (
    <div className="max-w-3xl space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Account Settings</h1>
        <p className="text-sm text-muted-foreground">Manage your profile and security settings</p>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Profile Information</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="flex items-center gap-4">
            <div className="flex h-16 w-16 items-center justify-center rounded-full bg-primary text-xl font-bold text-primary-foreground">
              {(user?.name ?? 'U').charAt(0).toUpperCase()}
            </div>
            <div className="flex-1 space-y-1">
              <p className="text-lg font-semibold">{user?.name}</p>
              <p className="text-sm text-muted-foreground">{user?.email}</p>
              <Badge variant={roleBadgeVariant[role] || 'outline'}>
                {roleDisplayNames[role]}
              </Badge>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <ShieldCheck className="h-4 w-4" /> PIN Lock
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-3">
          <div className="flex items-start justify-between">
            <div>
              <p className="text-sm font-medium">
                {hasPin ? 'PIN is active' : 'No PIN set'}
              </p>
              <p className="mt-1 text-xs text-muted-foreground">
                {hasPin
                  ? 'Your 4-digit PIN is required when accessing companies.'
                  : 'Set a 4-digit PIN to protect company access.'}
              </p>
            </div>
            <Button variant="outline" onClick={() => setPinDialogOpen(true)}>
              {hasPin ? 'Change PIN' : 'Set PIN'}
            </Button>
          </div>
          <p className="text-xs text-muted-foreground">
            If you forget your PIN, contact an admin to reset it.
          </p>
        </CardContent>
      </Card>

      <PinSetupDialog
        open={pinDialogOpen}
        onOpenChange={setPinDialogOpen}
        requireCurrentPin={hasPin}
        onComplete={() => setHasPin(true)}
      />

      <TwoFactorCard />

      {role === 'super_admin' && <PhoneBalanceLink />}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Lock className="h-4 w-4" /> Change Password
          </CardTitle>
        </CardHeader>
        <CardContent>
          {passwordError && (
            <div className="mb-4 flex items-start gap-2 rounded-md border border-red-200 bg-red-50 p-3">
              <AlertCircle className="h-4 w-4 text-red-600 mt-0.5 shrink-0" />
              <span className="text-sm text-red-700">{passwordError}</span>
            </div>
          )}
          {passwordSuccess && (
            <div className="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 p-3">
              <CheckCircle2 className="h-4 w-4 text-emerald-600 mt-0.5 shrink-0" />
              <span className="text-sm text-emerald-700">Password changed successfully</span>
            </div>
          )}

          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="space-y-2">
              <Label htmlFor="current_password">Current Password</Label>
              <Input
                id="current_password"
                type="password"
                value={form.current_password}
                onChange={(e) => setForm({ ...form, current_password: e.target.value })}
                disabled={isLoading}
                required
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="new_password">New Password</Label>
              <Input
                id="new_password"
                type="password"
                value={form.new_password}
                onChange={(e) => setForm({ ...form, new_password: e.target.value })}
                disabled={isLoading}
                placeholder="At least 6 characters"
                required
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="new_password_confirmation">Confirm New Password</Label>
              <Input
                id="new_password_confirmation"
                type="password"
                value={form.new_password_confirmation}
                onChange={(e) => setForm({ ...form, new_password_confirmation: e.target.value })}
                disabled={isLoading}
                required
              />
            </div>
            <Button type="submit" disabled={isLoading} className={cn(isLoading && 'opacity-70')}>
              <Lock className="mr-2 h-4 w-4" />
              {isLoading ? 'Changing...' : 'Change Password'}
            </Button>
          </form>
        </CardContent>
      </Card>
    </div>
  );
}
