/**
 * The Nepali date of a day, for the years this table has.
 *
 * How long each month is follows no rule, so it is looked up. bikram-sambat-js alone is not enough: it repeats or
 * skips a day at the turn of some months (May 1, 2025 came out as Baishakh 17, as April 30 had), and has Kartik,
 * Mangsir and Magh 2083 a day early. Look at each new year once its patro is out.
 */
const YEARS: [number, string, number[]][] = [
  [2080, '2023-04-14', [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30]],
  [2081, '2024-04-13', [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31]],
  [2082, '2025-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
  [2083, '2026-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
  [2084, '2027-04-14', [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30]],
  [2085, '2028-04-13', [31, 32, 31, 32, 30, 31, 30, 30, 29, 30, 30, 30]],
  [2086, '2029-04-14', [30, 32, 31, 32, 31, 30, 30, 30, 29, 30, 30, 30]],
];

/** [year, month, day], or null for a day that the table doesn't reach. */
export function nepaliDate(iso: string): [number, number, number] | null {
  for (const [year, first, months] of YEARS) {
    let left = Math.round((Date.parse(`${iso}T00:00:00Z`) - Date.parse(`${first}T00:00:00Z`)) / 864e5);
    if (left < 0) return null;
    for (let m = 0; m < 12; m++) {
      if (left < months[m]) return [year, m + 1, left + 1];
      left -= months[m];
    }
  }
  return null;
}
