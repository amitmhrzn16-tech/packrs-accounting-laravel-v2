import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import api from '@/lib/api';
import { slotText, type Slot } from '@/lib/pickups';
import { formatDate } from '@/lib/utils';
import { Button } from '@/components/ui/button';

interface Day {
  vendor: string;
  day: string;
  open: boolean;
  answer: 'yes' | 'no' | 'unclear' | null;
  slots: Slot[];
}

const CHOICES: { label: string; answer: 'yes' | 'no'; slots: Slot[] }[] = [
  { label: 'Yes, morning', answer: 'yes', slots: ['morning'] },
  { label: 'Yes, afternoon', answer: 'yes', slots: ['afternoon'] },
  { label: 'Yes, both', answer: 'yes', slots: ['morning', 'afternoon'] },
  { label: 'No pickup today', answer: 'no', slots: [] },
];

/** A vendor's own page, opened from the link in their group. The same link works every day. */
export default function PickupAnswerPage() {
  const { key } = useParams<{ key: string }>();
  const [day, setDay] = useState<Day | null>(null);
  const [problem, setProblem] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => { ask(api.get(`/pickup-answer/${key}`, { _skipAuthRedirect: true } as never)); }, [key]);

  async function ask(request: Promise<{ data: Day }>) {
    try {
      setSaving(true);
      setProblem('');
      setDay((await request).data);
    } catch (err: any) {
      setProblem(err?.response?.data?.message || 'This page could not be loaded. Please try again.');
    } finally {
      setSaving(false);
    }
  }

  const said = day?.answer === 'yes' ? `Yes, ${slotText(day.slots)}` : day?.answer === 'no' ? 'No pickup today' : null;

  return (
    <main className="mx-auto flex min-h-screen max-w-sm flex-col justify-center gap-6 px-5 py-10">
      <p className="text-sm font-semibold">Packrs Courier</p>
      {day && (
        <>
          <div>
            <p className="break-words text-sm text-muted-foreground">{day.vendor}, {formatDate(day.day)}</p>
            <h1 className="mt-1 text-2xl font-bold">Do you have a pickup today?</h1>
          </div>
          {said && <p role="status" className="rounded-md border bg-card px-4 py-3 text-sm">Your answer: <span className="font-medium">{said}</span></p>}
          {day.open ? (
            <div className="grid gap-2">
              {CHOICES.map((c) => (
                <Button key={c.label} variant="outline" size="lg" className="h-12 sm:h-12" disabled={saving}
                  onClick={() => ask(api.post(`/pickup-answer/${key}`, { answer: c.answer, slots: c.slots }, { _skipAuthRedirect: true } as never))}>
                  {c.label}
                </Button>
              ))}
            </div>
          ) : (
            <p className="text-sm text-muted-foreground">Today is closed. Please write in your Packrs group or call the office.</p>
          )}
        </>
      )}
      {problem && <p role="alert" className="text-sm text-destructive">{problem}</p>}
      {!day && !problem && <p className="text-sm text-muted-foreground">Loading…</p>}
    </main>
  );
}
