import { Component, useLayoutEffect, useState, type ReactNode } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import { CloudOff } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { startPage, usePageLoads } from '@/lib/loads';

/** One page that breaks says so; the menu and every other page keep working. */
class PageGuard extends Component<{ children: ReactNode; onRetry: () => void }, { broken: boolean }> {
  state = { broken: false };

  static getDerivedStateFromError() {
    return { broken: true };
  }

  render() {
    if (!this.state.broken) return this.props.children;
    return (
      <div role="alert" className="mx-auto max-w-md py-16 text-center">
        <h1 className="text-lg font-semibold">This page couldn’t open</h1>
        <p className="mt-1 text-sm text-muted-foreground">
          Something in it broke while loading. Your other pages still work from the menu.
        </p>
        <Button className="mt-4" onClick={this.props.onRetry}>
          Load again
        </Button>
      </div>
    );
  }
}

/** The page for this address, with a line on top when part of it never arrived. */
export function PageOutlet() {
  const { pathname } = useLocation();
  const [attempt, setAttempt] = useState(0);
  const { settled, problem } = usePageLoads();

  // A layout effect, so it runs before the page's own effects send their reads.
  useLayoutEffect(startPage, [pathname, attempt]);

  return (
    <div aria-busy={!settled} data-settling={settled ? undefined : ''}>
      {problem && (
        <div
          role="alert"
          className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-amber-500/50 bg-amber-50 px-4 py-3 text-sm text-amber-900"
        >
          <CloudOff aria-hidden="true" className="h-4 w-4 shrink-0" />
          <p className="min-w-0 flex-1 basis-52">
            {problem === 'offline' ? 'No connection to the server.' : 'The server didn’t answer in full.'} Some figures or
            lists here may be missing or show zero.
          </p>
          <Button size="sm" variant="outline" onClick={() => setAttempt((n) => n + 1)}>
            Load again
          </Button>
        </div>
      )}
      <PageGuard key={`${pathname} ${attempt}`} onRetry={() => setAttempt((n) => n + 1)}>
        <Outlet />
      </PageGuard>
    </div>
  );
}
