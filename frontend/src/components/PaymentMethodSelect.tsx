import { usePaymentMethods } from '@/hooks/usePaymentMethods';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface Props {
  companyId: string | undefined;
  value: string;
  onChange: (value: string) => void;
  /** When true, prepend an "All methods" option with value `all`. */
  includeAll?: boolean;
  allLabel?: string;
  placeholder?: string;
  disabled?: boolean;
  className?: string;
}

/**
 * Drop-in payment-method picker that pulls the active list from the
 * company's Settings → Payment Methods, replacing hardcoded
 * cash/bank/esewa/fonepay/cheque dropdowns across modules.
 */
export function PaymentMethodSelect({
  companyId,
  value,
  onChange,
  includeAll,
  allLabel = 'All methods',
  placeholder = 'Select method',
  disabled,
  className,
}: Props) {
  const { active, loading } = usePaymentMethods(companyId);

  return (
    <Select value={value} onValueChange={onChange} disabled={disabled}>
      <SelectTrigger className={className}>
        <SelectValue placeholder={loading ? 'Loading...' : placeholder} />
      </SelectTrigger>
      <SelectContent>
        {includeAll && <SelectItem value="all">{allLabel}</SelectItem>}
        {active.map((m) => (
          <SelectItem key={m.key} value={m.key}>
            {m.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );
}
