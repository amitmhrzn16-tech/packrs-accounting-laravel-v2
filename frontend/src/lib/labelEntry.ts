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
  /** `tracking`: every parcel the DMS has for this label. */
  compared: { found: boolean; differs: string[]; tracking?: string[] } | null;
  /** null for a label that was posted again. */
  in_dms: InDms | null;
}

export type InDms = 'in' | 'differs' | 'missing' | 'unknown';

export interface ClientOffer {
  id: string;
  name: string;
  why: string;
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
  matched_by: 'app' | 'person' | null;
  match_why: string | null;
  offers: ClientOffer[] | null;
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

export const IN_DMS_LABELS: Record<InDms, string> = {
  in: 'In the DMS',
  differs: 'In the DMS, but not the same',
  missing: 'Not in the DMS',
  unknown: 'Not looked for yet',
};

/** Whether the label was entered, for every row. */
export function dmsLine(p: Pick<LabelParcel, 'in_dms' | 'compared' | 'state' | 'package_number' | 'client'>): string {
  if (p.in_dms === null) return '';
  if (p.in_dms === 'unknown') {
    return p.client ? 'Not looked for in the DMS yet' : 'Choose the DMS client, then it is looked for there';
  }
  if (p.in_dms === 'missing') return p.compared?.found === false ? 'The office never entered it' : 'Not in the DMS yet';
  const numbers = p.compared?.tracking ?? (p.package_number ? [p.package_number] : []);
  const times = numbers.length > 1 ? `In the DMS ${numbers.length} times` : 'In the DMS';
  const where = numbers.length > 0 ? `${times}: ${numbers.join(', ')}` : times;
  return p.in_dms === 'differs' ? `${where}, with another ${p.compared?.differs.join(' and ')}` : where;
}

/** "390 of 394 are in the DMS, 6 of them not the same. 4 aren't." */
export function dmsSummary(parcels: Pick<LabelParcel, 'in_dms'>[]): string {
  const n = (s: InDms) => parcels.filter((p) => p.in_dms === s).length;
  const [same, differs, missing, unknown] = [n('in'), n('differs'), n('missing'), n('unknown')];
  const looked = same + differs + missing;
  const waiting = unknown > 0 ? ` ${unknown} not looked for yet.` : '';
  if (looked === 0) return waiting.trim();
  const off = differs > 0 ? `, ${differs} of them not the same` : '';
  return `${same + differs} of ${looked} labels are in the DMS${off}. ${missing} not in it yet.${waiting}`;
}

/** The latest check, as it would go to Slack. Nothing in it was sent or changed. */
export interface LabelReport {
  made_at: string;
  messages: string[];
  changes: { name: string; number: string | null; from: string; to: string }[];
  texts: { client: string; text: string }[];
  open: (LabelParcel & { from_chat: boolean; note: string })[];
}

/** Slack's marks taken off, for showing a message on the page. */
export function slackPlain(message: string): string {
  return message
    .replace(/<[^|>]*\|([^>]*)>/g, '$1')
    .replace(/\*([^*\n]+)\*/g, '$1')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}

/** What to collect for a label that has to be typed in. */
export function codLine(p: Pick<LabelReport['open'][number], 'amount' | 'from_chat'>): string {
  if (p.amount === null) return 'No COD on the label';
  const amount = p.amount === 0 ? 'Paid' : `COD Rs ${p.amount.toLocaleString('en-IN')}`;
  return p.from_chat ? `${amount}, from the chat` : amount;
}

/** What to ask before the switch is moved to live. */
export function liveQuestion(p: Practice): string {
  return `${practiceLine(p)}\n\nFrom now on, labels read with certainty are entered in the DMS every half hour. Switch it on?`;
}
