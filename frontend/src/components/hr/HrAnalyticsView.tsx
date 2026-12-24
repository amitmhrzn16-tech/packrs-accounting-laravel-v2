import { useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, BarChart3, Table2 } from 'lucide-react';
import {
  Area,
  AreaChart,
  Bar,
  BarChart,
  CartesianGrid,
  LabelList,
  Legend,
  Line,
  LineChart,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts';
import { Card } from '@/components/ui/card';
import { formatCurrency, formatDate } from '@/lib/utils';
import { gapsIn, latest, monthName, notAtWork, type HrAnalytics } from '@/lib/hrAnalytics';

/** The two series colours, checked for colour blindness side by side. */
const BLUE = '#257de0';
const ORANGE = '#f47230';
const GRID = '#e8eaee';
const INK = '#64748b';

const axis = { stroke: GRID, tick: { fill: INK, fontSize: 12 }, tickLine: false } as const;
const tip = {
  contentStyle: { borderRadius: 8, border: `1px solid ${GRID}`, fontSize: 12, color: '#0f172a' },
  itemStyle: { color: '#0f172a' },
  labelStyle: { color: INK },
} as const;
const count = (n: number) => n.toLocaleString('en-IN');

type Cell = string | number | null;

/** A chart, and the same figures as a table for anybody who would sooner read them. */
function ChartCard({ title, note, head, rows, empty, wide, children }: {
  title: string;
  note?: string;
  head: string[];
  rows: Cell[][];
  /** Said in place of the chart when there is nothing to draw. */
  empty?: string | false;
  wide?: boolean;
  children: ReactNode;
}) {
  const [table, setTable] = useState(false);

  return (
    <Card className={`flex min-w-0 flex-col p-5 ${wide ? 'lg:col-span-2' : ''}`}>
      <div className="mb-3 flex items-start justify-between gap-3">
        <div className="min-w-0">
          <h3 className="text-sm font-semibold text-gray-900">{title}</h3>
          {note && <p className="mt-0.5 text-xs text-gray-500">{note}</p>}
        </div>
        {!empty && (
          <button
            type="button"
            onClick={() => setTable(!table)}
            className="tap flex shrink-0 items-center gap-1 rounded-md px-2 py-1 text-xs text-gray-500 hover:bg-gray-100 hover:text-gray-900"
          >
            {table ? <BarChart3 className="h-3.5 w-3.5" /> : <Table2 className="h-3.5 w-3.5" />}
            {table ? 'Chart' : 'Table'}
          </button>
        )}
      </div>
      {empty ? (
        <p className="flex flex-1 items-center justify-center py-10 text-center text-sm text-gray-500">{empty}</p>
      ) : table ? (
        <div className="max-h-72 overflow-auto">
          <table className="w-full text-sm">
            <thead className="sticky top-0 bg-white text-left text-xs text-gray-500">
              <tr>{head.map((h, i) => <th key={h} className={`py-1.5 font-medium ${i ? 'text-right' : ''}`}>{h}</th>)}</tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={String(r[0])} className="border-t">
                  {r.map((c, i) => <td key={i} className={`py-1.5 tabular-nums text-gray-900 ${i ? 'text-right' : ''}`}>{c ?? 'none'}</td>)}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : children}
    </Card>
  );
}

/** Bars with a name on the left and the number at the end. */
function Bars({ rows }: { rows: { name: string; value: number; shown?: string; more?: string }[] }) {
  const most = Math.max(1, ...rows.map((r) => r.value));

  return (
    <ul className="space-y-2.5">
      {rows.map((r) => (
        <li
          key={r.name}
          title={r.more ?? `${r.name}: ${r.shown ?? count(r.value)}`}
          className="grid grid-cols-[minmax(0,9rem)_1fr] items-center gap-3 rounded px-1 text-sm hover:bg-gray-50"
        >
          <span className="truncate text-gray-600">{r.name}</span>
          <span className="flex items-center gap-2">
            {r.value > 0 && (
              <span className="h-4 rounded-r" style={{ width: `calc((100% - 4rem) * ${r.value / most})`, minWidth: 2, background: BLUE }} />
            )}
            <span className="tabular-nums text-gray-900">{r.shown ?? count(r.value)}</span>
          </span>
        </li>
      ))}
    </ul>
  );
}

function Tile({ label, value, sub }: { label: string; value: string; sub: string }) {
  return (
    <Card className="p-4">
      <p className="text-xs text-gray-500">{label}</p>
      <p className="mt-1 text-2xl font-semibold text-gray-900">{value}</p>
      <p className="mt-0.5 text-xs text-gray-500">{sub}</p>
    </Card>
  );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section>
      <h2 className="mb-3 text-base font-semibold text-gray-900">{title}</h2>
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">{children}</div>
    </section>
  );
}

const Plot = ({ children }: { children: React.ReactElement }) => (
  <div className="h-60"><ResponsiveContainer width="100%" height="100%">{children}</ResponsiveContainer></div>
);

/** The whole page below its heading. It only draws: the page beside it does the asking. */
export default function HrAnalyticsView({ data, base }: { data: HrAnalytics; base: string }) {
  const { people, attendance, riders, leave, pay, hiring } = data;
  const months = data.months.length;
  const now = data.as_of.slice(0, 7);
  const soFar = `${monthName(now)} is up to today.`;
  const sum = (key: 'joined' | 'left') => people.by_month.reduce((n, m) => n + m[key], 0);
  const lastRate = latest(attendance.by_month, (m) => m.rate !== null);
  const lastParcels = latest(riders.by_month, (m) => m.per_rider_day !== null);
  const summary = hiring.summary;
  const gaps = gapsIn(data.gaps, hiring);
  const month = (key: string) => monthName(key, true);
  const x = <XAxis dataKey="month" tickFormatter={(m) => monthName(m)} {...axis} />;
  const grid = <CartesianGrid vertical={false} stroke={GRID} />;

  return (
    <div className="space-y-8">
      <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-5">
        <Tile label="Active staff" value={count(people.active)} sub={`${people.riders} riders, ${people.active - people.riders} others`} />
        <Tile label="Joined and left" value={`+${sum('joined')} / −${sum('left')}`} sub={`in ${months} months`} />
        <Tile label="Attendance" value={lastRate ? `${lastRate.rate}%` : 'None'} sub={lastRate ? `of due days worked in ${monthName(lastRate.month)}` : 'nothing marked yet'} />
        <Tile label="Parcels per rider a day" value={lastParcels ? String(lastParcels.per_rider_day) : 'None'} sub={lastParcels ? `in ${monthName(lastParcels.month)}` : 'nothing approved yet'} />
        <Tile label="Forms to approve" value={count(hiring.forms.waiting)} sub={hiring.forms.waiting ? 'waiting in Onboarding' : 'none waiting'} />
      </div>

      {gaps.length > 0 && (
        <Card className="border-amber-200 bg-amber-50/60 p-4">
          <h2 className="flex items-center gap-2 text-sm font-semibold text-gray-900">
            <AlertTriangle className="h-4 w-4 text-amber-600" /> Missing from these figures
          </h2>
          <ul className="mt-2 space-y-1.5 text-sm text-gray-700">
            {gaps.map((g) => (
              <li key={g.text}>
                {g.text}{' '}
                <Link to={`${base}/${g.page}`} className="font-medium text-blue-700 underline-offset-2 hover:underline">{g.link}</Link>
              </li>
            ))}
          </ul>
        </Card>
      )}

      <Section title="People">
        <ChartCard title="Staff at the end of each month" note={soFar} head={['Month', 'Staff']} rows={people.by_month.map((m) => [month(m.month), m.headcount])}>
          <Plot>
            <AreaChart data={people.by_month} margin={{ top: 16, right: 24, left: -12, bottom: 0 }}>
              {grid}{x}
              <YAxis {...axis} axisLine={false} allowDecimals={false} />
              <Tooltip {...tip} labelFormatter={month} formatter={(v: number) => [count(v), 'Staff']} />
              <Area dataKey="headcount" stroke={BLUE} strokeWidth={2} fill={BLUE} fillOpacity={0.1} isAnimationActive={false} activeDot={{ r: 5, stroke: '#fff', strokeWidth: 2 }} />
            </AreaChart>
          </Plot>
        </ChartCard>
        <ChartCard title="Joined and left" note={soFar} head={['Month', 'Joined', 'Left']} rows={people.by_month.map((m) => [month(m.month), m.joined, m.left])}
          empty={sum('joined') + sum('left') === 0 && 'Nobody has a joining or leaving date in this period.'}>
          <Plot>
            <BarChart data={people.by_month} barGap={2} maxBarSize={20} margin={{ top: 16, right: 8, left: -12, bottom: 0 }}>
              {grid}{x}
              <YAxis {...axis} axisLine={false} allowDecimals={false} />
              <Tooltip {...tip} cursor={{ fill: '#f1f5f9' }} labelFormatter={month} />
              <Legend iconType="square" iconSize={10} formatter={(v) => <span style={{ color: INK, fontSize: 12 }}>{v}</span>} />
              <Bar dataKey="joined" name="Joined" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
              <Bar dataKey="left" name="Left" fill={ORANGE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
            </BarChart>
          </Plot>
        </ChartCard>
        <ChartCard title="What they do" note="Active staff by role" head={['Role', 'Staff']} rows={people.positions.map((p) => [p.name, p.count])} empty={!people.positions.length && 'No active staff.'}>
          <Bars rows={people.positions.map((p) => ({ name: p.name, value: p.count }))} />
        </ChartCard>
        <ChartCard title="How long they have been here" note="Active staff with a joining date" head={['Time', 'Staff']} rows={people.time_here.map((p) => [p.name, p.count])}
          empty={people.time_here.every((p) => p.count === 0) && 'No active staff has a joining date yet.'}>
          <Bars rows={people.time_here.map((p) => ({ name: p.name, value: p.count }))} />
        </ChartCard>
      </Section>

      <Section title="Attendance and leave">
        <ChartCard title="Due days worked" note="Present counts one, a half day half. Days off are left out." head={['Month', 'Worked %', 'Absent', 'On leave', 'Late', 'Overtime hours']}
          rows={attendance.by_month.map((m) => [month(m.month), m.rate, m.absent, m.leave, m.late, m.overtime_hours])}
          empty={!lastRate && 'No attendance has been marked in this period.'}>
          <Plot>
            <LineChart data={attendance.by_month} margin={{ top: 20, right: 28, left: -12, bottom: 0 }}>
              {grid}{x}
              <YAxis {...axis} axisLine={false} domain={[0, 100]} ticks={[0, 25, 50, 75, 100]} tickFormatter={(v) => `${v}%`} />
              <Tooltip {...tip} labelFormatter={month} formatter={(v: number) => [`${v}%`, 'Worked']} />
              <Line dataKey="rate" stroke={BLUE} strokeWidth={2} dot={{ r: 4, fill: BLUE, stroke: '#fff', strokeWidth: 2 }} activeDot={{ r: 6, stroke: '#fff', strokeWidth: 2 }} isAnimationActive={false}>
                <LabelList dataKey="rate" content={(p: any) => attendance.by_month[p.index]?.month === lastRate?.month
                  ? <text x={p.x} y={p.y - 10} textAnchor="middle" fontSize={12} fontWeight={600} fill="#0f172a">{p.value}%</text> : null} />
              </Line>
            </LineChart>
          </Plot>
        </ChartCard>
        <ChartCard title="Which days people miss" note="Share of due days absent or on leave" head={['Day', 'Missed %', 'Absent', 'On leave', 'Late']}
          rows={attendance.by_weekday.map((d) => [d.day, notAtWork(d.rate), d.absent, d.leave, d.late])}
          empty={attendance.total.rate === null && 'No attendance has been marked in this period.'}>
          <Plot>
            <BarChart data={attendance.by_weekday.map((d) => ({ day: d.day, missed: notAtWork(d.rate) }))} maxBarSize={24} margin={{ top: 20, right: 8, left: -12, bottom: 0 }}>
              {grid}
              <XAxis dataKey="day" {...axis} />
              <YAxis {...axis} axisLine={false} tickFormatter={(v) => `${v}%`} />
              <Tooltip {...tip} cursor={{ fill: '#f1f5f9' }} formatter={(v: number) => [`${v}%`, 'Missed']} />
              <Bar dataKey="missed" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false}>
                <LabelList dataKey="missed" position="top" fontSize={12} fill={INK} formatter={(v: number) => (v === null ? '' : `${v}%`)} />
              </Bar>
            </BarChart>
          </Plot>
        </ChartCard>
        <ChartCard title="Leave taken" note={`${leave.days} approved days in ${months} months${leave.waiting ? `, ${leave.waiting} ${leave.waiting === 1 ? 'request' : 'requests'} waiting` : ''}`}
          head={['Type', 'Days']} rows={leave.by_type.map((l) => [l.name, l.days])} empty={!leave.by_type.length && 'No approved leave in this period.'}>
          <Bars rows={leave.by_type.map((l) => ({ name: l.name, value: l.days }))} />
        </ChartCard>
        {pay && (
          <ChartCard title="Salaries by month" note="Net pay entered, cancelled ones left out" head={['Month', 'People', 'Entered', 'Paid']}
            rows={pay.by_month.map((m) => [month(m.month), m.people, formatCurrency(m.total), formatCurrency(m.paid)])}
            empty={pay.by_month.every((m) => m.total === 0) && 'No salary has been entered in this period.'}>
            <Plot>
              <BarChart data={pay.by_month} maxBarSize={24} margin={{ top: 16, right: 8, left: 4, bottom: 0 }}>
                {grid}{x}
                <YAxis {...axis} axisLine={false} tickFormatter={(v) => (v >= 100000 ? `${v / 100000}L` : count(v))} />
                <Tooltip {...tip} cursor={{ fill: '#f1f5f9' }} labelFormatter={month} formatter={(v: number) => [formatCurrency(v), 'Entered']} />
                <Bar dataKey="total" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
              </BarChart>
            </Plot>
          </ChartCard>
        )}
      </Section>

      <Section title="Riders">
        <ChartCard title="Parcels delivered" note={`From approved daily cash. ${soFar}`} head={['Month', 'Parcels', 'Returned', 'Riders', 'Per rider a day']}
          rows={riders.by_month.map((m) => [month(m.month), count(m.parcels), count(m.returned), m.riders, m.per_rider_day])}
          empty={!lastParcels && 'No approved rider collections in this period.'}>
          <Plot>
            <BarChart data={riders.by_month} maxBarSize={24} margin={{ top: 16, right: 8, left: 4, bottom: 0 }}>
              {grid}{x}
              <YAxis {...axis} axisLine={false} tickFormatter={(v) => count(v)} />
              <Tooltip {...tip} cursor={{ fill: '#f1f5f9' }} labelFormatter={month} formatter={(v: number) => [count(v), 'Parcels']} />
              <Bar dataKey="parcels" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
            </BarChart>
          </Plot>
        </ChartCard>
        <ChartCard title="Most parcels" note={`Since ${formatDate(riders.top_since)}`} head={['Rider', 'Parcels', 'Days', 'Per day']}
          rows={riders.top.map((r) => [r.name, count(r.parcels), r.days, r.per_day])} empty={!riders.top.length && 'No approved rider collections in the last 30 days.'}>
          <Bars rows={riders.top.map((r) => ({ name: r.name, value: r.parcels, more: `${r.name}: ${count(r.parcels)} parcels in ${r.days} days, ${r.per_day} a day` }))} />
        </ChartCard>
      </Section>

      {summary && (
        <Section title="Hiring">
          <ChartCard title="Applied and hired" note={summary.average_days_to_hire !== null ? `It takes ${summary.average_days_to_hire} days on average from applying to being hired.` : undefined}
            head={['Month', 'Applied', 'Hired']} rows={summary.months.map((m) => [month(m.month), m.applied, m.hired])}
            empty={summary.months.every((m) => m.applied + m.hired === 0) && 'Nobody has applied in the last year.'}>
            <Plot>
              <BarChart data={summary.months} barGap={2} maxBarSize={20} margin={{ top: 16, right: 8, left: -12, bottom: 0 }}>
                {grid}{x}
                <YAxis {...axis} axisLine={false} allowDecimals={false} />
                <Tooltip {...tip} cursor={{ fill: '#f1f5f9' }} labelFormatter={month} />
                <Legend iconType="square" iconSize={10} formatter={(v) => <span style={{ color: INK, fontSize: 12 }}>{v}</span>} />
                <Bar dataKey="applied" name="Applied" fill={BLUE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
                <Bar dataKey="hired" name="Hired" fill={ORANGE} radius={[4, 4, 0, 0]} isAnimationActive={false} />
              </BarChart>
            </Plot>
          </ChartCard>
          <ChartCard title="Where applicants stand now" head={['Stage', 'People']} rows={summary.stages.map((s) => [s.label, s.count])} empty={summary.stages.every((s) => s.count === 0) && 'No applicants yet.'}>
            <Bars rows={summary.stages.map((s) => ({ name: s.label, value: s.count }))} />
          </ChartCard>
          <ChartCard title="Where they came from" note="Applicants in the last year" head={['Source', 'Applied', 'Hired']} rows={summary.sources.map((s) => [s.name, s.applied, s.hired])} empty={!summary.sources.length && 'No applicants yet.'}>
            <Bars rows={summary.sources.map((s) => ({ name: s.name, value: s.applied, more: `${s.name}: ${s.applied} applied, ${s.hired} hired` }))} />
          </ChartCard>
          <ChartCard title="What they applied for" note="Applicants in the last year" head={['Role', 'Applied', 'Hired']} rows={summary.roles.map((s) => [s.name, s.applied, s.hired])} empty={!summary.roles.length && 'No applicants yet.'}>
            <Bars rows={summary.roles.map((s) => ({ name: s.name, value: s.applied, more: `${s.name}: ${s.applied} applied, ${s.hired} hired` }))} />
          </ChartCard>
        </Section>
      )}
    </div>
  );
}
