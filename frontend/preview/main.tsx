import { createRoot } from 'react-dom/client';
import { MemoryRouter, NavLink, Route, Routes } from 'react-router-dom';
import { AxiosError, type AxiosResponse } from 'axios';
import { Toaster } from 'sonner';
import '../src/index.css';
import api from '../src/lib/api';
import HrAnalyticsPage from '../src/pages/dashboard/companies/HrAnalyticsPage';
import HrOnboardingPage from '../src/pages/dashboard/companies/HrOnboardingPage';
import { analytics, details, forms, links } from './data';

/** Answers every request from the made-up file. Nothing leaves this page. */
const answers: [RegExp, (config: any) => unknown][] = [
  [/my-features$/, () => ({ modules: { hr: ['view'], staff: ['view', 'add'], salary: ['view'] }, is_super_admin: true })],
  [/hr\/analytics$/, (c) => analytics(Number(c.params?.months ?? 12))],
  [/onboarding$/, () => ({ connected: true, site_url: 'https://jobs.example.com', last_seen_at: '2026-12-23T06:00:00Z', last_error: null, waiting: 2, can_connect: true })],
  [/onboarding\/forms$/, () => ({ data: forms })],
  [/onboarding\/links$/, () => links],
  [/forms\/(\w+)\/open$/, () => ({ ...forms[0], details, files: [] })],
  [/hiring-links$/, () => ({ link: 'https://jobs.example.com/?role=rider&l=example4' })],
  [/joining-links$/, () => ({ link: 'https://jobs.example.com/join#example' })],
  [/approve$/, () => ({ ...forms[0], status: 'approved' })],
  [/reject$/, () => ({ ...forms[0], status: 'rejected' })],
];
// The frame this is shown in has no dialogs, and there is nothing here to lose.
window.confirm = () => true;
api.interceptors.request.clear();
api.defaults.adapter = async (config): Promise<AxiosResponse> => {
  const answer = answers.find(([url]) => url.test(config.url ?? ''))?.[1];
  const response = { data: answer?.(config) ?? { message: 'This is only a preview.' }, status: answer ? 200 : 422, statusText: '', headers: {}, config };
  if (!answer) throw new AxiosError('preview', undefined, config, null, response as AxiosResponse);
  return response as AxiosResponse;
};

const start = window.location.hash === '#onboarding' ? '/c/hr-onboarding' : '/c/hr-analytics';
const tab = ({ isActive }: { isActive: boolean }) => `rounded-md px-3 py-1.5 text-sm font-medium ${isActive ? 'bg-primary text-primary-foreground' : 'text-gray-600 hover:bg-gray-100'}`;

createRoot(document.getElementById('root')!).render(
  <MemoryRouter initialEntries={[start]}>
    <div className="border-b border-amber-200 bg-amber-50 p-3 text-center text-sm text-amber-900">
      Preview with made-up people and figures. Nothing here is Packrs data, and nothing you press is saved.
    </div>
    <div className="mx-auto max-w-6xl space-y-6 p-4">
      <nav className="flex gap-2">
        <NavLink to="/c/hr-analytics" className={tab}>HR Analytics</NavLink>
        <NavLink to="/c/hr-onboarding" className={tab}>Onboarding</NavLink>
      </nav>
      <Routes>
        <Route path="/:companyId/hr-analytics" element={<HrAnalyticsPage />} />
        <Route path="/:companyId/hr-onboarding" element={<HrOnboardingPage />} />
        <Route path="*" element={<p className="py-16 text-center text-sm text-gray-500">In the app this opens the page where it is fixed.</p>} />
      </Routes>
    </div>
    <Toaster position="top-center" />
  </MemoryRouter>,
);
