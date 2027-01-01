import { describe, expect, it } from 'vitest';
import { formatDateBS } from './utils';
import { nepaliDate } from './nepaliDate';

describe('Nepali dates', () => {
  it('has 2083 as the patro has it', () => {
    // The festival list of the server (config/nepali_festivals.php) and Hamro Patro.
    expect(formatDateBS('2026-10-18')).toBe('Kartik 1, 2083');
    expect(formatDateBS('2026-10-21')).toBe('Kartik 4, 2083');
    expect(formatDateBS('2026-11-16')).toBe('Kartik 30, 2083');
    expect(formatDateBS('2026-12-30')).toBe('Poush 15, 2083');
    expect(formatDateBS('2027-01-15')).toBe('Magh 1, 2083');
    expect(formatDateBS('2027-04-14')).toBe('Baishakh 1, 2084');
  });
  it('has the last two years right, and no day twice or missing', () => {
    expect(formatDateBS('2025-05-01')).toBe('Baishakh 18, 2082');
    expect(formatDateBS('2025-10-02')).toBe('Ashwin 16, 2082');
    expect(formatDateBS('2026-02-12')).toBe('Magh 29, 2082');
    let before = nepaliDate('2023-04-14')!;
    for (let t = Date.parse('2023-04-15'); t < Date.parse('2030-04-14'); t += 864e5) {
      const day = nepaliDate(new Date(t).toISOString().slice(0, 10))!;
      if (day[2] === 1) expect(before[2]).toBeGreaterThanOrEqual(29);
      else expect(day).toEqual([before[0], before[1], before[2] + 1]);
      before = day;
    }
  });
  it('leaves other years to the package', () => {
    expect(nepaliDate('2023-04-13')).toBeNull();
    expect(nepaliDate('2030-04-14')).toBeNull();
    expect(formatDateBS('2020-07-16')).toBe('Shrawan 1, 2077');
  });
});
