import { useState } from 'react';
import { ArrowRight, Loader2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CodeInput from '@/components/two-factor/CodeInput';
import { isWholeCode, type SecondFactor } from '@/lib/twoFactor';

interface Props {
  busy: boolean;
  error: string;
  onSubmit: (factor: SecondFactor) => Promise<boolean>;
  onBack: () => void;
}

/** After the password: the code on their phone, or a backup code without it. */
export default function LoginCodeStep({ busy, error, onSubmit, onBack }: Props) {
  const [usingBackup, setUsingBackup] = useState(false);
  const [code, setCode] = useState('');
  const [backup, setBackup] = useState('');

  const ready = usingBackup ? backup.trim() !== '' : isWholeCode(code);

  async function send(factor: SecondFactor) {
    // A refused code has run out by the time it is read back, so start clean.
    if (!(await onSubmit(factor)) && 'totp_code' in factor) setCode('');
  }

  return (
    <form
      className="space-y-4"
      noValidate
      onSubmit={(e) => {
        e.preventDefault();
        if (ready && !busy) void send(usingBackup ? { recovery_code: backup.trim() } : { totp_code: code });
      }}
    >
      <div className="space-y-2">
        {usingBackup ? (
          <>
            <Label htmlFor="backup-code">Backup code</Label>
            <Input
              id="backup-code"
              key="backup"
              value={backup}
              onChange={(e) => setBackup(e.target.value)}
              placeholder="xxxxx-xxxxx"
              autoComplete="off"
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              maxLength={32}
              disabled={busy}
              aria-invalid={!!error || undefined}
              autoFocus
              className="h-12 text-center font-mono text-lg sm:h-12 sm:text-lg"
            />
          </>
        ) : (
          <>
            <Label htmlFor="login-code">Six-digit code</Label>
            <CodeInput
              id="login-code"
              value={code}
              onChange={setCode}
              onWhole={(whole) => void send({ totp_code: whole })}
              busy={busy}
              invalid={!!error}
              autoFocus
            />
          </>
        )}
        {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
      </div>

      <Button type="submit" className="h-11 w-full text-base sm:h-10 sm:text-sm" disabled={busy || !ready}>
        {busy ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <ArrowRight className="mr-2 h-4 w-4" />}
        {busy ? 'Signing in...' : 'Sign in'}
      </Button>

      <div className="flex flex-wrap items-center justify-between gap-x-4">
        <button
          type="button"
          className="tap-text text-sm font-medium text-primary hover:underline"
          onClick={() => setUsingBackup(!usingBackup)}
          disabled={busy}
        >
          {usingBackup ? 'Use the code on my phone' : 'Use a backup code'}
        </button>
        <button
          type="button"
          className="tap-text text-sm text-muted-foreground hover:text-foreground hover:underline"
          onClick={onBack}
          disabled={busy}
        >
          Back
        </button>
      </div>
      {usingBackup && (
        <p className="text-xs text-muted-foreground">
          No backup codes either? Ask a super admin to turn off two-step sign-in for you in User Management.
        </p>
      )}
    </form>
  );
}
