import { useSyncExternalStore } from 'react';

/**
 * The reads the page on screen has asked for, and whether one of them failed.
 *
 * Most pages answer a failed read with a toast and then draw an empty list or a
 * row of zeros. The toast is gone in four seconds and the zeros stay, so a
 * figure that never arrived reads as a figure of nothing. Counting them here,
 * once, lets the layout say so on all sixty pages.
 */
export type Problem = 'offline' | 'server' | null;

interface State {
  /** False until the page's first reads are all back. */
  settled: boolean;
  problem: Problem;
}

/** Gap allowed between two reads, since many pages ask for the second after the first. */
const QUIET_MS = 150;
/** After this long, show what there is. */
const PATIENCE_MS = 8000;

let page = 0;
let waiting = 0;
let state: State = { settled: true, problem: null };
let quiet: ReturnType<typeof setTimeout> | undefined;
let patience: ReturnType<typeof setTimeout> | undefined;
const listeners = new Set<() => void>();

function set(next: Partial<State>) {
  if (Object.entries(next).every(([k, v]) => state[k as keyof State] === v)) return;
  state = { ...state, ...next };
  listeners.forEach((l) => l());
}

function settleWhenQuiet() {
  clearTimeout(quiet);
  quiet = setTimeout(() => {
    if (waiting === 0) set({ settled: true });
  }, QUIET_MS);
}

/** A different page, or the same one asked for again. */
export function startPage() {
  page += 1;
  waiting = 0;
  set({ settled: false, problem: null });
  settleWhenQuiet();
  clearTimeout(patience);
  patience = setTimeout(() => set({ settled: true }), PATIENCE_MS);
}

/** Call when a read goes out; call what it returns when the read ends. */
export function trackRead(): (problem?: Problem) => void {
  const mine = page;
  let done = false;
  waiting += 1;
  return (problem = null) => {
    // A read from a page already left says nothing about this one.
    if (done || mine !== page) return;
    done = true;
    waiting -= 1;
    if (problem) set({ problem });
    if (waiting === 0) settleWhenQuiet();
  };
}

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => void listeners.delete(l);
};

export const readPageLoads = () => state;

export function usePageLoads(): State {
  return useSyncExternalStore(subscribe, readPageLoads);
}
