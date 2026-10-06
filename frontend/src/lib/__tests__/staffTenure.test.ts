import { describe, expect, it } from 'vitest';

import {
  hasLeftBy,
  isOnAttendanceSheet,
  lastWorkingDay,
  localToday,
  tenureLabel,
} from '../staffTenure';

const TODAY = '2026-10-06';

describe('lastWorkingDay', () => {
  it('reads a plain date', () => {
    expect(lastWorkingDay({ left_on: '2026-09-20' })).toBe('2026-09-20');
  });

  // Laravel's date cast serializes as an ISO timestamp, so the column arrives
  // as '2026-09-20T00:00:00.000000Z' rather than the date that was typed.
  it('reads the timestamp the API actually sends', () => {
    expect(lastWorkingDay({ left_on: '2026-09-20T00:00:00.000000Z' })).toBe('2026-09-20');
  });

  it('treats nothing as nothing', () => {
    expect(lastWorkingDay({})).toBeNull();
    expect(lastWorkingDay({ left_on: null })).toBeNull();
    expect(lastWorkingDay({ left_on: '' })).toBeNull();
    expect(lastWorkingDay({ left_on: 'not a date' })).toBeNull();
  });
});

describe('hasLeftBy', () => {
  // Their last working day is a day they worked.
  it('keeps somebody on their own last day', () => {
    expect(hasLeftBy({ left_on: '2026-10-06' }, TODAY)).toBe(false);
  });

  it('drops them the day after', () => {
    expect(hasLeftBy({ left_on: '2026-10-05' }, TODAY)).toBe(true);
  });

  it('keeps them for every earlier day', () => {
    expect(hasLeftBy({ left_on: '2026-09-20' }, '2026-09-19')).toBe(false);
    expect(hasLeftBy({ left_on: '2026-09-20' }, '2026-09-20')).toBe(false);
    expect(hasLeftBy({ left_on: '2026-09-20' }, '2026-09-21')).toBe(true);
  });

  it('says nothing about somebody with no leaving date', () => {
    expect(hasLeftBy({}, TODAY)).toBe(false);
  });

  /*
   * A notice period is not a departure.
   *
   * Somebody leaving at the end of the month is on every sheet until then, so a
   * date in the future must not take them off today's.
   */
  it('does not act on a leaving date that has not arrived', () => {
    expect(hasLeftBy({ left_on: '2026-12-31' }, TODAY)).toBe(false);
  });
});

describe('isOnAttendanceSheet', () => {
  it('lists somebody active with no leaving date', () => {
    expect(isOnAttendanceSheet({ is_active: true }, TODAY)).toBe(true);
  });

  it('drops somebody deactivated, leaving date or not', () => {
    expect(isOnAttendanceSheet({ is_active: false }, TODAY)).toBe(false);
    expect(isOnAttendanceSheet({ is_active: false, left_on: '2026-12-31' }, TODAY)).toBe(false);
  });

  it('drops an active leaver after their last day and keeps them before it', () => {
    const leaver = { is_active: true, left_on: '2026-09-20' };
    expect(isOnAttendanceSheet(leaver, '2026-09-20')).toBe(true);
    expect(isOnAttendanceSheet(leaver, '2026-09-21')).toBe(false);
  });

  // Older rows came back with `status` and no `is_active`; a missing flag must
  // not read as deactivated or the sheet empties itself.
  it('tolerates the older status spelling', () => {
    expect(isOnAttendanceSheet({ status: 'active' }, TODAY)).toBe(true);
    expect(isOnAttendanceSheet({ status: 'inactive' }, TODAY)).toBe(false);
    expect(isOnAttendanceSheet({}, TODAY)).toBe(true);
  });
});

describe('tenureLabel', () => {
  it('says nothing without a leaving date', () => {
    expect(tenureLabel({}, TODAY)).toBeNull();
  });

  it('calls a past date left', () => {
    expect(tenureLabel({ left_on: '2026-09-20' }, TODAY)).toEqual({
      state: 'left', on: '2026-09-20',
    });
  });

  it('calls today and the future leaving', () => {
    expect(tenureLabel({ left_on: TODAY }, TODAY)?.state).toBe('leaving');
    expect(tenureLabel({ left_on: '2026-12-31' }, TODAY)?.state).toBe('leaving');
  });
});

describe('localToday', () => {
  /*
   * The user's day, not UTC's.
   *
   * toISOString() would read 2026-10-05 for a Kathmandu morning on the 6th,
   * which is a leaver still on the sheet the day after they left.
   */
  it('reads the local calendar date', () => {
    const morningInKathmandu = new Date(2026, 9, 6, 0, 30);
    expect(localToday(morningInKathmandu)).toBe('2026-10-06');
  });

  it('pads single digits', () => {
    expect(localToday(new Date(2026, 0, 2, 12, 0))).toBe('2026-01-02');
  });
});
