import { useEffect, useState } from 'react';
import api from '@/lib/api';
import { PinLockScreen } from './PinLockScreen';
import { PinSetupDialog } from './PinSetupDialog';

interface Props {
  children: React.ReactNode;
  companyId: string;
  companyName?: string;
  userName?: string;
}

type Status = 'loading' | 'no_pin' | 'locked' | 'verified';

const KEY_PREFIX = 'pin_verified_';

export function PinGate({ children, companyId, companyName, userName }: Props) {
  const [status, setStatus] = useState<Status>('loading');
  const [showSetup, setShowSetup] = useState(false);

  useEffect(() => {
    check();
  }, [companyId]);

  async function check() {
    const key = KEY_PREFIX + companyId;
    if (sessionStorage.getItem(key) === 'true') {
      setStatus('verified');
      return;
    }
    try {
      const res = await api.get('/user/pin');
      if (res.data?.hasPin) {
        setStatus('locked');
      } else {
        setStatus('no_pin');
      }
    } catch {
      setStatus('verified');
    }
  }

  function handleVerified() {
    sessionStorage.setItem(KEY_PREFIX + companyId, 'true');
    setStatus('verified');
  }

  function handleSetupComplete() {
    setShowSetup(false);
    sessionStorage.setItem(KEY_PREFIX + companyId, 'true');
    setStatus('verified');
  }

  function handleSkipSetup() {
    setStatus('verified');
  }

  if (status === 'loading') {
    return (
      <div className="flex h-screen items-center justify-center bg-background">
        <div className="flex flex-col items-center gap-3">
          <div className="h-8 w-8 animate-spin rounded-full border-4 border-primary border-t-transparent" />
          <p className="text-sm text-muted-foreground">Checking security...</p>
        </div>
      </div>
    );
  }

  if (status === 'locked') {
    return <PinLockScreen onVerified={handleVerified} userName={userName} companyName={companyName} />;
  }

  if (status === 'no_pin') {
    return (
      <>
        <div className="relative">
          {!showSetup && (
            <div className="sticky top-0 z-40 flex items-center justify-between border-b border-amber-200 bg-amber-50 px-4 py-2">
              <p className="text-sm text-amber-800">
                <span className="font-medium">Security:</span> You haven&apos;t set up a PIN yet. Set one to protect company access.
              </p>
              <div className="flex items-center gap-2">
                <button
                  onClick={() => setShowSetup(true)}
                  className="tap-text text-sm font-medium text-amber-900 underline hover:text-amber-700"
                >
                  Set PIN Now
                </button>
                <button
                  onClick={handleSkipSetup}
                  className="text-xs text-amber-600 hover:text-amber-500"
                >
                  Dismiss
                </button>
              </div>
            </div>
          )}
          {children}
        </div>

        {showSetup && (
          <PinSetupDialog
            open={showSetup}
            onOpenChange={setShowSetup}
            onComplete={handleSetupComplete}
          />
        )}
      </>
    );
  }

  return <>{children}</>;
}
