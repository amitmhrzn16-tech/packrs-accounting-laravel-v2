import { useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';

/*
 * A small drawing in thin lines: a stack of parcels that lifts under the pointer.
 *
 * Drawn here from scratch, to the idea behind the Hairline skill: lines only, one
 * brighter line for what is nearest, a resting shape that already reads as the
 * thing, and nothing running while nobody looks. It says nothing the words beside
 * it don't, so it is hidden from screen readers.
 */
interface Parcel {
  x: number;
  y: number;
  z: number;
  w: number;
  d: number;
  h: number;
}

// Back to front, so a nearer parcel covers the one behind it.
const PARCELS: Parcel[] = [
  { x: 0, y: 0, z: 0, w: 46, d: 46, h: 30 },
  { x: 0, y: 0, z: 30, w: 34, d: 34, h: 24 },
  { x: 52, y: 0, z: 0, w: 34, d: 46, h: 20 },
  { x: 0, y: 52, z: 0, w: 46, d: 30, h: 38 },
  { x: 52, y: 52, z: 0, w: 30, d: 30, h: 26 },
];

const iso = (x: number, y: number, z: number) => [100 + (x - y) * 0.866, 66 + (x + y) * 0.5 - z];
const path = (...points: number[][]) => points.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join('');

function lines({ x, y, z, w, d, h }: Parcel) {
  const top = [iso(x, y, z + h), iso(x + w, y, z + h), iso(x + w, y + d, z + h), iso(x, y + d, z + h)];
  const low = [iso(x + w, y, z), iso(x + w, y + d, z), iso(x, y + d, z)];
  return {
    outline: `${path(top[0], top[1], low[0], low[1], low[2], top[3])}Z`,
    edges: `${path(top[1], top[2], top[3])}${path(top[2], low[1])}`,
    // The strip of tape that makes a box a parcel.
    tape: path(iso(x + w / 2, y, z + h), iso(x + w / 2, y + d, z + h), iso(x + w / 2, y + d, z + h - 8)),
    centre: iso(x + w / 2, y + d / 2, z + h),
  };
}

const SHAPES = PARCELS.map(lines);

/** `surface` is the colour behind the drawing; it hides the lines of what is behind. */
export function LineFigure({ className, surface = 'hsl(var(--card))' }: { className?: string; surface?: string }) {
  const svg = useRef<SVGSVGElement>(null);

  useEffect(() => {
    const el = svg.current;
    if (!el || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;

    const groups = Array.from(el.querySelectorAll<SVGGElement>('[data-parcel]'));
    const now = groups.map(() => 0);
    const goal = groups.map(() => 0);
    let frame = 0;

    // Runs until everything has settled, then stops.
    const step = () => {
      let moving = false;
      groups.forEach((g, i) => {
        now[i] += (goal[i] - now[i]) * 0.16;
        if (Math.abs(goal[i] - now[i]) > 0.05) moving = true;
        else now[i] = goal[i];
        g.style.transform = `translateY(${-now[i].toFixed(2)}px)`;
      });
      frame = moving ? requestAnimationFrame(step) : 0;
    };
    const run = () => {
      if (!frame) frame = requestAnimationFrame(step);
    };

    const move = (e: PointerEvent) => {
      const box = el.getBoundingClientRect();
      if (!box.width) return;
      const x = ((e.clientX - box.left) / box.width) * 200;
      const y = ((e.clientY - box.top) / box.height) * 150;
      let nearest = -1;
      let least = 60;
      SHAPES.forEach((s, i) => {
        // Measured to where the parcel rests, so it can't slip from under the pointer.
        const far = Math.hypot(x - s.centre[0], y - s.centre[1]);
        goal[i] = Math.max(0, 1 - far / 60) * 12;
        if (far < least) [nearest, least] = [i, far];
      });
      groups.forEach((g, i) => g.toggleAttribute('data-near', i === nearest));
      run();
    };
    const leave = () => {
      goal.fill(0);
      groups.forEach((g) => g.removeAttribute('data-near'));
      run();
    };

    el.addEventListener('pointermove', move);
    el.addEventListener('pointerdown', move);
    el.addEventListener('pointerleave', leave);
    return () => {
      cancelAnimationFrame(frame);
      el.removeEventListener('pointermove', move);
      el.removeEventListener('pointerdown', move);
      el.removeEventListener('pointerleave', leave);
    };
  }, []);

  return (
    <svg ref={svg} viewBox="0 0 200 150" fill="none" aria-hidden="true" className={cn('line-figure h-28 w-auto', className)}>
      {SHAPES.map((s, i) => (
        <g key={i} data-parcel="">
          <path d={s.outline} fill={surface} stroke="currentColor" strokeWidth={1} strokeLinejoin="round" />
          <path d={s.edges} stroke="currentColor" strokeWidth={1} strokeLinejoin="round" strokeLinecap="round" />
          <path d={s.tape} stroke="currentColor" strokeWidth={0.6} strokeLinejoin="round" opacity={0.6} />
        </g>
      ))}
    </svg>
  );
}
