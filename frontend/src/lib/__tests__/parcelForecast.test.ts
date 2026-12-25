import { describe, expect, it } from 'vitest';
import { apart, busiest, dayName, festivalLine, hourName, readingLine, ridersAt, ridersLine, spotLabel, type Forecast, type ForecastDay } from '../parcelForecast';

const day = (over: Partial<ForecastDay>): ForecastDay => ({
  day: '2027-01-03', expected: 700, low: 600, high: 800, to_riders: 480, to_riders_high: 560, on: [], festival: null, change: 0, years: 0,
  needed: 16, needed_high: 19, riders: 20, on_leave: 0, day_off: 0, short: 0, ...over,
});

describe('busy days', () => {
  it('names days and hours the way people say them', () => {
    expect(dayName('2026-12-25')).toBe('Fri 25 Dec');
    expect([0, 9, 12, 13, 23].map(hourName)).toEqual(['12 AM', '9 AM', '12 PM', '1 PM', '11 PM']);
  });

  it('picks the busiest day of a week, not every day of one rush', () => {
    const days = [day({ day: '2027-01-03', expected: 900 }), day({ day: '2027-01-04', expected: 890 }), day({ day: '2027-01-10', expected: 800 }), day({ day: '2027-01-17', expected: 850 })];
    expect(busiest(days, 2).map((d) => d.day)).toEqual(['2027-01-03', '2027-01-17']);
  });

  it('names riders beside a circle, and hides a label that would cover another', () => {
    const who = ['Asha', 'Bina', 'Chandra', 'Dev'].map((name, i) => ({ name, days: 3, usual: i !== 1 }));
    expect(spotLabel({ lat: 27.7, lng: 85.3, riders: 2, who })).toEqual(['Asha', 'Chandra', 'and 1 more']);
    expect(spotLabel({ lat: 27.7, lng: 85.3, riders: 2 })).toEqual([]);
    expect(ridersAt([{ lat: 27.7, lng: 85.3, riders: 2, who }, { lat: 27.6, lng: 85.3, riders: 1, who: [{ name: 'Bina', days: 4, usual: true }] }]))
      .toEqual([{ name: 'Asha', spot: 0 }, { name: 'Bina', spot: 1 }, { name: 'Chandra', spot: 0 }, { name: 'Dev', spot: 0 }]);
    const box = (left: number) => ({ left, right: left + 10, top: 0, bottom: 10 });
    expect(apart([box(0), box(5), box(12)])).toEqual([true, false, true]);
  });

  it('says whether the riders are enough', () => {
    expect(ridersLine(day({ short: 1, riders: 15 }))).toEqual({ text: '1 rider short', tone: 'short' });
    expect(ridersLine(day({ needed_high: 21 })).tone).toBe('tight');
    expect(ridersLine(day({})).text).toBe('Enough');
    expect(ridersLine(day({ riders: null, short: null })).text).toBe('16 needed');
  });

  it('says what a festival does and on how many years that rests', () => {
    expect(festivalLine(day({ festival: 'Holi', change: -0.31, years: 1 }))).toBe('Holi: 31% fewer parcels, from 1 earlier year');
    expect(festivalLine(day({ festival: 'Dashain', change: -1, years: 3 }))).toBe('Dashain: almost nothing booked, from 3 earlier years');
    expect(festivalLine(day({ festival: 'Christmas', change: 0.01, years: 3 }))).toBe('');
  });

  it('says how far the reading has come', () => {
    const f = (enabled: boolean, days_read: number) => readingLine({ enabled, days_read, of_days: 1200 } as Forecast);
    expect(f(false, 0)).toBe('Nothing is read from the DMS yet.');
    expect(f(true, 400)).toContain('so far');
    expect(f(true, 1201)).toBe('1,201 past days read from the DMS.');
  });
});
