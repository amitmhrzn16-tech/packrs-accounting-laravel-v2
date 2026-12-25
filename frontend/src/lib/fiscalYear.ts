import { ADToBS, BSToAD } from 'bikram-sambat-js';

/**
 * Nepali fiscal years, as Gregorian date ranges.
 *
 * The fiscal year runs Shrawan 1 to the last day of Ashad — BS month 04 to BS
 * month 03 of the next year. In Gregorian terms that is roughly mid-July to
 * mid-July, and the exact day moves: 2081/82 opened on 16 July, 2082/83 on the
 * 17th. So the boundaries are converted rather than assumed.
 *
 * Not read from `fiscal_years`: those rows are seeded from
 * `companies.fiscal_year_start_month`, which is 4 — April, the Indian fiscal
 * year. They describe 1 April to 31 March, which is not the year anybody here
 * files against.
 *
 * The filter resolves to `start_date` / `end_date`, which every transaction
 * endpoint already accepts, so this stays a way of choosing a range rather than
 * a second definition of one.
 */
export interface NepaliFiscalYear {
  /** BS start year, e.g. 2082 for 2082/83. */
  year: number;
  /** "2082/83" — how it is written and spoken. */
  label: string;
  /** Gregorian, inclusive. */
  start: string;
  end: string;
}

function dayBefore(iso: string): string {
  const d = new Date(`${iso}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() - 1);
  return d.toISOString().slice(0, 10);
}

/** The BS year a Gregorian date falls in, and its month. */
function bsParts(date: Date): { year: number; month: number } {
  const [year, month] = ADToBS(date.toISOString().slice(0, 10)).split('-').map(Number);
  return { year, month };
}

/**
 * Which fiscal year a Gregorian date belongs to.
 *
 * Shrawan (month 4) starts a new one, so anything from month 4 onward belongs
 * to that BS year's fiscal year; Baisakh to Ashad still belong to the previous.
 */
export function fiscalYearFor(date: Date = new Date()): number {
  const { year, month } = bsParts(date);
  return month >= 4 ? year : year - 1;
}

export function nepaliFiscalYear(year: number): NepaliFiscalYear {
  return {
    year,
    label: `${year}/${String(year + 1).slice(2)}`,
    start: BSToAD(`${year}-04-01`),
    // The day before next Shrawan 1, because Ashad has 31 or 32 days depending
    // on the year and hardcoding either is wrong half the time.
    end: dayBefore(BSToAD(`${year + 1}-04-01`)),
  };
}

/**
 * Recent fiscal years, newest first, starting from the one we are in.
 *
 * Five back covers what anybody filters by in practice; the range is still
 * editable by hand for anything older.
 */
export function nepaliFiscalYears(count = 5, from: Date = new Date()): NepaliFiscalYear[] {
  const current = fiscalYearFor(from);

  return Array.from({ length: count }, (_, i) => nepaliFiscalYear(current - i));
}

/**
 * The salary months of a fiscal year, as the `YYYY-MM` they are stored under.
 *
 * The year opens in the middle of July. That July's salary is paid after it
 * opens, so it belongs to this year, and the next July's to the next one.
 */
export function salaryMonths(fy: NepaliFiscalYear): { start: string; end: string } {
  const [y, m] = fy.end.split('-').map(Number);
  const end = m === 1 ? `${y - 1}-12` : `${y}-${String(m - 1).padStart(2, '0')}`;
  return { start: fy.start.slice(0, 7), end };
}

/**
 * The fiscal year a page's address asks for (`?fy=2082`), or the current one.
 *
 * Anything that is not one of the years on offer reads as the current year, so
 * an old or mistyped link never opens a page of zeros.
 */
export function fiscalYearFromParam(value: string | null, from: Date = new Date()): NepaliFiscalYear {
  const asked = Number(value);
  return nepaliFiscalYears(5, from).find((y) => y.year === asked) ?? nepaliFiscalYear(fiscalYearFor(from));
}
