---
name: packrs-design
description: How Packrs accounting looks and why. Read before adding or restyling a page, a shared part in frontend/src/components/ui, a colour, or a drawing.
---

# Packrs accounting: the look

People open this app to answer one question quickly: how much, is it settled, what do I do next. Everything below serves that.

## Rules

1. **One ink, one brand colour.** Text is ink or muted grey. Indigo (`primary`) is for the main button, links and where you are in the menu. Nothing else.
2. **Green, amber and red mean something.** Green: money in, or settled. Amber: somebody has to act. Red: money out, or wrong. Never use them, or any other colour, to decorate a card or tell two boxes apart.
3. **Lines, not boxes.** White panels sit on a faint canvas with a 1px border and no shadow. Inside a panel, split things with a line. No card inside a card.
4. **Figures lead.** A small grey label with a coloured mark beside it, then the figure in full. `StatCard` picks the mark from the title (`src/lib/figureKind.ts`), so money in, money out and what waits look the same on every page. A zero has no alarm colour. Never cut an amount short. Digits are tabular, and amounts line up on the right.
5. **Settled things are quiet.** `Badge` reads its own word: "approved" is plain text with a green dot, "pending" is filled amber, "rejected" is filled red. Pass the word and leave the colour alone.
6. **One main button for each screen.** The rest are outline or ghost.
7. **Phone first.** Touch targets are at least 40px (`tap` on a small icon button, `tap-text` on a text link), an icon button has an `aria-label`, fields use 16px text so the phone does not zoom in, and a table becomes a list of rows (`space-y-3 sm:hidden` with `rounded-lg border` rows, next to `hidden sm:block` for the table). A page never scrolls sideways.
8. **Every list has four faces.** Loading: `LoadingRows`. Empty: `EmptyState`, with one sentence on what fills it. Failed: the layout shows a line on top by itself when a read is lost (`src/lib/loads.ts`), so a missing figure is never taken for a zero. Broken: one page says so and the menu keeps working (`PageOutlet`).
9. **Motion only answers a touch.** Nothing moves by itself, and `prefers-reduced-motion` is respected.

## Where things are

- Colours and the shapes many pages share: `frontend/src/index.css`, `frontend/tailwind.config.ts`. Change a colour there, not in a page.
- Parts: `frontend/src/components/ui/`. Figures: `StatCard`. A grid that holds only `StatCard`s turns into one panel by itself.
- Drawing: `LineFigure`.

## Before a change is done

Open the page at 390 and 1280 wide with a long name, a big amount, an empty list and a failed read. Run `npm test` in `frontend`.

## Drawings

Thin lines on a flat surface, seen from one fixed angle. No fills, glow, gradients or words inside. One line may be brighter: the part nearest the pointer. The resting picture has to look finished, since that is what a phone shows. One drawing for each screen at most, and only on sign-in and empty lists, never beside figures.

## Where the ideas come from

- **Astryx** (Meta, MIT): roles for colours, quiet surfaces, state colours kept for states. Its parts need React 19 and StyleX, and this app is on React 18 with Tailwind, so none of its code is here.
- **Hairline** (lucasmarkes/hairline, MIT): the drawing rules above. `LineFigure` was drawn for this app.
- **ECC skills** (frontend-design-direction, make-interfaces-feel-better, MIT): the states above, text wrapping, press and focus feedback, touch sizes.
- **21st.dev**: a catalogue of React and Tailwind parts. It needs the owner's sign-in. Before using a part, check its licence, copy it into `components/ui` and give it these colours.

## Looks only

Restyling never changes a figure, a permission, the PIN lock or what a button does.
