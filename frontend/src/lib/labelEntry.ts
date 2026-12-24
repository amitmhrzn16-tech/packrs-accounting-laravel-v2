/** Plain helpers for the WhatsApp Labels page, kept out of it so the wording can be tested. */

export type Mode = 'off' | 'practice' | 'live';

export type LabelState =
  | 'new' | 'ready' | 'sending' | 'entered' | 'already' | 'staff' | 'repeat' | 'would' | 'done';

export interface LabelParcel {
  id: string;
  state: LabelState;
  reason: string | null;
  posted_at: string;
  group: string | null;
  client: string | null;
  bag: number;
  bags: number | null;
  customer_name: string | null;
  phone: string | null;
  second_phone: string | null;
  address: string | null;
  amount: number | null;
  side: 'inside' | 'outside' | null;
  town: string | null;
  delivery: 'home' | 'branch' | 'normal_branch' | null;
  package_number: string | null;
  compared: { found: boolean; differs: string[] } | null;
}

export interface LabelClient {
  id: string;
  chat_name: string | null;
  dms_vendor_id: string | null;
  dms_vendor_name: string | null;
  inside_by_packrs: boolean;
  outside_by_ncm: boolean;
  outside_delivery: 'home' | 'branch' | 'normal_branch' | null;
  charge: number | null;
  by_hand: boolean;
  labels?: number;
  photos?: number;
}

export interface Practice {
  checked: number;
  same: number;
  not_in_dms: number;
}

export const STATE_LABELS: Record<LabelState, string> = {
  staff: 'For staff',
  entered: 'Entered',
  already: 'In the DMS already',
  would: 'Would be entered',
  repeat: 'Same label again',
  ready: 'Waiting for its turn',
  sending: 'Being entered',
  new: 'Just read',
  done: 'Handled',
};

export const DELIVERY_LABELS = {
  home: 'Home delivery',
  branch: 'Branch delivery',
  normal_branch: 'Normal branch',
} as const;

/** "NCM to Pokhara, home delivery" */
export function wayLine(p: Pick<LabelParcel, 'side' | 'town' | 'delivery'>): string {
  if (p.side === 'inside') return 'Packrs, inside the valley';
  if (p.side !== 'outside') return '';
  const how = p.delivery ? `, ${DELIVERY_LABELS[p.delivery].toLowerCase()}` : '';
  return `NCM to ${p.town ?? 'a town'}${how}`;
}

/** What practice has shown so far. */
export function practiceLine(p: Practice): string {
  if (p.checked === 0) return 'Nothing to compare yet.';
  const missing = p.not_in_dms > 0 ? ` ${p.not_in_dms} never reached the DMS.` : '';
  return `${p.same} of ${p.checked} the same as the office entered (${Math.floor((p.same / p.checked) * 100)}%).${missing}`;
}

export function comparedLine(p: Pick<LabelParcel, 'compared'>): string {
  if (!p.compared) return 'Not in the DMS yet';
  if (!p.compared.found) return 'The office never entered it';
  return p.compared.differs.length === 0 ? 'Same as the office entered' : `The DMS has another ${p.compared.differs.join(' and ')}`;
}

/** What to ask before the switch is moved to live. */
export function liveQuestion(p: Practice): string {
  return `${practiceLine(p)}\n\nFrom now on, labels read with certainty are entered in the DMS every half hour. Switch it on?`;
}
