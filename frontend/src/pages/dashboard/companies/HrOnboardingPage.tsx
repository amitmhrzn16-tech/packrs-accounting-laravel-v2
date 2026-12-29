import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Check, Copy, FileText, Link2, Loader2, PlugZap, RefreshCw, UserPlus } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { useAuth } from '@/contexts/AuthContext';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { formatDate } from '@/lib/utils';
import { localToday } from '@/lib/staffTenure';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { LoadingRows } from '@/components/ui/loading-rows';

interface State {
  connected: boolean;
  site_url: string | null;
  last_seen_at: string | null;
  last_error: string | null;
  waiting: number;
  can_connect: boolean;
  /** The onboarding system runs beside this app, so its sign-in can be made from here. */
  can_set_up: boolean;
}

interface Form {
  id: string;
  name: string;
  position: string | null;
  designation: string | null;
  join_date: string | null;
  status: 'pending' | 'approved' | 'rejected';
  submitted_at: string | null;
  reviewed_at: string | null;
  reviewed_by: string | null;
  review_note: string | null;
}

interface Opened extends Form {
  details: Record<string, string>;
  files: { kind: string; type: string }[];
}

interface HiringLink {
  id: number | string;
  title: string;
  role: string;
  source: string | null;
  link: string;
  open: boolean;
  opens: number;
  applied: number;
}

interface JoiningLink {
  id: string;
  first_name: string;
  role: string;
  state: string;
  made_on: string;
  expires_on: string;
  made_by_itself: boolean;
}

interface Job {
  id: number;
  title: string;
  place: string;
  last_date: string | null;
  open: boolean;
  link: string | null;
  applied: number;
  applied_by_ad: number;
  hired: number;
  ad: {
    state: 'none' | 'waiting' | 'prepared' | 'on' | 'off' | 'failed';
    note: string | null;
    spent: number | null;
    currency: string | null;
    clicks: number | null;
    cost_per_applicant: number | null;
  };
}

const AD: Record<Job['ad']['state'], string> = {
  none: 'No ad',
  waiting: 'Ad waiting to be made',
  prepared: 'Ad ready, switched off',
  on: 'Ad running',
  off: 'Ad stopped',
  failed: 'Ad could not be made',
};
const POSITIONS = ['Rider', 'Driver', 'Office', 'Manager', 'Accountant', 'Other'];
const JOINING: Record<string, string> = {
  open: 'Not filled in yet',
  submitted: 'Filled in, on its way here',
  sent: 'Waiting for approval',
  approved: 'Approved',
  rejected: 'Turned down',
  expired: 'Ran out',
  cancelled: 'Cancelled',
};
const field = 'h-10 w-full rounded-md border border-input bg-background px-3 text-sm';
const said = (err: any, or: string) => err?.response?.data?.message || or;
const words = (key: string) => key.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()).replace(/\bno$/, 'number').replace(/^Nid/, 'National ID').replace(/^Pan/, 'PAN');
const positionOf = (role: string | null) => POSITIONS.find((p) => p.toLowerCase() === (role ?? '').trim().toLowerCase()) ?? 'Other';

function PinInput({ id = 'pin', value, onChange }: { id?: string; value: string; onChange: (pin: string) => void }) {
  return (
    <div className="space-y-2">
      <Label htmlFor={id}>Your PIN</Label>
      <Input id={id} type="password" inputMode="numeric" autoComplete="off" maxLength={4} className="w-28" value={value}
        onChange={(e) => onChange(e.target.value.replace(/\D/g, ''))} />
    </div>
  );
}

function CopyRow({ text }: { text: string }) {
  const [done, setDone] = useState(false);
  return (
    <div className="flex gap-2">
      <code className="min-w-0 flex-1 truncate rounded-md border bg-background px-3 py-2 font-mono text-xs">{text}</code>
      <Button type="button" variant="outline" size="sm" aria-label="Copy" onClick={() => navigator.clipboard.writeText(text).then(
        () => { setDone(true); setTimeout(() => setDone(false), 2000); },
        () => toast.error('Could not copy. Select it and copy by hand.'),
      )}>
        {done ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
      </Button>
    </div>
  );
}

export default function HrOnboardingPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const base = `/companies/${companyId}/hr/onboarding`;
  const [state, setState] = useState<State | null>(null);
  const [forms, setForms] = useState<Form[]>([]);
  const [links, setLinks] = useState<{ hiring: HiringLink[]; joining: JoiningLink[] } | null>(null);
  const [jobs, setJobs] = useState<Job[] | null>(null);
  const [linksError, setLinksError] = useState('');
  const [open, setOpen] = useState<Form | null>(null);
  const mayAdd = can('hr_onboarding', 'add');

  const loadLinks = useCallback(async () => {
    setLinksError('');
    try {
      const [l, j] = await Promise.all([api.get(`${base}/links`), api.get(`${base}/jobs`)]);
      setLinks(l.data);
      setJobs(j.data.data);
    } catch (err) {
      setLinks(null);
      setJobs(null);
      setLinksError(said(err, 'The links could not be loaded.'));
    }
  }, [base]);

  const load = useCallback(async () => {
    try {
      const [s, f] = await Promise.all([api.get(base), api.get(`${base}/forms`)]);
      setState(s.data);
      setForms(f.data.data);
      if (s.data.connected) loadLinks();
    } catch (err) {
      toast.error(said(err, 'Onboarding could not be loaded.'));
    }
  }, [base, loadLinks]);

  useEffect(() => {
    if (companyId) load();
  }, [companyId, load]);

  if (!state) return <LoadingRows />;
  const waiting = forms.filter((f) => f.status === 'pending');
  const decided = forms.filter((f) => f.status !== 'pending');

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-gray-900">Onboarding</h1>
        <p className="text-sm text-gray-500">Links to apply and to join, and the forms that come back. Nobody becomes staff until you approve them.</p>
      </div>

      {(state.connected || forms.length > 0) && (
        <Card className="p-5">
          <h2 className="text-base font-semibold text-gray-900">Waiting for approval{waiting.length > 0 && ` (${waiting.length})`}</h2>
          {waiting.length === 0 ? (
            <p className="py-6 text-center text-sm text-gray-500">No forms are waiting.</p>
          ) : (
            <ul className="mt-2 divide-y">
              {waiting.map((f) => (
                <li key={f.id} className="flex flex-wrap items-center gap-3 py-3">
                  <div className="min-w-0 flex-1">
                    <p className="font-medium text-gray-900">{f.name}</p>
                    <p className="text-xs text-gray-500">
                      {[f.designation || f.position, f.join_date && `joins ${formatDate(f.join_date)}`, f.submitted_at && `sent ${formatDate(f.submitted_at)}`].filter(Boolean).join(' · ')}
                    </p>
                  </div>
                  {mayAdd && <Button size="sm" onClick={() => setOpen(f)}><FileText className="mr-1.5 h-4 w-4" /> Look and decide</Button>}
                </li>
              ))}
            </ul>
          )}
          {decided.length > 0 && (
            <details className="mt-3 text-sm">
              <summary className="cursor-pointer text-gray-500">Decided before ({decided.length})</summary>
              <ul className="mt-2 divide-y">
                {decided.map((f) => (
                  <li key={f.id} className="flex flex-wrap items-center gap-2 py-2">
                    <span className="font-medium text-gray-900">{f.name}</span>
                    <Badge variant={f.status === 'approved' ? 'default' : 'secondary'}>{f.status === 'approved' ? 'Approved' : 'Turned down'}</Badge>
                    <span className="text-xs text-gray-500">
                      {[f.reviewed_by && `by ${f.reviewed_by}`, f.reviewed_at && formatDate(f.reviewed_at), f.review_note].filter(Boolean).join(' · ')}
                    </span>
                  </li>
                ))}
              </ul>
            </details>
          )}
        </Card>
      )}

      {state.connected && (
        <Card className="p-5">
          <div className="flex items-center justify-between gap-3">
            <h2 className="text-base font-semibold text-gray-900">Hiring</h2>
            <Button variant="ghost" size="sm" onClick={loadLinks}><RefreshCw className="mr-1.5 h-4 w-4" /> Refresh</Button>
          </div>
          {linksError && <p className="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{linksError}</p>}
          <Tabs defaultValue="jobs" className="mt-3">
            <TabsList><TabsTrigger value="jobs">Jobs</TabsTrigger><TabsTrigger value="hiring">Links to apply</TabsTrigger><TabsTrigger value="joining">Links to join</TabsTrigger></TabsList>
            <TabsContent value="jobs" className="space-y-4 pt-2">
              <p className="text-sm text-gray-500">
                Posting a job makes its form and link, and asks for a Facebook and Instagram ad. The ad is made switched off: it spends nothing until you switch it on in Ads Manager.
              </p>
              {mayAdd && <NewJob base={base} onMade={loadLinks} />}
              <ul className="divide-y">
                {jobs?.map((j) => (
                  <li key={j.id} className="space-y-2 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-gray-900">{j.title}, {j.place}</span>
                      <Badge variant={j.ad.state === 'on' ? 'default' : 'secondary'}>{AD[j.ad.state] ?? j.ad.state}</Badge>
                      {!j.open && <Badge variant="secondary">Closed</Badge>}
                      <span className="text-xs text-gray-500">{[j.last_date && `until ${formatDate(j.last_date)}`, `${j.applied} applied`, `${j.hired} hired`].filter(Boolean).join(' · ')}</span>
                    </div>
                    {j.ad.note && <p className="text-xs text-gray-500">{j.ad.note}</p>}
                    {j.ad.spent !== null && (
                      <p className="text-xs tabular-nums text-gray-500">
                        {j.ad.currency} {j.ad.spent} spent, {j.ad.clicks ?? 0} taps, {j.applied_by_ad} applied by the ad{j.ad.cost_per_applicant !== null && `, ${j.ad.currency} ${j.ad.cost_per_applicant} each`}
                      </p>
                    )}
                    {j.open && j.link && <CopyRow text={j.link} />}
                  </li>
                ))}
              </ul>
              {jobs?.length === 0 && <p className="py-4 text-center text-sm text-gray-500">No jobs posted yet.</p>}
            </TabsContent>
            <TabsContent value="hiring" className="space-y-4 pt-2">
              {mayAdd && <NewHiringLink base={base} onMade={loadLinks} />}
              <ul className="divide-y">
                {links?.hiring.map((l) => (
                  <li key={l.id} className="space-y-2 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-gray-900">{l.title}</span>
                      {!l.open && <Badge variant="secondary">Closed</Badge>}
                      <span className="text-xs text-gray-500">{[l.source, `opened ${l.opens} times`, `${l.applied} applied`].filter(Boolean).join(' · ')}</span>
                    </div>
                    {l.open && <CopyRow text={l.link} />}
                  </li>
                ))}
              </ul>
              {links?.hiring.length === 0 && <p className="py-4 text-center text-sm text-gray-500">No links yet. Make the first one above.</p>}
            </TabsContent>
            <TabsContent value="joining" className="space-y-4 pt-2">
              <p className="text-sm text-gray-500">
                Moving an applicant to Hired makes their joining link by itself. Make one here only for somebody who never applied. Each works once, for seven days.
              </p>
              {mayAdd && <NewJoiningLink base={base} onMade={loadLinks} />}
              <ul className="divide-y">
                {links?.joining.map((l) => (
                  <li key={l.id} className="flex flex-wrap items-center gap-2 py-2.5 text-sm">
                    <span className="font-medium text-gray-900">{l.first_name || 'No name'}</span>
                    <span className="text-gray-500">{l.role}</span>
                    <Badge variant={l.state === 'approved' ? 'default' : 'secondary'}>{JOINING[l.state] ?? l.state}</Badge>
                    <span className="text-xs text-gray-500">made {formatDate(l.made_on)}{l.state === 'open' && `, works until ${formatDate(l.expires_on)}`}</span>
                  </li>
                ))}
              </ul>
              {links?.joining.length === 0 && <p className="py-4 text-center text-sm text-gray-500">No joining links yet.</p>}
            </TabsContent>
          </Tabs>
        </Card>
      )}

      <Connection state={state} base={base} mayAdd={mayAdd} onChange={load} />

      {open && <Review key={open.id} form={open} base={base} staffPage={`/dashboard/companies/${companyId}/staff`} onClose={() => setOpen(null)} onDone={load} />}
    </div>
  );
}

function useSend(onDone: (data: any) => void, or: string) {
  const [busy, setBusy] = useState(false);
  async function send(url: string, body: object) {
    setBusy(true);
    try {
      onDone((await api.post(url, body)).data);
    } catch (err) {
      toast.error(said(err, or));
    } finally {
      setBusy(false);
    }
  }
  return { busy, send };
}

function Made({ link, children }: { link: string; children: ReactNode }) {
  return <div className="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900">{children}<CopyRow text={link} /></div>;
}

function NewJob({ base, onMade }: { base: string; onMade: () => void }) {
  const blank = { title: '', place: '', details: '', last_date: '', ad_budget: '', preset: '' };
  const [job, setJob] = useState(blank);
  const [ad, setAd] = useState(true);
  const { busy, send } = useSend(() => { toast.success('Posted.'); setJob(blank); onMade(); }, 'The job could not be posted.');
  const set = (key: keyof typeof blank) => (e: { target: { value: string } }) => setJob({ ...job, [key]: e.target.value });

  return (
    <form className="grid gap-3 sm:grid-cols-3" onSubmit={(e) => { e.preventDefault(); send(`${base}/jobs`, { ...Object.fromEntries(Object.entries(job).filter(([, v]) => v !== '')), wants_ad: ad }); }}>
      <div className="space-y-2"><Label htmlFor="job-title">Job</Label><Input id="job-title" required maxLength={60} placeholder="Delivery rider" value={job.title} onChange={set('title')} /></div>
      <div className="space-y-2"><Label htmlFor="job-place">Town</Label><Input id="job-place" required maxLength={60} placeholder="Kathmandu" value={job.place} onChange={set('place')} /></div>
      <div className="space-y-2">
        <Label htmlFor="job-preset">Questions to ask</Label>
        <select id="job-preset" className={field} value={job.preset} onChange={set('preset')}>
          <option value="">The job's own form, or office</option><option value="rider">Rider</option><option value="office">Office</option><option value="warehouse">Warehouse</option>
        </select>
      </div>
      <div className="space-y-2 sm:col-span-3">
        <Label htmlFor="job-details">What to say: pay, hours, what they need</Label>
        <textarea id="job-details" rows={3} maxLength={450} className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm" value={job.details} onChange={set('details')} />
      </div>
      <div className="space-y-2"><Label htmlFor="job-last">Last day to apply, if any</Label><Input id="job-last" type="date" value={job.last_date} onChange={set('last_date')} /></div>
      <div className="space-y-2"><Label htmlFor="job-budget">Ad budget for the whole run</Label><Input id="job-budget" type="number" min="1" step="any" placeholder="the usual amount" value={job.ad_budget} onChange={set('ad_budget')} /></div>
      <div className="flex items-end justify-between gap-3">
        <label className="flex items-center gap-2 pb-2.5 text-sm"><input type="checkbox" checked={ad} onChange={(e) => setAd(e.target.checked)} /> Make an ad</label>
        <Button disabled={busy}>{busy && <Loader2 className="mr-1.5 h-4 w-4 animate-spin" />} Post job</Button>
      </div>
    </form>
  );
}

function NewHiringLink({ base, onMade }: { base: string; onMade: () => void }) {
  const [role, setRole] = useState('');
  const [source, setSource] = useState('');
  const [made, setMade] = useState('');
  const { busy, send } = useSend((d) => { setMade(d.link); onMade(); }, 'The link could not be made.');

  return (
    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); send(`${base}/hiring-links`, { role, source }); }}>
      <div className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
        <div className="space-y-2"><Label htmlFor="role">Job</Label><Input id="role" required maxLength={50} placeholder="rider" value={role} onChange={(e) => setRole(e.target.value)} /></div>
        <div className="space-y-2"><Label htmlFor="source">Where you will post it</Label><Input id="source" maxLength={40} placeholder="facebook" value={source} onChange={(e) => setSource(e.target.value)} /></div>
        <Button disabled={busy}>{busy ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Link2 className="mr-1.5 h-4 w-4" />} Make link</Button>
      </div>
      {made && <Made link={made}>Ready to post. Anybody with this link can apply.</Made>}
    </form>
  );
}

function NewJoiningLink({ base, onMade }: { base: string; onMade: () => void }) {
  const blank = { name: '', phone: '', role: '', join_date: '' };
  const [person, setPerson] = useState(blank);
  const [made, setMade] = useState<{ link: string; name: string } | null>(null);
  const { busy, send } = useSend((d) => { setMade({ link: d.link, name: person.name }); setPerson(blank); onMade(); }, 'The link could not be made.');
  const input = (key: keyof typeof blank, label: string, more: object = {}) => (
    <div className="space-y-2">
      <Label htmlFor={`join-${key}`}>{label}</Label>
      <Input id={`join-${key}`} value={person[key]} onChange={(e) => setPerson({ ...person, [key]: e.target.value })} {...more} />
    </div>
  );

  return (
    <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); send(`${base}/joining-links`, person); }}>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_1fr_auto] lg:items-end">
        {input('name', 'Full name', { required: true, maxLength: 150 })}
        {input('phone', 'Phone', { maxLength: 20, inputMode: 'tel' })}
        {input('role', 'Job', { required: true, maxLength: 50, placeholder: 'rider' })}
        {input('join_date', 'First day', { type: 'date' })}
        <Button disabled={busy}>{busy ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <UserPlus className="mr-1.5 h-4 w-4" />} Make link</Button>
      </div>
      {made && <Made link={made.link}>Give this only to {made.name}. It is shown once.</Made>}
    </form>
  );
}

function Connection({ state, base, mayAdd, onChange }: { state: State; base: string; mayAdd: boolean; onChange: () => void }) {
  const [code, setCode] = useState('');
  const mayConnect = mayAdd && state.can_connect;
  const maySetUp = mayAdd && state.can_set_up;

  return (
    <Card className="space-y-4 p-5">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="flex items-center gap-2 text-base font-semibold text-gray-900"><PlugZap className="h-4 w-4" /> Onboarding system</h2>
        <Badge variant={state.connected && !state.last_error ? 'default' : 'secondary'}>{!state.connected ? 'Not connected' : state.last_error ? 'Not answering' : 'Connected'}</Badge>
        {state.connected && <span className="text-xs text-gray-500">{state.site_url}{state.last_seen_at ? `, last heard from ${formatDate(state.last_seen_at)}` : ', not heard from yet'}</span>}
      </div>
      {state.last_error && <p className="text-sm text-amber-800">{state.last_error}</p>}

      {code && (
        <div className="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900">
          <p><strong>One step left.</strong> In the onboarding system, open Settings, Packrs accounting, and paste this code. It is shown once.</p>
          <CopyRow text={code} />
        </div>
      )}

      {maySetUp && <SetUp connected={state.connected} base={base} onDone={() => { setCode(''); onChange(); }} />}
      {mayConnect && <ByHand state={state} base={base} open={!maySetUp && !state.connected} onDone={(made) => { setCode(made); onChange(); }} />}
      {!mayConnect && !state.connected && <p className="text-sm text-gray-500">A company admin can connect it here.</p>}
    </Card>
  );
}

/** The sign-in for the onboarding system, and the connection with it. The password is sent on and not kept here. */
function SetUp({ connected, base, onDone }: { connected: boolean; base: string; onDone: () => void }) {
  const { user } = useAuth();
  const [email, setEmail] = useState(user?.email ?? '');
  const [password, setPassword] = useState('');
  const [again, setAgain] = useState('');
  const [pin, setPin] = useState('');
  const [made, setMade] = useState<{ sign_in: string; email: string } | null>(null);
  const { busy, send } = useSend((d) => { setMade(d); setPassword(''); setAgain(''); setPin(''); onDone(); }, 'That did not work. Try again in a minute.');
  const differ = again !== '' && again !== password;

  return (
    <>
      {made && (
        <div className="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900">
          <p><strong>Your sign-in is ready.</strong> Use {made.email} and the password you just chose.</p>
          <a className="tap-text inline-flex items-center font-medium underline underline-offset-2" href={made.sign_in} target="_blank" rel="noreferrer">Open the onboarding system</a>
        </div>
      )}
      <details open={!connected}>
        <summary className="cursor-pointer text-sm text-gray-600">{connected ? 'Set a new onboarding password' : 'Set it up'}</summary>
        <form className="mt-3 space-y-4" onSubmit={(e) => { e.preventDefault(); send(`${base}/set-up`, { email, password, pin }); }}>
          <p className="max-w-prose text-sm text-gray-500">
            {connected
              ? 'This changes the password for the email below and signs it out everywhere else.'
              : 'Choose what you will sign in to the onboarding system with. This makes that sign-in and connects the two systems.'}
          </p>
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="space-y-2">
              <Label htmlFor="onboarding-email">Email</Label>
              <Input id="onboarding-email" type="email" required autoComplete="off" value={email} onChange={(e) => setEmail(e.target.value)} />
            </div>
            <div className="space-y-2">
              <Label htmlFor="onboarding-password">New password, 8 or more letters or numbers</Label>
              <Input id="onboarding-password" type="password" required minLength={8} maxLength={72} autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} />
            </div>
            <div className="space-y-2">
              <Label htmlFor="onboarding-again">The same password again</Label>
              <Input id="onboarding-again" type="password" required autoComplete="new-password" aria-invalid={differ} value={again} onChange={(e) => setAgain(e.target.value)} />
              {differ && <p className="text-xs text-red-600" role="alert">The two passwords are not the same yet.</p>}
            </div>
          </div>
          <div className="flex flex-wrap items-end gap-3">
            <PinInput id="set-up-pin" value={pin} onChange={setPin} />
            <Button disabled={busy || pin.length < 4 || password.length < 8 || again !== password}>
              {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}{connected ? 'Set the new password' : 'Set up and connect'}
            </Button>
          </div>
        </form>
      </details>
    </>
  );
}

/** For an onboarding system somewhere else: a code to carry across. */
function ByHand({ state, base, open, onDone }: { state: State; base: string; open: boolean; onDone: (code: string) => void }) {
  const [site, setSite] = useState(state.site_url ?? '');
  const [pin, setPin] = useState('');
  const { busy, send } = useSend((d) => { setPin(''); onDone(d.code ?? ''); }, 'That did not work.');

  return (
    <details open={open}>
      <summary className="cursor-pointer text-sm text-gray-600">{state.connected ? 'Connect by hand or disconnect' : 'Connect by hand'}</summary>
      <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); send(`${base}/connect`, { site_url: site, pin }); }}>
        <div className="min-w-64 flex-1 space-y-2">
          <Label htmlFor="site">Its address, shown there under Settings, Packrs accounting</Label>
          <Input id="site" type="url" required placeholder="https://" value={site} onChange={(e) => setSite(e.target.value)} />
        </div>
        <PinInput id="by-hand-pin" value={pin} onChange={setPin} />
        <Button variant={state.can_set_up ? 'outline' : 'default'} disabled={busy || pin.length < 4}>Get a connection code</Button>
        {state.connected && (
          <Button type="button" variant="ghost" className="text-red-600 hover:text-red-700" disabled={busy}
            onClick={() => confirm('Disconnect the onboarding system? New forms wait there until you connect again.') && send(`${base}/disconnect`, {})}>
            Disconnect
          </Button>
        )}
      </form>
    </details>
  );
}

/** Their form. Nothing they wrote is asked for until the PIN is given, and it is let go of when this closes. */
function Review({ form, base, staffPage, onClose, onDone }: { form: Form; base: string; staffPage: string; onClose: () => void; onDone: () => void }) {
  const url = `${base}/forms/${form.id}`;
  const [pin, setPin] = useState('');
  const [seen, setSeen] = useState<Opened | null>(null);
  const [photos, setPhotos] = useState<Record<string, string>>({});
  const [note, setNote] = useState('');
  const [approved, setApproved] = useState(false);
  const [person, setPerson] = useState({
    name: form.name, position: positionOf(form.position), designation: form.designation ?? '', join_date: form.join_date ?? localToday(), salary: '',
  });
  const opened = useSend((d: Opened) => setSeen(d), 'The form could not be opened.');
  const decided = useSend((d: Form) => {
    onDone();
    if (d.status === 'approved') setApproved(true);
    else { toast.success('Turned down. What they wrote and their photos are deleted.'); onClose(); }
  }, 'That did not work.');

  useEffect(() => {
    if (!seen) return;
    let gone = false;
    const made: string[] = [];
    seen.files.forEach(async (f) => {
      try {
        const res = await api.post(`${url}/files/${f.kind}`, { pin }, { responseType: 'blob' });
        if (gone) return;
        const src = URL.createObjectURL(res.data);
        made.push(src);
        setPhotos((p) => ({ ...p, [f.kind]: src }));
      } catch {
        if (!gone) setPhotos((p) => ({ ...p, [f.kind]: '' }));
      }
    });
    return () => {
      gone = true;
      made.forEach((src) => URL.revokeObjectURL(src));
    };
    // The PIN is the one that opened it.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [seen, url]);

  const set = (key: keyof typeof person) => (e: { target: { value: string } }) => setPerson({ ...person, [key]: e.target.value });
  const look = (e: FormEvent) => { e.preventDefault(); opened.send(`${url}/open`, { pin }); };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{form.name}</DialogTitle>
          <DialogDescription>{approved ? 'They are on your staff list now.' : seen ? 'Check it against the photos, then decide.' : 'This form has ID, bank and family details, so it asks for your PIN.'}</DialogDescription>
        </DialogHeader>

        {approved ? (
          <div className="space-y-4 text-sm">
            <p>They have no app login yet. You can add one, and their working hours, on their staff record.</p>
            <div className="flex gap-2"><Button asChild><Link to={staffPage}>Open Staff &amp; Riders</Link></Button><Button variant="outline" onClick={onClose}>Close</Button></div>
          </div>
        ) : !seen ? (
          <form onSubmit={look} className="flex items-end gap-3"><PinInput value={pin} onChange={setPin} /><Button disabled={opened.busy || pin.length < 4}>Open the form</Button></form>
        ) : (
          <div className="space-y-6">
            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
              {Object.entries(seen.details).map(([k, v]) => <div key={k}><dt className="text-xs text-gray-500">{words(k)}</dt><dd className="break-words text-gray-900">{v}</dd></div>)}
            </dl>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
              {seen.files.map((f) => (
                <figure key={f.kind} className="text-xs text-gray-500">
                  {photos[f.kind] === undefined ? <div className="flex h-32 items-center justify-center rounded border">Loading…</div>
                    : photos[f.kind] === '' ? <div className="flex h-32 items-center justify-center rounded border">Could not load</div>
                    : f.type === 'application/pdf' ? <a href={photos[f.kind]} target="_blank" rel="noreferrer" className="flex h-32 items-center justify-center rounded border text-blue-700 underline">Open the PDF</a>
                    : <a href={photos[f.kind]} target="_blank" rel="noreferrer"><img src={photos[f.kind]} alt={words(f.kind)} className="h-32 w-full rounded border object-cover" /></a>}
                  <figcaption className="mt-1">{words(f.kind)}</figcaption>
                </figure>
              ))}
            </div>

            <form className="space-y-3 border-t pt-4" onSubmit={(e) => { e.preventDefault(); decided.send(`${url}/approve`, { ...person, salary: person.salary || null, pin }); }}>
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2"><Label htmlFor="r-name">Name on the staff list</Label><Input id="r-name" required value={person.name} onChange={set('name')} /></div>
                <div className="space-y-2">
                  <Label htmlFor="r-position">Role</Label>
                  <select id="r-position" className={field} value={person.position} onChange={set('position')}>{POSITIONS.map((p) => <option key={p}>{p}</option>)}</select>
                </div>
                <div className="space-y-2"><Label htmlFor="r-designation">Title, if any</Label><Input id="r-designation" value={person.designation} onChange={set('designation')} /></div>
                <div className="space-y-2"><Label htmlFor="r-join">First day</Label><Input id="r-join" type="date" required value={person.join_date} onChange={set('join_date')} /></div>
                <div className="space-y-2"><Label htmlFor="r-salary">Monthly salary, if set</Label><Input id="r-salary" type="number" min="0" step="any" value={person.salary} onChange={set('salary')} /></div>
              </div>
              <Button disabled={decided.busy}>Approve and add to staff</Button>
            </form>

            <details className="text-sm">
              <summary className="cursor-pointer text-red-700">Turn down instead</summary>
              <div className="mt-3 flex flex-wrap items-end gap-3">
                <div className="min-w-56 flex-1 space-y-2"><Label htmlFor="r-note">Why, for your own records</Label><Input id="r-note" maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></div>
                <Button variant="outline" className="text-red-700" disabled={decided.busy} onClick={() => confirm('Turn this form down? What they wrote and their photos are deleted for good.') && decided.send(`${url}/reject`, { note, pin })}>
                  Turn down and delete
                </Button>
              </div>
            </details>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
