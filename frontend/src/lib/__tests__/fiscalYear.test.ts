import { readFileSync } from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import { fiscalYearFor, fiscalYearFromParam, nepaliFiscalYear, salaryMonths } from '../fiscalYear';

const day = (iso: string) => new Date(`${iso}T06:00:00Z`);

describe('Nepali fiscal year', () => {
  it('opens on Shrawan 1 and closes on the last day of Ashad', () => {
    expect(nepaliFiscalYear(2083)).toEqual({ year: 2083, label: '2083/84', start: '2026-07-17', end: '2027-07-16' });
    expect(fiscalYearFor(day('2026-07-16'))).toBe(2082);
    expect(fiscalYearFor(day('2026-07-17'))).toBe(2083);
  });

  it('keeps the same days as the server', () => {
    const php = readFileSync(path.resolve(__dirname, '../../../../app/Support/NepaliFiscalYear.php'), 'utf8');
    const rows = [...php.matchAll(/^\s+(\d{4}) => '(\d{4}-\d{2}-\d{2})',$/gm)];
    expect(rows.length).toBe(18);
    for (const [, year, start] of rows) expect(nepaliFiscalYear(Number(year)).start).toBe(start);
  });

  it("counts a July's salary in the year that has just opened, once", () => {
    expect(salaryMonths(nepaliFiscalYear(2082))).toEqual({ start: '2025-07', end: '2026-06' });
    expect(salaryMonths(nepaliFiscalYear(2083))).toEqual({ start: '2026-07', end: '2027-06' });
  });

  it('opens on the current year unless the address asks for one on offer', () => {
    const now = day('2026-12-26');
    expect(fiscalYearFromParam(null, now).year).toBe(2083);
    expect(fiscalYearFromParam('2082', now).year).toBe(2082);
    expect(fiscalYearFromParam('1999', now).year).toBe(2083);
    expect(fiscalYearFromParam('abc', now).year).toBe(2083);
  });
});
