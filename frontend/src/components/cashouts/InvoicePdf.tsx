import { useEffect, useState } from 'react';
import { ExternalLink } from 'lucide-react';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';

/** One invoice as the DMS prints it. Fetched when it is opened, and kept nowhere. */
export function InvoicePdf({ companyId, number }: { companyId: string; number: string }) {
  const [src, setSrc] = useState('');
  const [problem, setProblem] = useState('');
  const [again, setAgain] = useState(0);

  useEffect(() => {
    let gone = false;
    let made = '';
    setSrc('');
    setProblem('');
    api.get(`/companies/${companyId}/cashout-invoices/${number}/pdf`, { responseType: 'blob' })
      .then((res) => {
        if (gone) return;
        made = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        setSrc(made);
      })
      .catch(async (err) => {
        // The answer was asked for as a file, so its message comes as one too.
        let words = 'The invoice could not be opened.';
        try { words = JSON.parse(await err.response.data.text()).message || words; } catch { /* keep ours */ }
        if (!gone) setProblem(words);
      });
    return () => {
      gone = true;
      if (made) URL.revokeObjectURL(made);
    };
  }, [companyId, number, again]);

  if (problem) {
    return (
      <div className="space-y-3 rounded-md border px-4 py-8 text-center text-sm">
        <p>{problem}</p>
        <Button type="button" variant="outline" size="sm" onClick={() => setAgain((x) => x + 1)}>Try again</Button>
      </div>
    );
  }
  if (!src) {
    return <div className="flex h-24 animate-pulse items-center justify-center rounded-md border bg-muted text-sm text-muted-foreground lg:h-[60vh]">Getting invoice {number} from the DMS</div>;
  }

  return (
    <div className="space-y-2">
      {/* A phone's browser shows nothing for a PDF inside a page, so there it opens on its own. */}
      <iframe title={`Invoice ${number}`} src={src} className="hidden h-[60vh] w-full rounded-md border lg:block" />
      <Button asChild variant="outline" className="w-full lg:w-auto">
        <a href={src} target="_blank" rel="noreferrer"><ExternalLink className="mr-2 h-4 w-4" /> Open invoice {number}</a>
      </Button>
    </div>
  );
}
