import { forwardRef } from 'react';
import { Input } from '@/components/ui/input';
import { codeDigits, isWholeCode } from '@/lib/twoFactor';
import { cn } from '@/lib/utils';

interface Props {
  id: string;
  value: string;
  onChange: (code: string) => void;
  /** Called with the code as its sixth digit lands, so nobody has to press a button before it runs out. */
  onWhole?: (code: string) => void;
  busy?: boolean;
  invalid?: boolean;
  autoFocus?: boolean;
}

/** One field, not six boxes: it can be pasted into, and a phone can fill it in. */
const CodeInput = forwardRef<HTMLInputElement, Props>(
  ({ id, value, onChange, onWhole, busy, invalid, autoFocus }, ref) => (
    <Input
      ref={ref}
      id={id}
      type="text"
      inputMode="numeric"
      autoComplete="one-time-code"
      placeholder="123456"
      value={value}
      onChange={(e) => {
        const code = codeDigits(e.target.value);
        onChange(code);
        if (isWholeCode(code) && code !== value) onWhole?.(code);
      }}
      // Not `disabled`: that would drop the focus, and a refused code is typed again.
      readOnly={busy}
      aria-invalid={invalid || undefined}
      autoFocus={autoFocus}
      className={cn('h-12 text-center text-xl tracking-[0.3em] tabular-nums sm:h-12 sm:text-xl', invalid && 'border-red-500')}
    />
  ),
);
CodeInput.displayName = 'CodeInput';

export default CodeInput;
