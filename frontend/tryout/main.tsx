import { useEffect, useReducer, useState } from 'react';
import ReactDOM from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { Check, Menu } from 'lucide-react';
import { Toaster } from 'sonner';
import RiderPickupsPage from '@/pages/rider/RiderPickupsPage';
import PickupsPage from '@/pages/dashboard/companies/PickupsPage';
import PickupAnswerPage from '@/pages/PickupAnswerPage';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import '@/index.css';
import { COMPANY, db, onChange, phone, reset, restore, setAway } from './server';

type View = 'rider' | 'office' | 'dms';
const hot = (window as any).claude?.hot;

function Tryout() {
  const [view, setView] = useState<View>('rider');
  const [who, setWho] = useState('asha');
  const [shop, setShop] = useState('bags');
  const [riderKey, freshRider] = useReducer((n: number) => n + 1, 0);
  const [officeKey, freshOffice] = useReducer((n: number) => n + 1, 0);
  const [, draw] = useReducer((n: number) => n + 1, 0);
  phone.rider = who;

  // Each side reads again when something changed on another one.
  useEffect(() => onChange((side) => {
    if (side !== 'rider') freshRider();
    if (side !== 'office') freshOffice();
    draw();
  }), []);

  const done = db.flags;
  const steps: [string, boolean | undefined][] = [
    ['As Asha, type the parcels for Sample Shoes and tap Picked up.', done.picked],
    ['Change a number and tap Picked up again. Asha can correct it until the office checks it.', done.corrected],
    ['For Test Toys, write "shop was closed" and tap Could not pick up.', done.missed],
    ['In the office, press Check on Sample Shoes. Asha can no longer change it.', done.checked],
    ['See the line that would go into the DMS.', done.dms],
    ['Press Start again, then Mark Asha away. Her shops go to their backups, Bina and Chet.', done.away],
  ];
  const tab = (v: View, label: string) => (
    <button type="button" role="tab" aria-selected={view === v} onClick={() => setView(v)}
      className={cn('min-h-11 flex-1 rounded-md px-2 text-sm font-medium', view === v ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground')}>{label}</button>
  );
  const pill = (on: boolean) => cn('min-h-10 rounded-md border px-3 text-sm', on ? 'border-primary bg-primary/10 font-medium text-primary' : 'bg-card text-foreground');

  return (
    <div className="mx-auto max-w-[1440px] space-y-5 px-4 py-5 lg:px-6">
      <header className="space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="min-w-0">
            <p className="text-xl font-bold">Vendor pickups: test both sides</p>
            <p className="text-sm text-muted-foreground">All names are made up. Nothing is saved, sent or written in the real DMS.</p>
          </div>
          <div className="flex flex-wrap gap-2">
            {db.riders.slice(0, 1).map((r) => (
              <Button key={r.id} variant="outline" onClick={() => setAway(r.id, !r.away)}>{r.away ? `${r.name} is back` : `Mark ${r.name} away`}</Button>
            ))}
            <Button variant="outline" onClick={() => { setWho('asha'); reset(); }}>Start again</Button>
          </div>
        </div>
        <details className="rounded-lg border bg-card px-4 py-3 text-sm" open={window.innerWidth >= 1024}>
          <summary className="cursor-pointer font-medium">What to try ({steps.filter((s) => s[1]).length} of {steps.length} done)</summary>
          <ol className="mt-2 grid gap-x-8 gap-y-1.5 lg:grid-cols-2">
            {steps.map(([text, ok], i) => (
              <li key={text} className="flex gap-2">
                <span className={cn('w-5 shrink-0', ok ? 'text-emerald-600' : 'text-muted-foreground')}>{ok ? <Check aria-label="Done" className="mt-0.5 h-4 w-4" /> : `${i + 1}.`}</span>
                <span className={ok ? 'text-muted-foreground' : ''}>{text}</span>
              </li>
            ))}
          </ol>
        </details>
        <div role="tablist" className="flex gap-1 rounded-lg bg-muted p-1 lg:hidden">{tab('rider', 'Rider')}{tab('office', 'Office')}{tab('dms', `DMS (${db.dms.length})`)}</div>
      </header>

      <div className="lg:grid lg:grid-cols-[360px_minmax(0,1fr)] lg:items-start lg:gap-6">
        <div className="space-y-5">
          <section aria-label="Rider's phone" className={cn('space-y-3', view !== 'rider' && 'hidden lg:block')}>
            <div className="flex flex-wrap items-center gap-2" aria-label="Whose phone">
              {db.riders.map((r) => <button type="button" key={r.id} aria-pressed={who === r.id} className={pill(who === r.id)} onClick={() => setWho(r.id)}>{r.name}{r.away && ' (away)'}</button>)}
              <button type="button" aria-pressed={who === 'vendor'} className={pill(who === 'vendor')} onClick={() => setWho('vendor')}>A vendor</button>
            </div>
            <div className="overflow-hidden rounded-2xl border bg-canvas">
              {who === 'vendor' ? (
                <>
                  <div className="border-b bg-card p-3">
                    <select aria-label="Vendor" value={shop} onChange={(e) => setShop(e.target.value)} className="h-10 w-full rounded-md border bg-card px-2 text-base">
                      {db.vendors.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
                    </select>
                  </div>
                  <div className="[&_main]:min-h-0">
                    <MemoryRouter key={`${shop}-${riderKey}`} initialEntries={[`/p/${shop}`]}><Routes><Route path="/p/:key" element={<PickupAnswerPage />} /></Routes></MemoryRouter>
                  </div>
                </>
              ) : (
                <>
                  <div className="flex items-center gap-2 border-b bg-card px-4 py-3">
                    <Menu aria-hidden className="h-5 w-5 text-muted-foreground" />
                    <div className="min-w-0"><p className="text-sm font-semibold">Rider Portal</p><p className="text-xs text-muted-foreground">{db.riders.find((r) => r.id === who)?.name}</p></div>
                  </div>
                  <div className="p-4"><RiderPickupsPage key={`${who}-${riderKey}`} /></div>
                </>
              )}
            </div>
          </section>
          <section aria-label="DMS" className={cn('rounded-lg border bg-card p-4', view !== 'dms' && 'hidden lg:block')}>
            <h2 className="text-base font-semibold">Vendor Pickup in the DMS</h2>
            <p className="text-sm text-muted-foreground">
              {db.settings.dms_mode === 'off' ? 'This is off in the office\'s Settings, so nothing goes here.'
                : db.settings.dms_mode === 'practice' ? 'Practice: what would be written, and nothing is.' : 'What is written in this sample list.'}
            </p>
            {db.dms.length === 0 && <p className="mt-3 text-sm">No pickup has been checked by the office yet.</p>}
            <ul className="mt-1 divide-y">
              {db.dms.map((r) => (
                <li key={r.id} data-dms={r.id} className="py-3 text-sm">
                  <p className="font-medium">{r.vendor}</p>
                  <p className="text-muted-foreground"><span className="inline-block first-letter:uppercase">{r.slot}</span>, {r.rider}</p>
                  <p>{r.inside} inside, {r.outside} outside the valley</p>
                  <p className="text-xs text-muted-foreground">{r.written ? 'Written' : 'Would be written'}</p>
                </li>
              ))}
            </ul>
          </section>
        </div>
        <section aria-label="Office" className={cn('min-w-0', view !== 'office' && 'hidden lg:block')}>
          <MemoryRouter key={officeKey} initialEntries={[`/c/${COMPANY}/pickups`]}><Routes><Route path="/c/:companyId/pickups" element={<PickupsPage />} /></Routes></MemoryRouter>
        </section>
      </div>
      <p className="text-xs text-muted-foreground">
        These are the app's own screens. In the app, a side that is already open shows the other's change once its page is opened again, and the DMS step runs every ten minutes.
      </p>
      <Toaster position="top-right" richColors />
    </div>
  );
}

function start(old: any) {
  if (old?.db?.pickups) restore(old.db);
  ReactDOM.createRoot(document.getElementById('root')!).render(<Tryout />);
}
hot?.snapshot?.(() => ({ db }));
hot?.ready ? hot.ready(start) : start(hot?.data);
