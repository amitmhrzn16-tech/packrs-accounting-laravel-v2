import { useMemo } from 'react';
import { useSearchParams } from 'react-router-dom';
import { fiscalYearFor, fiscalYearFromParam, type NepaliFiscalYear } from '@/lib/fiscalYear';

/**
 * The one fiscal year a dashboard is showing.
 *
 * Kept in the address, so going into an entry and back, or sending the link to
 * somebody, keeps the year. The current year leaves the address clean.
 */
export function useFiscalYear(): {
  fiscalYear: NepaliFiscalYear;
  isCurrent: boolean;
  setFiscalYear: (year: number) => void;
} {
  const [params, setParams] = useSearchParams();
  const asked = params.get('fy');
  const fiscalYear = useMemo(() => fiscalYearFromParam(asked), [asked]);

  return {
    fiscalYear,
    isCurrent: fiscalYear.year === fiscalYearFor(),
    setFiscalYear: (year) =>
      setParams(
        (now) => {
          const next = new URLSearchParams(now);
          if (year === fiscalYearFor()) next.delete('fy');
          else next.set('fy', String(year));
          return next;
        },
        { replace: true },
      ),
  };
}
