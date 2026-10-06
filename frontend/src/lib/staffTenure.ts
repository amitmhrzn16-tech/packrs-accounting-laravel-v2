/**
 * Who is still on the books, and who has left.
 *
 * `is_active` and `left_on` answer two different questions and the screens need
 * both. Active is a switch — it stops a login, hides somebody from the staff
 * list, keeps them out of new pickers. A leaving date is a fact about a day:
 * somebody whose last working day was the 20th worked the 20th, and belongs on
 * that day's attendance sheet and on none after it.
 *
 * That distinction is the whole reason the date exists. Deactivating a leaver
 * took them off every sheet at once, including the days they had actually
 * worked and that nobody had marked yet — so the month somebody left in could
 * not be completed once their name was gone.
 */

export interface StaffTenure {
  is_active?: boolean;
  status?: 'active' | 'inactive';
  left_on?: string | null;
}

/**
 * Today where the user is, not where UTC is.
 *
 * `toISOString().slice(0, 10)` is the wrong answer for most of the Kathmandu
 * day: at +05:45 it reads yesterday until a quarter past six in the morning,
 * which would mark somebody as still working the day after they left.
 */
export function localToday(now: Date = new Date()): string {
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');

  return `${now.getFullYear()}-${month}-${day}`;
}

/** The leaving date as a plain Y-m-d, however the API spelled it. */
export function lastWorkingDay(staff: StaffTenure): string | null {
  if (!staff.left_on) return null;

  const day = String(staff.left_on).slice(0, 10);

  return /^\d{4}-\d{2}-\d{2}$/.test(day) ? day : null;
}

/** Whether the person had already left by this date. Their last day is theirs. */
export function hasLeftBy(staff: StaffTenure, date: string = localToday()): boolean {
  const last = lastWorkingDay(staff);

  return last !== null && date > last;
}

/**
 * Whether the switch is on, tolerating either spelling the API has used.
 *
 * A row that says neither is treated as active, which is the safer of the two
 * wrong answers. The alternative — `(is_active ?? status === 'active') !== false`,
 * which the staff list used — reads a row carrying neither field as deactivated,
 * so a payload that stopped including the flag would empty the attendance sheet
 * without a word. Somebody shown who should not be is visible and correctable;
 * a sheet with nobody on it looks like a quiet day.
 */
export function isActive(staff: StaffTenure): boolean {
  if (staff.is_active !== undefined && staff.is_active !== null) {
    return staff.is_active !== false;
  }

  if (staff.status !== undefined) {
    return staff.status === 'active';
  }

  return true;
}

/**
 * Whether this person belongs on the attendance sheet for a given day.
 *
 * Both questions, because either one alone gets it wrong: an inactive person is
 * off every sheet, and an active leaver is off the sheets after their last day
 * and on the ones before it.
 */
export function isOnAttendanceSheet(staff: StaffTenure, date: string = localToday()): boolean {
  return isActive(staff) && !hasLeftBy(staff, date);
}

/**
 * What to say about a leaving date on a list: nothing, or which side of it we
 * are on. A date still to come is a notice period, which is worth showing as
 * itself rather than as a departure that has not happened.
 */
export function tenureLabel(
  staff: StaffTenure,
  today: string = localToday(),
): { state: 'left' | 'leaving'; on: string } | null {
  const last = lastWorkingDay(staff);
  if (last === null) return null;

  return { state: today > last ? 'left' : 'leaving', on: last };
}
