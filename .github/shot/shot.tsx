// Made-up figures, only to look at the page.
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import api from '@/lib/api';
import ParcelForecastPage from '@/pages/dashboard/companies/ParcelForecastPage';
import './index.css';

const add = (d: string, n: number) => new Date(Date.parse(d + 'T00:00:00Z') + n * 864e5).toISOString().slice(0, 10);
const week = [130, 110, 108, 107, 104, 103, 30];
const today = '2026-10-04';
const on: Record<string, any> = { '2026-10-21': [{ name: 'Dashain (Bijaya Dashami)', nepali: 'Kartik 4, 2083' }], '2026-10-06': [{ name: 'Christmas', nepali: 'x' }] };
const days = Array.from({ length: 56 }, (_, i) => {
  const day = add(today, i); const w = new Date(day).getUTCDay();
  const f = i < 12 ? 1.5 : i < 20 ? 0 : 1;
  const e = Math.round(week[w] * f); const r = Math.round(e * 0.7);
  const needed = Math.ceil(r / 5); const riders = w === 6 ? 7 : 20;
  return { day, expected: e, low: Math.floor(e * 0.8), high: Math.ceil(e * 1.2), to_riders: r, to_riders_high: Math.ceil(r * 1.2), needed, needed_high: needed + 3, riders, on_leave: i === 2 ? 1 : 0, short: Math.max(0, needed - riders), on: on[day] ?? [], festival: i < 20 ? 'Dashain' : null, change: f - 1, years: i < 20 ? 3 : 0 };
});
const s = (miss: number, simple_miss: number) => ({ days: 300, miss, simple_miss, in_range: 0.78 });
const forecast = { enabled: true, note: null, today, days_read: 1190, of_days: 1200, read_from: '2023-08-21', per_rider: 5, days,
  past: Array.from({ length: 28 }, (_, i) => { const day = add(today, i - 28); return { day, booked: week[new Date(day).getUTCDay()] + (i * 7) % 11 }; }),
  today_so_far: 60, trust: { week: s(0.13, 0.21), month: s(0.13, 0.22), later: s(0.14, 0.23), festivals: s(0.21, 0.59) }, calendar_until: '2027-04-13' };
const bump = (at: number) => Array.from({ length: 24 }, (_, h) => Math.round(90 * Math.exp(-((h - at) ** 2) / 4)));
const hours = { parcels: 640, days: 8, steps: { received: bump(12), given: bump(14), delivered: bump(17) },
  areas: ['North', 'South', 'East', 'West'].map((area, i) => ({ area, parcels: 60 - i * 9, hour: 15 + i, share: 0.4 })),
  locations: { days: 5, riders: 14, named: true, hours: { 14: [
    { lat: 27.72, lng: 85.31, riders: 6.2, who: ['Rider Ashok Lama', 'Rider Bina Rai', 'Rider Chandra', 'Rider Dev', '<b>Rider E</b>'].map((name, i) => ({ name, days: 5 - i % 3, usual: true })) },
    { lat: 27.72, lng: 85.32, riders: 1, who: [{ name: 'Rider Fulmaya', days: 3, usual: true }] },
    { lat: 27.67, lng: 85.35, riders: 1, who: [{ name: 'Rider Gopal', days: 5, usual: true }] },
    { lat: 27.69, lng: 85.28, riders: 0.4, who: [{ name: 'Rider Hari Bahadur', days: 2, usual: true }, { name: 'Rider Gopal', days: 1, usual: false }] },
    { lat: 27.70, lng: 85.36, riders: 0.2, who: [{ name: 'Rider Gopal', days: 1, usual: false }] },
    { lat: 26.80, lng: 87.28, riders: 0.2, who: [{ name: 'Rider Far', days: 1, usual: true }] }],
    17: [{ lat: 27.72, lng: 85.36, riders: 2, who: [{ name: 'Rider Bina Rai', days: 4, usual: true }] }] } },
  photos: { days: 20, hours: bump(11) } };
api.defaults.adapter = async (config) => ({ data: config.url!.endsWith('/hours') ? hours : config.url!.includes('my-features') ? { modules: { dms_sync: ['view', 'edit'] }, is_super_admin: false } : forecast, status: 200, statusText: 'OK', headers: {}, config });
createRoot(document.getElementById('root')!).render(
  <MemoryRouter initialEntries={['/c/1']}><Routes><Route path="/c/:companyId" element={<div className="p-4 md:p-6"><ParcelForecastPage /></div>} /></Routes></MemoryRouter>);
