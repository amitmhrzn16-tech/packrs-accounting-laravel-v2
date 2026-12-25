/** What GET /companies/{id}/hr/analytics answers, and how the page words it. */

export interface AttendanceSum {
  present: number;
  half_day: number;
  leave: number;
  absent: number;
  /** Days worked out of days they were due, as a percentage. Null when nothing was marked. */
  rate: number | null;
  late: number;
  overtime_hours: number;
}

export interface Named {
  name: string;
  count: number;
}

export interface HiringSummary {
  months: { month: string; applied: number; hired: number }[];
  stages: { label: string; count: number }[];
  roles: { name: string; applied: number; hired: number }[];
  sources: { name: string; applied: number; hired: number }[];
  average_days_to_hire: number | null;
  joining: Record<string, number>;
}

export interface HrAnalytics {
  as_of: string;
  from: string;
  months: string[];
  people: {
    active: number;
    riders: number;
    by_month: { month: string; headcount: number; joined: number; left: number }[];
    positions: Named[];
    time_here: Named[];
  };
  attendance: {
    total: AttendanceSum;
    by_month: ({ month: string } & AttendanceSum)[];
    by_weekday: ({ day: string } & AttendanceSum)[];
  };
  leave: { waiting: number; days: number; by_type: { name: string; days: number }[] };
  riders: {
    by_month: { month: string; parcels: number; returned: number; riders: number; per_rider_day: number | null }[];
    top_since: string;
    top: { name: string; parcels: number; days: number; per_day: number }[];
  };
  pay: { by_month: { month: string; people: number; total: number; paid: number }[] } | null;
  hiring: {
    connected: boolean;
    read_at: string | null;
    error: string | null;
    summary: HiringSummary | null;
    forms: { waiting: number; approved: number; rejected: number };
  };
  gaps: {
    no_join_date: number;
    left_without_a_day: number;
    fingerprint_users: number;
    fingerprint_not_linked: number;
    no_salary_this_month?: number;
  };
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "2026-12" -> "Dec", or "Dec 2026" in full. Read as text: a Date would shift by timezone. */
export function monthName(key: string, full = false): string {
  const [year, month] = key.split('-');
  const name = MONTHS[Number(month) - 1] ?? key;
  return full ? `${name} ${year}` : name;
}

/** The newest month that has a figure, so a month just begun does not read as a collapse. */
export function latest<T>(rows: T[], has: (row: T) => boolean): T | undefined {
  return [...rows].reverse().find(has);
}

/** Share of due days not worked, from the same count the rate uses. */
export function notAtWork(rate: number | null): number | null {
  return rate === null ? null : Math.round((100 - rate) * 10) / 10;
}

export interface Gap {
  text: string;
  /** The page it is fixed on, after /dashboard/companies/{id}/. */
  page: string;
  link: string;
}

const staff = (n: number) => `${n} active staff`;

/** What is missing from the records, worst for the charts first. Nothing missing is an empty list. */
export function gapsIn(gaps: HrAnalytics['gaps'], hiring: HrAnalytics['hiring']): Gap[] {
  const out: Gap[] = [];
  if (gaps.fingerprint_not_linked > 0) {
    out.push({
      text: `${gaps.fingerprint_not_linked} of ${gaps.fingerprint_users} fingerprint users are not linked to a staff member, so their punches don't count as attendance.`,
      page: 'fingerprint-punches',
      link: 'Link them',
    });
  }
  if (gaps.no_join_date > 0) {
    out.push({
      text: `${staff(gaps.no_join_date)} ${gaps.no_join_date === 1 ? 'has' : 'have'} no joining date, so they count as here from the start.`,
      page: 'staff',
      link: 'Add the dates',
    });
  }
  if (gaps.left_without_a_day > 0) {
    out.push({
      text: `${gaps.left_without_a_day} inactive staff ${gaps.left_without_a_day === 1 ? 'has' : 'have'} no last working day, so they are missing from past months and from the leavers.`,
      page: 'staff',
      link: 'Add the dates',
    });
  }
  if ((gaps.no_salary_this_month ?? 0) > 0) {
    out.push({
      text: `${staff(gaps.no_salary_this_month!)} ${gaps.no_salary_this_month === 1 ? 'has' : 'have'} no salary entry for this month yet.`,
      page: 'salary',
      link: 'Open salary',
    });
  }
  if (!hiring.connected) {
    out.push({
      text: 'The onboarding system is not connected, so there are no hiring figures.',
      page: 'hr-onboarding',
      link: 'Connect it',
    });
  } else if (hiring.error) {
    out.push({ text: hiring.error, page: 'hr-onboarding', link: 'Look at the connection' });
  }
  return out;
}
