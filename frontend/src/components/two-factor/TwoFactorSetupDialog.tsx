import { useEffect, useState } from 'react';
import { Copy, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { groupKey, isWholeCode, refusalWords } from '@/lib/twoFactor';
import BackupCodes from './BackupCodes';
import CodeInput from './CodeInput';

interface Setup {
  secret: string;
  otpauth_url: string;
  qr_code_svg: string;
}

interface Props {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  email: string;
  /** It is on from the moment the code is confirmed, before the backup codes are put away. */
  onEnabled: () => void;
}

export default function TwoFactorSetupDialog({ open, onOpenChange, email, onEnabled }: Props) {
  const [setup, setSetup] = useState<Setup | null>(null);
  const [code, setCode] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [backupCodes, setBackupCodes] = useState<string[] | null>(null);

  useEffect(() => {
    if (!open) return;
    let stale = false;
    setSetup(null);
    setCode('');
    setError('');
    setBackupCodes(null);
    api
      .post('/auth/2fa/enable')
      .then(({ data }) => !stale && setSetup(data))
      .catch((err) => !stale && setError(refusalWords(err, 'Could not start. Please close this and try again.')));
    return () => {
      stale = true;
    };
  }, [open]);

  async function confirm(typed: string) {
    if (busy || !isWholeCode(typed)) return;
    setBusy(true);
    setError('');
    try {
      const { data } = await api.post('/auth/2fa/confirm', { code: typed });
      setBackupCodes(data.recovery_codes);
      onEnabled();
    } catch (err: any) {
      setCode('');
      setError(
        err?.response?.status === 422
          ? 'That code did not match. Type the one showing now, and check that your phone sets its time by itself.'
          : refusalWords(err, 'Could not check the code. Please try again.'),
      );
    } finally {
      setBusy(false);
    }
  }

  function change(next: boolean) {
    // A tap beside the window must not throw away codes nobody has saved.
    if (!next && backupCodes && !window.confirm('Have you saved your backup codes? They are not shown again.')) return;
    onOpenChange(next);
  }

  return (
    <Dialog open={open} onOpenChange={change}>
      <DialogContent className="max-h-[92svh] max-w-md overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{backupCodes ? 'Save your backup codes' : 'Set up Google Authenticator'}</DialogTitle>
          <DialogDescription>
            {backupCodes
              ? 'Two-step sign-in is on.'
              : 'You will type a code from your phone each time you sign in, after your password.'}
          </DialogDescription>
        </DialogHeader>

        {backupCodes ? (
          <div className="space-y-5">
            <BackupCodes codes={backupCodes} email={email} />
            <Button type="button" className="w-full" onClick={() => onOpenChange(false)}>
              I have saved them
            </Button>
          </div>
        ) : !setup ? (
          error ? (
            <p role="alert" className="text-sm text-red-700">{error}</p>
          ) : (
            <div className="flex h-64 items-center justify-center">
              <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" aria-label="Loading" />
            </div>
          )
        ) : (
          <form
            className="space-y-5"
            onSubmit={(e) => {
              e.preventDefault();
              void confirm(code);
            }}
          >
            <div className="space-y-3">
              <p className="text-sm">
                <span className="font-medium">1.</span> Open Google Authenticator, tap the plus and scan this.
              </p>
              <img
                src={`data:image/svg+xml;base64,${btoa(setup.qr_code_svg)}`}
                alt="QR code to scan with Google Authenticator"
                className="mx-auto h-48 w-48 rounded-md bg-white"
              />
              {/* Nobody can scan the screen they are holding. */}
              <a
                href={setup.otpauth_url}
                className="tap-text w-full justify-center text-center text-sm font-medium text-primary hover:underline sm:hidden"
              >
                On this phone? Open it in the app
              </a>
              <div className="flex items-center gap-2 border-t pt-3">
                <div className="min-w-0 flex-1">
                  <p className="text-xs text-muted-foreground">Cannot scan? Type this key in the app</p>
                  <p className="break-words font-mono text-sm">{groupKey(setup.secret)}</p>
                </div>
                <Button
                  type="button"
                  variant="ghost"
                  size="icon"
                  aria-label="Copy the key"
                  onClick={() =>
                    navigator.clipboard
                      .writeText(setup.secret)
                      .then(() => toast.success('Key copied'))
                      .catch(() => toast.error('Could not copy. Select the key and copy it by hand.'))
                  }
                >
                  <Copy className="h-4 w-4" />
                </Button>
              </div>
            </div>

            <div className="space-y-2">
              <Label htmlFor="two-factor-setup-code" className="font-normal">
                <span className="font-medium">2.</span> Type the six-digit code it shows.
              </Label>
              <CodeInput
                id="two-factor-setup-code"
                value={code}
                onChange={setCode}
                onWhole={(whole) => void confirm(whole)}
                busy={busy}
                invalid={!!error}
              />
              {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
            </div>

            <Button type="submit" className="w-full" disabled={busy || !isWholeCode(code)}>
              {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}
              Turn on
            </Button>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
