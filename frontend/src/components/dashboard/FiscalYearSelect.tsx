import { nepaliFiscalYears, fiscalYearFor, nepaliFiscalYear } from '@/lib/fiscalYear';

interface FiscalYearSelectProps {
  /** Current range, so the control can show which year is selected — or none. */
  startDate: string;
  endDate: string;
  onSelect: (start: string, end: string) => void;
  disabled?: boolean;
  /** Always one year, never none: leaves out the empty "Fiscal year…" choice. */
  required?: boolean;
}

/**
 * Pick a Nepali fiscal year, as a date range.
 *
 * Shrawan to Ashad, converted from BS rather than assumed: the Gregorian start
 * moves by a day or two each year, so 2081/82 opened on 16 July and 2082/83 on
 * the 17th.
 *
 * It sets `start_date` / `end_date`, which every transaction endpoint already
 * accepts. Choosing a year is therefore a shortcut to a range the rest of the
 * page already understands, not a second way of expressing one — and the two
 * date inputs keep working for anything that isn't a whole fiscal year.
 */
export function FiscalYearSelect({ startDate, endDate, onSelect, disabled, required }: FiscalYearSelectProps) {
  const years = nepaliFiscalYears();

  // Reflects a range typed by hand that happens to be a fiscal year, so the
  // control never contradicts the dates beside it.
  const selected = years.find((y) => y.start === startDate && y.end === endDate)?.year ?? '';

  return (
    <select
      aria-label="Nepali fiscal year"
      className="h-9 rounded-md border border-input bg-background px-3 text-sm"
      value={selected}
      disabled={disabled}
      onChange={(e) => {
        if (!e.target.value) {
          onSelect('', '');
          return;
        }
        const fy = nepaliFiscalYear(Number(e.target.value));
        onSelect(fy.start, fy.end);
      }}
    >
      {!required && <option value="">Fiscal year…</option>}
      {years.map((y) => (
        <option key={y.year} value={y.year}>
          FY {y.label}
          {y.year === fiscalYearFor() ? ' (current)' : ''}
        </option>
      ))}
    </select>
  );
}
