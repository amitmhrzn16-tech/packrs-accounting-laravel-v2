import { useEffect, useRef, useState } from 'react';
import { Lock, ShieldCheck, AlertCircle } from 'lucide-react';
import api from '@/lib/api';
import { Card, CardContent } from '@/components/ui/card';

interface Props {
  onVerified: () => void;
  onSetup?: () => void;
  userName?: string;
  companyName?: string;
}

export function PinLockScreen({ onVerified, onSetup, userName, companyName }: Props) {
  const [pin, setPin] = useState(['', '', '', '']);
  const [error, setError] = useState('');
  const [verifying, setVerifying] = useState(false);
  const [attempts, setAttempts] = useState(0);
  const refs = [
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
  ];

  useEffect(() => {
    refs[0].current?.focus();
  }, []);

  function handleChange(index: number, value: string) {
    if (!/^\d?$/.test(value)) return;
    const next = [...pin];
    next[index] = value;
    setPin(next);
    setError('');

    if (value && index < 3) refs[index + 1].current?.focus();
    if (value && index === 3 && next.every((d) => d !== '')) {
      verify(next.join(''));
    }
  }

  function handleKeyDown(index: number, e: React.KeyboardEvent) {
    if (e.key === 'Backspace' && !pin[index] && index > 0) {
      refs[index - 1].current?.focus();
      const next = [...pin];
      next[index - 1] = '';
      setPin(next);
    }
    if (e.key === 'Enter' && pin.join('').length === 4) {
      verify(pin.join(''));
    }
  }

  function handlePaste(e: React.ClipboardEvent) {
    e.preventDefault();
    const pasted = e.clipboardData.getData('text').replace(/\D/g, '').slice(0, 4);
    if (pasted.length === 4) {
      setPin(pasted.split(''));
      refs[3].current?.focus();
      verify(pasted);
    }
  }

  async function verify(fullPin: string) {
    setVerifying(true);
    setError('');
    try {
      const res = await api.post('/user/pin/verify', { pin: fullPin });
      if (res.data?.verified) {
        onVerified();
      } else {
        setAttempts((a) => a + 1);
        setError('Incorrect PIN. Please try again.');
        setPin(['', '', '', '']);
        refs[0].current?.focus();
      }
    } catch (err: any) {
      setAttempts((a) => a + 1);
      setError(err?.response?.data?.error || 'Incorrect PIN. Please try again.');
      setPin(['', '', '', '']);
      refs[0].current?.focus();
    } finally {
      setVerifying(false);
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/80 backdrop-blur-sm">
      <Card className="w-full max-w-sm mx-4 shadow-2xl">
        <CardContent className="pt-8 pb-6 px-8">
          <div className="text-center mb-6">
            <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-primary/10">
              <Lock className="h-8 w-8 text-primary" />
            </div>
            <h2 className="text-xl font-bold text-gray-900">Enter PIN</h2>
            {companyName && (
              <p className="text-sm text-muted-foreground mt-1">
                to access <span className="font-medium">{companyName}</span>
              </p>
            )}
            {userName && (
              <p className="text-xs text-muted-foreground mt-1">Signed in as {userName}</p>
            )}
          </div>

          <div className="flex justify-center gap-3 mb-6" onPaste={handlePaste}>
            {pin.map((digit, i) => (
              <input
                key={i}
                ref={refs[i]}
                type="password"
                inputMode="numeric"
                maxLength={1}
                value={digit}
                onChange={(e) => handleChange(i, e.target.value)}
                onKeyDown={(e) => handleKeyDown(i, e)}
                className={`w-14 h-14 text-center text-2xl font-bold rounded-xl border-2
                  focus:outline-none focus:ring-2 focus:ring-primary/50 transition-shadow
                  ${error ? 'border-red-400 bg-red-50' : 'border-gray-300 bg-white focus:border-primary'}`}
                disabled={verifying}
                autoComplete="off"
              />
            ))}
          </div>

          {error && (
            <div className="flex items-center justify-center gap-2 text-red-600 text-sm mb-4">
              <AlertCircle className="h-4 w-4" />
              <span>{error}</span>
            </div>
          )}

          {verifying && (
            <div className="flex items-center justify-center gap-2 text-primary text-sm mb-4">
              <ShieldCheck className="h-4 w-4 animate-pulse" />
              <span>Verifying...</span>
            </div>
          )}

          {attempts >= 3 && (
            <p className="text-xs text-center text-orange-600 mb-4">
              Multiple failed attempts. Contact admin to reset your PIN if needed.
            </p>
          )}

          <div className="text-center space-y-2">
            <p className="text-xs text-muted-foreground">Enter your 4-digit security PIN</p>
            {onSetup && (
              <button onClick={onSetup} className="tap-text text-xs text-primary hover:underline">
                Set up PIN
              </button>
            )}
          </div>
        </CardContent>
      </Card>
    </div>
  );
}
