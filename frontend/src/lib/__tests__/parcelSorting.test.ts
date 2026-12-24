import { describe, expect, it } from 'vitest';
import {
  changeLabel, coverLine, coversAfterPick, loads, placeOptions, placesLine, suggestedAreaName, yearLine,
  type AreaYear, type SortedParcel,
} from '../parcelSorting';

const parcel = (over: Partial<SortedParcel>): SortedParcel => ({
  id: '1', tracking: 'T', dms_status: null, vendor_name: null, customer_name: null, customer_phone: null,
  customer_address: null, amount: null, booked_on: null, area: null, staff_id: null, rider: null,
  result: 'home', reason: '', sureness: 1, days_waited: 0, chosen: false, is_open: true,
  call_result: null, call_note: null, ...over,
});

describe('rider areas', () => {
  const rider = { parcels: 425, places: [{ place: 'suryabinayak', parcels: 64 }, { place: 'naya thimi', parcels: 40 }] };

  it('names an area after where the rider goes most', () => {
    expect(suggestedAreaName(rider)).toBe('Suryabinayak, Naya Thimi');
    expect(suggestedAreaName(undefined)).toBe('');
  });

  it('shows the counts behind it', () => {
    expect(placesLine(rider)).toBe('Suryabinayak 64, Naya Thimi 40, from 425 parcels');
    expect(placesLine({ parcels: 0, places: [] })).toBe('');
  });
});

describe('loads', () => {
  it('counts each rider, fullest first, and leaves out parcels nobody has', () => {
    expect(loads([
      parcel({ staff_id: 'a', rider: 'Asha' }),
      parcel({ staff_id: 'b', rider: 'Bina' }),
      parcel({ staff_id: 'b', rider: 'Bina', result: 'cover' }),
      parcel({ result: 'wait' }),
    ])).toEqual([
      { key: 'b', name: 'Bina', total: 2, cover: 1 },
      { key: 'a', name: 'Asha', total: 1, cover: 0 },
    ]);
  });
});

describe('coverLine', () => {
  const day = { date: '2026-12-25', away: [], covers: [{ name: 'Asha', takes: 9 }], waits: 0, verdict: 'ok' as const };

  it('says who covers and what waits', () => {
    expect(coverLine(day)).toBe('Asha takes 9. Nothing waits.');
    expect(coverLine({ ...day, waits: 4, verdict: 'short', away: ['Bina'] }))
      .toBe('Asha takes 9. About 4 parcels wait a day. Also away: Bina.');
    expect(coverLine({ ...day, covers: [], waits: 12, verdict: 'none' }))
      .toBe('Nobody can cover, so about 12 parcels wait a day.');
  });
});

describe('covers chosen by hand', () => {
  it('keeps their order, and moves the rest up when one is cleared', () => {
    expect(coversAfterPick([], 0, 'a')).toEqual(['a']);
    expect(coversAfterPick(['a'], 1, 'b')).toEqual(['a', 'b']);
    expect(coversAfterPick(['a', 'b'], 0, 'c')).toEqual(['c', 'b']);
    expect(coversAfterPick(['a', 'b'], 0, 'auto')).toEqual(['b']);
    expect(coversAfterPick(['a'], 1, 'auto')).toEqual(['a']);
  });
});

describe('a year by area', () => {
  const area = (id: string, name: string, places: AreaYear['places']): AreaYear => ({
    id, name, places, riders: [], parcels: 0, share: null, per_day: null, change: null, average_amount: null,
  });

  it('offers the places nobody has first, then those that would move', () => {
    const year = {
      loose: [{ place: 'Tokha', parcels: 1800 }],
      areas: [area('a', 'Bhaktapur', [{ place: 'Balkot', parcels: 900 }]), area('b', 'Imadol', [{ place: 'Lubhu', parcels: 1200 }]),
        area('c', 'Kapan', [{ place: 'Sukedhara', parcels: 700 }])],
    };
    expect(placeOptions(year, 'c').map((o) => o.label)).toEqual([
      'Tokha (1,800)', 'Lubhu (1,200), now in Imadol', 'Balkot (900), now in Bhaktapur',
    ]);
  });

  it('says how much of the year is in', () => {
    const y = { days: 0, of_days: 365, parcels: 0, counting: false };
    expect(yearLine(y)).toBe('The last year has not been counted yet.');
    expect(yearLine({ ...y, counting: true })).toBe('The first counts come in tonight, after 9 PM.');
    expect(yearLine({ ...y, days: 120, parcels: 39000, counting: true }))
      .toBe('39,000 parcels from 120 of the last 365 days. The rest comes in at night.');
    expect(yearLine({ ...y, days: 365, parcels: 118000 })).toBe('1,18,000 parcels from 365 of the last 365 days.');
  });

  it('shows growth with its sign, and nothing when there is nothing to compare', () => {
    expect([0.123, -0.08, 0, null].map(changeLabel)).toEqual(['+12%', '-8%', '0%', '']);
  });
});
