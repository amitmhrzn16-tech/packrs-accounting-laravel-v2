/** Plain helpers for the New Vendors page, kept out of it so the wording can be tested. */

export type Mode = 'off' | 'practice' | 'live';
export type StepState = 'not started' | 'sending' | 'try again' | 'made' | 'linked' | 'would make' | 'would link' | 'needs a person';

export interface Step { state: StepState; note: string }

export interface NewVendor {
  id: string;
  shop: string;
  owner: string;
  phone: string;
  approved_by: string;
  created_at: string;
  state: 'approved' | 'trying again' | 'needs a person' | 'practised' | 'done';
  steps: Record<'accounting' | 'dms', Step>;
}

export const MODE_LINE: Record<Mode, string> = {
  off: 'Off. Nothing comes in from marketing.',
  practice: 'Practice. Shows what would be made, and makes nothing.',
  live: 'Live. A vendor approved in marketing is made here and in the DMS within a few minutes.',
};

const WORDS: Record<StepState, string> = {
  'not started': 'Not yet in', sending: 'Going into', 'try again': 'Trying again:', made: 'Made in', linked: 'Already in',
  'would make': 'Would be made in', 'would link': 'Already in', 'needs a person': 'Stopped at',
};

/** "Made in the DMS" */
export const stepLine = (where: 'accounting' | 'dms', step: Step) => `${WORDS[step.state]} ${where === 'dms' ? 'the DMS' : 'accounting'}`;

/** What needs somebody first, then the newest. */
export const inOrder = (rows: NewVendor[]) =>
  [...rows].sort((a, b) => Number(b.state === 'needs a person') - Number(a.state === 'needs a person') || b.created_at.localeCompare(a.created_at));

export const LIVE_QUESTION =
  'From now on, every vendor an admin approves in marketing is made here and in the DMS, where it also gets a sign-in. Switch it on?';
