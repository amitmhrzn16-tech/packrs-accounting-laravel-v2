import { useEffect, useRef, useState } from 'react';
import { Lock, AlertCircle } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Props {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onComplete?: () => void;
  requireCurrentPin?: boolean;
}

type Step = 'current' | 'new' | 'confirm';

export function PinSetupDialog({ open, onOpenChange, onComplete, requireCurrentPin }: Props) {
  const [step, setStep] = useState<Step>(requireCurrentPin ? 'current' : 'new');
  const [currentPin, setCurrentPin] = useState(['', '', '', '']);
  const [newPin, setNewPin] = useState(['', '', '', '']);
  const [confirmPin, setConfirmPin] = useState(['', '', '', '']);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const makeRefs = () => [
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
    useRef<HTMLInputElement>(null),
  ];
  const currentRefs = makeRefs();
  const newRefs = makeRefs();
  const confirmRefs = makeRefs();

  useEffect(() => {
    if (open) {
      setStep(requireCurrentPin ? 'current' : 'new');
      setCurrentPin(['', '', '', '']);
      setNewPin(['', '', '', '']);
      setConfirmPin(['', '', '', '']);
      setError('');
    }
  }, [open, requireCurrentPin]);

  useEffect(() => {
    if (!open) return;
    const refs = step === 'current' ? currentRefs : step === 'new' ? newRefs : confirmRefs;
    setTimeout(() => refs[0].current?.focus(), 100);
  }, [step, open]);

  function handleDigit(
    pins: string[],
    setPins: (p: string[]) => void,
    refs: React.RefObject<HTMLInputElement | null>[],
    i: number,
    value: string,
    onFull?: (digits: string[]) => void
  ) {
    if (!/^\d?$/.test(value)) return;
    const next = [...pins];
    next[i] = value;
    setPins(next);
    setError('');
    if (value && i < 3) refs[i + 1].current?.focus();
    if (value && i === 3 && next.every((d) => d !== '')) onFull?.(next);
  }

  function handleKey(
    pins: string[],
    setPins: (p: string[]) => void,
    refs: React.RefObject<HTMLInputElement | null>[],
    i: number,
    e: React.KeyboardEvent
  ) {
    if (e.key === 'Backspace' && !pins[i] && i > 0) {
      refs[i - 1].current?.focus();
      const next = [...pins];
      next[i - 1] = '';
      setPins(next);
    }
  }

  function goToNew() {
    if (requireCurrentPin && currentPin.some((d) => d === '')) return;
    setStep('new');
  }

  function goToConfirm() {
    if (newPin.some((d) => d === '')) return;
    setStep('confirm');
  }

  async function submit(confirmedDigits?: string[]) {
    const confirmArr = confirmedDigits || confirmPin;
    const newStr = newPin.join('');
    const confirmStr = confirmArr.join('');
    if (newStr !== confirmStr) {
      setError("PINs don't match. Please try again.");
      setConfirmPin(['', '', '', '']);
      setTimeout(() => confirmRefs[0].current?.focus(), 50);
      return;
    }

    setSaving(true);
    setError('');
    try {
      const payload: Record<string, string> = { pin: newStr };
      if (requireCurrentPin) payload.current_pin = currentPin.join('');
      await api.post('/user/pin/set', payload);
      toast.success('PIN set successfully');
      onOpenChange(false);
      onComplete?.();
    } catch (err: any) {
      const msg = err?.response?.data?.error || 'Failed to set PIN';
      setError(msg);
      if (msg.toLowerCase().includes('current pin')) {
        setStep('current');
        setCurrentPin(['', '', '', '']);
        setTimeout(() => currentRefs[0].current?.focus(), 50);
      }
    } finally {
      setSaving(false);
    }
  }

  function renderInputs(
    pins: string[],
    setPins: (p: string[]) => void,
    refs: React.RefObject<HTMLInputElement | null>[],
    onFull?: (digits: string[]) => void
  ) {
    return (
      <div className="flex justify-center gap-3">
        {pins.map((digit, i) => (
          <input
            key={i}
            ref={refs[i] as React.RefObject<HTMLInputElement>}
            type="password"
            inputMode="numeric"
            maxLength={1}
            value={digit}
            onChange={(e) => handleDigit(pins, setPins, refs, i, e.target.value, onFull)}
            onKeyDown={(e) => handleKey(pins, setPins, refs, i, e)}
            className={`w-14 h-14 text-center text-2xl font-bold rounded-xl border-2
              focus:outline-none focus:ring-2 focus:ring-primary/50 transition-shadow
              ${error ? 'border-red-400 bg-red-50' : 'border-gray-300 bg-white focus:border-primary'}`}
            disabled={saving}
            autoComplete="off"
          />
        ))}
      </div>
    );
  }

  const steps: Step[] = requireCurrentPin ? ['current', 'new', 'confirm'] : ['new', 'confirm'];

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-sm">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <Lock className="h-5 w-5" />
            {requireCurrentPin ? 'Change PIN' : 'Set Up PIN'}
          </DialogTitle>
        </DialogHeader>

        <div className="space-y-6 py-2">
          {step === 'current' && (
            <div className="space-y-4">
              <Label className="block text-center text-sm text-muted-foreground">
                Enter your current PIN
              </Label>
              {renderInputs(currentPin, setCurrentPin, currentRefs, () => goToNew())}
              <Button className="w-full" onClick={goToNew} disabled={currentPin.some((d) => d === '')}>
                Next
              </Button>
            </div>
          )}

          {step === 'new' && (
            <div className="space-y-4">
              <Label className="block text-center text-sm text-muted-foreground">
                Enter a new 4-digit PIN
              </Label>
              {renderInputs(newPin, setNewPin, newRefs, () => goToConfirm())}
              <Button className="w-full" onClick={goToConfirm} disabled={newPin.some((d) => d === '')}>
                Next
              </Button>
            </div>
          )}

          {step === 'confirm' && (
            <div className="space-y-4">
              <Label className="block text-center text-sm text-muted-foreground">Confirm your PIN</Label>
              {renderInputs(confirmPin, setConfirmPin, confirmRefs, submit)}
              {error && (
                <div className="flex items-center justify-center gap-2 text-red-600 text-sm">
                  <AlertCircle className="h-4 w-4" />
                  <span>{error}</span>
                </div>
              )}
              <Button
                className="w-full"
                onClick={() => submit()}
                disabled={confirmPin.some((d) => d === '') || saving}
              >
                {saving ? 'Saving...' : 'Set PIN'}
              </Button>
            </div>
          )}

          <div className="flex justify-center gap-2">
            {steps.map((s) => (
              <div
                key={s}
                className={`h-2 w-8 rounded-full transition-colors ${
                  s === step ? 'bg-primary' : 'bg-gray-200'
                }`}
              />
            ))}
          </div>

          <p className="text-xs text-center text-muted-foreground">
            This PIN will be required when you access a company. Contact an admin to reset if forgotten.
          </p>
        </div>
      </DialogContent>
    </Dialog>
  );
}
