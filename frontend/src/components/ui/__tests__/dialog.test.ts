import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

import { describe, expect, it } from 'vitest';

/**
 * The dialog's grid column stays capped at 0.
 *
 * A bare `grid` gives the dialog one implicitly-sized `auto` column, and an
 * auto track is never narrower than its content's min-content width. The
 * dialog's own `max-w-lg` does not constrain it: the box stops at 32rem while
 * the track keeps growing, so content paints outside the panel, across the
 * backdrop and the page behind it — and everything right-aligned goes with it,
 * buttons included.
 *
 * One unbreakable string is enough. A phone's photo filename pushed the
 * expense-voucher check dialog 189px past its own edge, measured in Chromium
 * against this app's built CSS. `grid-cols-[minmax(0,1fr)]` lets the column
 * shrink to the dialog, and the filename's `truncate` then ellipsises inside it.
 *
 * This is a string guard, not a layout test: it catches the class being
 * dropped in a refactor, which is the realistic way this comes back. It cannot
 * prove the layout, because jsdom does not lay anything out and the browser
 * that measured it is not on the CI runner. The measurement lives in the
 * commit that made this change.
 */
describe('DialogContent', () => {
  const source = readFileSync(
    fileURLToPath(new URL('../dialog.tsx', import.meta.url)),
    'utf8',
  );

  it('caps its grid column so long content cannot widen the track', () => {
    expect(source).toContain('grid-cols-[minmax(0,1fr)]');
  });

  /*
   * The cap only matters because the dialog is a grid. If it ever stops being
   * one the class above is dead weight and this test is lying about why it is
   * there, so the two are checked together.
   */
  it('is still the grid the cap is for', () => {
    expect(source).toMatch(/z-50 grid w-full max-w-lg grid-cols-\[minmax\(0,1fr\)\]/);
  });
});
