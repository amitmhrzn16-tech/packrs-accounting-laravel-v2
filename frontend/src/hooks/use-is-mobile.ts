import { useEffect, useState } from 'react';

/**
 * True when the viewport is below the given breakpoint (default 1024px = Tailwind `lg`).
 * Used to switch the dashboard sidebar between a fixed rail (desktop) and an
 * off-canvas drawer (mobile).
 */
export function useIsMobile(breakpoint = 1024) {
  const [isMobile, setIsMobile] = useState(false);

  useEffect(() => {
    const mq = window.matchMedia(`(max-width: ${breakpoint - 1}px)`);
    const update = () => setIsMobile(mq.matches);
    update();
    mq.addEventListener('change', update);
    return () => mq.removeEventListener('change', update);
  }, [breakpoint]);

  return isMobile;
}
