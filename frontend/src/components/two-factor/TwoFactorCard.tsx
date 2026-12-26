import { useEffect, useState } from 'react';
import { KeyRound, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useAuth } from '@/contexts/AuthContext';
import api from '@/lib/api';
import { refusalWords } from '@/lib/twoFactor';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import BackupCodes from './BackupCodes';
import TwoFactorSetupDialog from './TwoFactorSetupDialog';

interface Status {
  enabled: boolean;
  recovery_codes_left: number;
}

type Asking = 'off' | 'codes' | null;

export default function TwoFactorCard() {
  const { user, updateUser } = useAuth();
  const [status, setStatus] = useState<Status | null>(null);
  const [settingUp, setSettingUp] = useState(false);
  const [asking, setAsking] = useState<Asking>(null);

  function load() {
    api
      .get('/auth/2fa')
      .then(({ data }) => setStatus(data))
      // A card that cannot load stays away, rather than say it is off when it may be on.
      .catch(() => undefined);
  }

  useEffect(load, []);

  if (!user || !status) return null;

  function changed(enabled: boolean) {
    updateUser({ ...user!, two_factor_enabled: enabled });
    load();
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base">
          <KeyRound className="h-4 w-4" /> Two-Step Sign-In
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-3">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0 flex-1 basis-60">
            <p className="text-sm font-medium">{status.enabled ? 'Two-step sign-in is on' : 'Two-step sign-in is off'}</p>
            <p className="mt-1 text-xs text-muted-foreground">
              {status.enabled
                ? 'You type a code from Google Authenticator after your password.'
                : 'Add a code from Google Authenticator after your password, so a stolen password is not enough. The app is free.'}
            </p>
          </div>
          {status.enabled ? (
            <Button variant="outline" onClick={() => setAsking('off')}>Turn off</Button>
          ) : (
            <Button variant="outline" onClick={() => setSettingUp(true)}>Set up</Button>
          )}
        </div>

        {status.enabled && (
          <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-3">
            <p className={`text-sm ${status.recovery_codes_left <= 3 ? 'text-amber-700' : ''}`}>
              {status.recovery_codes_left} of 10 backup codes left
            </p>
            <Button variant="outline" onClick={() => setAsking('codes')}>Make new codes</Button>
          </div>
        )}
      </CardContent>

      <TwoFactorSetupDialog
        open={settingUp}
        onOpenChange={setSettingUp}
        email={user.email}
        onEnabled={() => changed(true)}
      />
      <PasswordDialog
        asking={asking}
        email={user.email}
        onClose={() => setAsking(null)}
        onDone={(what) => changed(what === 'codes')}
      />
    </Card>
  );
}

/** Both turning it off and new backup codes ask for the password, so an unattended screen gives nothing away. */
function PasswordDialog({
  asking,
  email,
  onClose,
  onDone,
}: {
  asking: Asking;
  email: string;
  onClose: () => void;
  onDone: (what: 'off' | 'codes') => void;
}) {
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [codes, setCodes] = useState<string[] | null>(null);

  useEffect(() => {
    setPassword('');
    setError('');
    setCodes(null);
  }, [asking]);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!asking || !password) return;
    setBusy(true);
    setError('');
    try {
      const path = asking === 'off' ? '/auth/2fa/disable' : '/auth/2fa/recovery-codes/regenerate';
      const { data } = await api.post(path, { password });
      onDone(asking);
      if (asking === 'codes') {
        setCodes(data.recovery_codes);
      } else {
        toast.success('Two-step sign-in is off');
        onClose();
      }
    } catch (err) {
      setError(refusalWords(err, 'That did not work. Nothing was changed.'));
    } finally {
      setBusy(false);
    }
  }

  function close() {
    if (codes && !window.confirm('Have you saved your backup codes? They are not shown again.')) return;
    onClose();
  }

  const off = asking === 'off';

  return (
    <Dialog open={asking !== null} onOpenChange={(next) => !next && close()}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle>{off ? 'Turn off two-step sign-in' : codes ? 'Save your new backup codes' : 'Make new backup codes'}</DialogTitle>
          <DialogDescription>
            {off
              ? 'Your password alone will sign you in. Your backup codes stop working.'
              : codes
                ? 'Your old codes no longer work.'
                : 'The codes you have now stop working at once.'}
          </DialogDescription>
        </DialogHeader>

        {codes ? (
          <div className="space-y-5">
            <BackupCodes codes={codes} email={email} />
            <Button type="button" className="w-full" onClick={onClose}>I have saved them</Button>
          </div>
        ) : (
          <form onSubmit={submit} className="space-y-4">
            <div className="space-y-2">
              <Label htmlFor="two-factor-password">Your password</Label>
              <Input
                id="two-factor-password"
                type="password"
                autoComplete="current-password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                disabled={busy}
                aria-invalid={!!error || undefined}
                required
              />
              {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={onClose} disabled={busy}>Cancel</Button>
              <Button type="submit" variant={off ? 'destructive' : 'default'} disabled={busy || !password}>
                {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
                {off ? 'Turn off' : 'Make new codes'}
              </Button>
            </div>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
