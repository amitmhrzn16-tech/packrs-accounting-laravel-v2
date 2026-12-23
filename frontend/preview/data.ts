import type { HrAnalytics } from '../src/lib/hrAnalytics';

/** Everybody and every figure in this file is made up. */
const all = ['2025-01', '2025-02', '2025-03', '2025-04', '2025-05', '2025-06', '2025-07', '2025-08', '2025-09', '2025-10', '2025-11', '2025-12',
  '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'];
const joined = [2, 1, 3, 0, 2, 4, 1, 2, 5, 3, 2, 1, 3, 2, 4, 1, 3, 2, 6, 5, 4, 3, 4, 2];
const left = [1, 0, 1, 2, 0, 1, 2, 1, 1, 2, 3, 0, 1, 1, 2, 2, 1, 0, 2, 3, 2, 4, 2, 1];
const rate = [90.4, 91.2, 89.7, 88.1, 90.9, 92.3, 87.6, 88.8, 86.2, 83.9, 89.5, 91.8, 92.6, 91.1, 90.2, 87.4, 89.9, 91.5, 88.3, 87.0, 85.1, 82.7, 90.6, 91.9];
const parcels = [8200, 8450, 9100, 8800, 9500, 9900, 9300, 10100, 11200, 10800, 11900, 12300, 12100, 12600, 13400, 12900, 13800, 14100, 13500, 14900, 16200, 15100, 16800, 12700];
const riders = [18, 18, 19, 19, 20, 21, 20, 21, 23, 23, 23, 24, 24, 25, 26, 25, 27, 28, 29, 30, 31, 30, 32, 32];

let heads = 38;
const people = all.map((month, i) => {
  heads += joined[i] - left[i];
  return { month, headcount: heads, joined: joined[i], left: left[i] };
});
const marks = (r: number, due: number, i: number) => {
  const missed = Math.round((due * (100 - r)) / 100);
  return { present: due - missed - 6, half_day: 12, leave: Math.round(missed * 0.45), absent: Math.round(missed * 0.55), rate: r, late: 30 + ((i * 7) % 23), overtime_hours: 20 + ((i * 11) % 17) };
};
const top = [['Example Rider A', 742, 27], ['Example Rider B', 701, 26], ['Example Rider C', 655, 27], ['Example Rider D', 640, 25], ['Example Rider E', 598, 26],
  ['Example Rider F', 571, 24], ['Example Rider G', 560, 27], ['Example Rider H', 512, 23], ['Example Rider I', 497, 25], ['Example Rider J', 466, 22]] as const;

export function analytics(months: number): HrAnalytics {
  const cut = <T,>(rows: T[]) => rows.slice(-months);
  return {
    as_of: '2026-12-23',
    from: `${cut(all)[0]}-01`,
    months: cut(all),
    people: {
      active: heads,
      riders: 32,
      by_month: cut(people),
      positions: [['Rider', 32], ['Office', 11], ['Driver', 6], ['Manager', 4], ['Accountant', 3], ['Other', heads - 56]].map(([name, count]) => ({ name: name as string, count: count as number })),
      time_here: [['Under 3 months', 9], ['3 to 6 months', 13], ['6 to 12 months', 12], ['1 to 2 years', 16], ['Over 2 years', 12]].map(([name, count]) => ({ name: name as string, count: count as number })),
    },
    attendance: {
      total: marks(89.1, 1400 * months, 3),
      by_month: cut(all.map((month, i) => ({ month, ...marks(rate[i], 1400, i) }))),
      by_weekday: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((day, i) => ({ day, ...marks([86.4, 91.2, 92.5, 92.1, 90.8, 88.7, 81.9][i], 2400, i) })),
    },
    leave: { waiting: 3, days: 21 * months, by_type: [{ name: 'Sick', days: 9 * months }, { name: 'Personal', days: 7 * months }, { name: 'Festival', days: 4 * months }, { name: 'Unpaid', days: months }] },
    riders: {
      by_month: cut(all.map((month, i) => ({ month, parcels: parcels[i], returned: Math.round(parcels[i] * 0.07), riders: riders[i], per_rider_day: Math.round((parcels[i] / riders[i] / (i === 23 ? 19 : 25)) * 10) / 10 }))),
      top_since: '2026-11-24',
      top: top.map(([name, n, days]) => ({ name, parcels: n, days, per_day: Math.round((n / days) * 10) / 10 })),
    },
    pay: { by_month: cut(all.map((month, i) => ({ month, people: people[i].headcount, total: i === 23 ? 0 : people[i].headcount * 21500, paid: i === 23 ? 0 : people[i].headcount * 21500 }))) },
    hiring: {
      connected: true, read_at: '2026-12-23T12:00:00Z', error: null,
      forms: { waiting: 2, approved: 14, rejected: 3 },
      summary: {
        months: all.slice(-12).map((month, i) => ({ month, applied: [22, 18, 31, 16, 27, 24, 48, 41, 37, 29, 35, 19][i], hired: [3, 2, 4, 1, 3, 2, 6, 5, 4, 3, 4, 2][i] })),
        stages: [['New', 19], ['Called', 12], ['Interview', 8], ['Trial day', 4], ['Hired', 39], ['Not selected', 88]].map(([label, count]) => ({ label: label as string, count: count as number })),
        roles: [{ name: 'rider', applied: 241, hired: 28 }, { name: 'warehouse', applied: 68, hired: 7 }, { name: 'office', applied: 38, hired: 4 }],
        sources: [{ name: 'facebook', applied: 142, hired: 13 }, { name: 'tiktok', applied: 97, hired: 8 }, { name: 'whatsapp', applied: 61, hired: 14 }, { name: 'not recorded', applied: 47, hired: 4 }],
        average_days_to_hire: 6.4,
        joining: { open: 2, sent: 2, approved: 14 },
      },
    },
    gaps: { no_join_date: 6, left_without_a_day: 0, fingerprint_users: 40, fingerprint_not_linked: 31, no_salary_this_month: heads },
  };
}

const form = (id: string, name: string, position: string, day: string) => ({
  id, name, position, designation: null, join_date: '2026-12-28', status: 'pending', submitted_at: `2026-12-${day}T06:00:00Z`, reviewed_at: null, reviewed_by: null, review_note: null,
});
export const forms = [
  form('f1', 'Example Person One', 'rider', '22'),
  form('f2', 'Example Person Two', 'office', '23'),
  { ...form('f3', 'Example Person Three', 'rider', '18'), status: 'approved', reviewed_at: '2026-12-19T06:00:00Z', reviewed_by: 'Example Manager' },
];
export const details = {
  full_name: 'Example Person One', phone: '98XXXXXXXX', gender: 'Female', address: 'Example Street, Kathmandu', father_name: 'Example Father', mother_name: 'Example Mother',
  guarantor_name: 'Example Guarantor', guarantor_phone: '98XXXXXXXX', citizenship_no: 'XX-XX-XX-XXXXX', bank_name: 'Example Bank', bank_account: 'XXXXXXXXXXXX',
};
const joining = (id: string, first_name: string, role: string, state: string, made_by_itself = true) => ({ id, first_name, role, state, made_on: '2026-12-20', expires_on: '2026-12-27', made_by_itself });
export const links = {
  hiring: [
    { id: 1, title: 'Rider', role: 'rider', source: 'facebook', link: 'https://jobs.example.com/?role=rider&l=example1', open: true, opens: 412, applied: 58 },
    { id: 2, title: 'Rider', role: 'rider', source: 'tiktok', link: 'https://jobs.example.com/?role=rider&l=example2', open: true, opens: 380, applied: 41 },
    { id: 3, title: 'Warehouse helper', role: 'warehouse', source: 'whatsapp', link: 'https://jobs.example.com/?role=warehouse&l=example3', open: true, opens: 96, applied: 22 },
  ],
  joining: [joining('j1', 'Asha', 'rider', 'open'), joining('j2', 'Bikash', 'rider', 'sent'), joining('j3', 'Chandra', 'office', 'sent', false), joining('j4', 'Deepa', 'rider', 'approved')],
};
