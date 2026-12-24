import { describe, expect, it } from 'vitest';
import { isoDay, readAtText, shiftDay } from '../riderParcels';

describe('rider parcel dates', () => {
  it('steps over a month and a year by the calendar, not by hours', () => {
    expect(shiftDay('2026-12-31', 1)).toBe('2027-01-01');
    expect(shiftDay('2026-03-01', -1)).toBe('2026-02-28');
  });

  it('uses the local day, which in Nepal is ahead of UTC before 5:45 AM', () => {
    expect(isoDay(new Date(2026, 11, 24, 0, 30))).toBe('2026-12-24');
  });

  it('names the day when the DMS was not read today', () => {
    const now = new Date(2026, 11, 24, 17, 0);
    expect(readAtText(new Date(2026, 11, 24, 16, 10).toISOString(), now)).toBe('Read from the DMS at 4:10 PM.');
    expect(readAtText(new Date(2026, 11, 23, 9, 5).toISOString(), now)).toContain('on Dec 23');
    expect(readAtText(null, now)).toContain('has not been read');
  });
});
