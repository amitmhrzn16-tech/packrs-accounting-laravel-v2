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
  kyc_state?: NewVendor['state'] | null;
  cod_days?: string[];
  has_bank?: boolean;
  steps: Record<'accounting' | 'dms', Step> & { kyc?: Step };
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

const KYC: Partial<Record<StepState, string>> = {
  'not started': 'KYC goes to the DMS after the vendor', sending: 'KYC on its way to the DMS', 'try again': 'KYC: trying again', made: 'KYC made in the DMS, verified',
  linked: 'KYC was in the DMS already', 'would make': 'KYC would be made in the DMS', 'would link': 'KYC is in the DMS already', 'needs a person': 'KYC stopped at the DMS',
};
export const kycLine = (step: Step) => KYC[step.state] ?? 'KYC';

/** "COD on Sunday and Wednesday. Bank account given." */
export function payLine(v: Pick<NewVendor, 'cod_days' | 'has_bank'>): string {
  const days = v.cod_days ?? [];
  const on = days.length > 1 ? `${days.slice(0, -1).join(', ')} and ${days[days.length - 1]}` : days[0];
  return [on && `COD on ${on}.`, v.has_bank && 'Bank account given.'].filter(Boolean).join(' ');
}

const stopped = (v: NewVendor) => v.state === 'needs a person' || v.kyc_state === 'needs a person';

/** What needs somebody first, then the newest. */
export const inOrder = (rows: NewVendor[]) =>
  [...rows].sort((a, b) => Number(stopped(b)) - Number(stopped(a)) || b.created_at.localeCompare(a.created_at));

export const LIVE_QUESTION =
  'From now on, every vendor an admin approves in marketing is made here and in the DMS, where it also gets a sign-in. Switch it on?';
