/**
 * Where a difference is, in plain words.
 *
 * Every check compares two places on the money's way, so the place is always
 * known. Why it differs often is not. So what the records show stands apart
 * from what it can be, and where they show nothing this says so.
 */
import { dailyCashAddress } from './dailyCashLink';
import { days, shortDate, type Check, type CheckName, type Gap } from './moneyCheck';
import { formatCurrency } from './utils';

/** The two places each check compares, in the order the money moves. */
export const PLACES: Record<CheckName, [string, string]> = {
  handover: ['DMS', "Rider's entry"],
  fonepay: ["Rider's entry", 'Fonepay'],
  settled: ['Fonepay', 'Bank'],
  transfer: ['Cash or wallet', 'Bank'],
  cashout: ['Cashout', 'Bank'],
  payout: ['CorporatePAY', 'Bank'],
};

const ORDER = Object.keys(PLACES) as CheckName[];

/** A page a person can open, if they may see it. */
export interface PageLink { to: string; label: string; feature: string }

const PAGES = {
  riders: { to: 'rider-cod-check', label: 'Rider COD Check', feature: 'rider_cod_check' },
  daily: { to: 'daily-cash', label: 'Daily Cash', feature: 'daily_cash' },
  bank: { to: 'bank-recon', label: 'Bank Reconciliation', feature: 'bank_recon' },
  contra: { to: 'contra', label: 'Contra Entries', feature: 'contra' },
  cashout: { to: 'cod-cashout', label: 'COD Cashout', feature: 'cod_cashout' },
} satisfies Record<string, PageLink>;

export interface End { name: string; says: string }

export interface Where {
  /** What each of the two places says. */
  ends: [End, End];
  /** What does not match, in one line. */
  wrong: string;
  /** What the records show about the reason. Empty when they show nothing. */
  shows: string[];
  /** What it can be. Never said as a fact. */
  causes: string[];
  first: string;
  page: PageLink;
}

const rs = (n: number) => formatCurrency(Math.abs(n));
const list = (some: string[]) => (some.length < 2 ? some[0] ?? '' : `${some.slice(0, -1).join(', ')} and ${some[some.length - 1]}`);

/** 5,400 and 4,500: two digits that changed places. */
export function digitsSwapped(a: number, b: number): boolean {
  const [x, y] = [Math.round(a).toString(), Math.round(b).toString()];
  if (x.length !== y.length || Math.abs(a - Math.round(a)) > 0.001 || Math.abs(b - Math.round(b)) > 0.001) return false;
  const off = [...x].flatMap((d, i) => (d === y[i] ? [] : [i]));
  return off.length === 2 && off[1] === off[0] + 1 && x[off[0]] === y[off[1]] && x[off[1]] === y[off[0]];
}

const apart = (a: string, b: string) => Math.abs(Date.parse(a) - Date.parse(b)) / 86_400_000;

/** Another line on the list that this one may belong with: the same money, the other way. */
function other(g: Gap, all: Gap[]): string | null {
  if (g.difference === 0) return null;
  const fits = all.filter((o) => o.id !== g.id && o.kind === g.kind && Math.abs(o.difference + g.difference) <= (g.kind === 'cashout' ? 12.01 : 1));
  const same = fits.filter((o) => (g.staff_id ? o.staff_id === g.staff_id : o.subject === g.subject));
  if (same.length === 1) {
    return `${g.subject} also has ${rs(same[0].difference)} ${same[0].difference > 0 ? 'extra' : 'missing'} on ${shortDate(same[0].date)}. These two can be the same money.`;
  }
  // The same sum on two people is only worth saying when it is close by and there is just one.
  const near = fits.filter((o) => apart(o.date, g.date) <= 3);
  return same.length === 0 && near.length === 1 && (g.kind === 'handover' || g.kind === 'cashout')
    ? `${near[0].subject} has ${g.kind === 'cashout' ? 'about ' : ''}the same amount ${near[0].difference > 0 ? 'extra' : 'missing'} on ${shortDate(near[0].date)}. One of them can be under the wrong name.`
    : null;
}

/** What the records show, for a rider's cash. */
function riderFacts(g: Gap): string[] {
  const { same_parcels: same = [], no_cash, rejected = [], twice = [], not_linked, pending } = g.detail;
  const parcels = (n: string[]) => `${n.length > 1 ? 'Parcels' : 'Parcel'} ${list(n)}`;
  return [
    not_linked && 'This DMS name is not linked to a staff member. So the check cannot find the entries of this rider.',
    same.length === 1 && `${parcels(same)} has a COD of ${rs(g.difference)}. This is the same as the missing amount.`,
    same.length > 1 && `${parcels(same)} each have a COD of ${rs(g.difference)}. This is the same as the missing amount.`,
    no_cash && `${parcels(no_cash.numbers)} ${no_cash.numbers.length > 1 ? 'are' : 'is'} marked ${no_cash.group} in the DMS, for the same amount as the extra money.`,
    ...rejected.map((r) => `An entry of ${rs(r.amount)} on ${shortDate(r.date)} was rejected, so it does not count.`),
    twice.length > 0 && `The same rider has another entry of the same amount on ${days(twice)}.`,
    pending && 'The entry is still pending. The check already counts it.',
  ].filter((x): x is string => typeof x === 'string');
}

/** The place, the mismatch, what can cause it and where to look first. */
export function where(g: Gap, all: Gap[] = []): Where {
  const { arrived = [g.date], dates = [g.date], entry_dates = [g.date], parcels, reference, number, from, marked_paid } = g.detail;
  const [a, b] = PLACES[g.kind];
  const ends = (one: string, two: string): [End, End] => [{ name: g.kind === 'transfer' && from ? `${from[0].toUpperCase()}${from.slice(1)}` : a, says: one }, { name: b, says: two }];
  const less = g.difference < 0;
  const counted = parcels ? `, ${parcels} ${parcels === 1 ? 'parcel' : 'parcels'}` : '';
  const shows = [
    ...(g.kind === 'handover' ? riderFacts(g) : []),
    ['short', 'over', 'differs'].includes(g.what) && digitsSwapped(g.expected, g.found) ? 'The two amounts have the same digits, with two of them the other way round. It looks like a typing mistake.' : null,
    other(g, all),
  ].filter((x): x is string => x !== null);
  // Daily Cash opens on this rider and day.
  const daily: PageLink = { ...PAGES.daily, to: dailyCashAddress(g) };
  const say = (w: Omit<Where, 'shows'> & { shows?: string[] }): Where => ({ ...w, shows: [...(w.shows ?? []), ...shows] });

  switch (`${g.kind}:${g.what}`) {
    case 'handover:no_entry':
      return say({
        ends: ends(`${rs(g.expected)}${counted}`, 'No entry'),
        wrong: `The DMS says the rider delivered ${rs(g.expected)}. The rider has no entry for it.`,
        causes: ['The rider did not hand in the money yet.', 'The rider gave the money, but nobody made the entry.', 'The entry is under another rider or a date far away.'],
        first: `Open Rider COD Check for ${days(dates)} and ask the rider about this day.`,
        page: PAGES.riders,
      });
    case 'handover:no_delivery':
      return say({
        ends: ends('No delivery', rs(g.found)),
        wrong: `The rider entered ${rs(g.found)}. The DMS has no delivery for it.`,
        causes: ['The entry has the wrong date, or was typed two times.', 'The parcels are under another rider in the DMS.', 'The parcels are not marked delivered in the DMS.'],
        first: `Open Rider COD Check for ${days(entry_dates)} and see which parcels this entry is for.`,
        page: PAGES.riders,
      });
    case 'handover:short':
    case 'handover:over':
      return say({
        ends: ends(`${rs(g.expected)}${counted}`, rs(g.found)),
        wrong: `The entry is ${rs(g.difference)} ${less ? 'less' : 'more'} than the DMS.`,
        causes: less
          ? ['The rider gave less money than the parcels.', 'The customer paid less, or paid online, and the DMS was not changed.', 'The amount was typed wrong in the entry.']
          : ['The rider also gave money for another day.', 'A delivered parcel is not marked delivered in the DMS.', 'The amount was typed wrong in the entry.'],
        first: `Open Rider COD Check for ${days(dates)} and compare the parcels with the entry one by one.`,
        page: PAGES.riders,
      });
    case 'fonepay:not_arrived':
      return say({
        ends: ends(rs(g.expected), 'No payment'),
        wrong: `The rider entered ${rs(g.expected)} as Fonepay. No payment for it came, from the day before to four days after.`,
        causes: ['The rider did not send the payment yet.', 'It was cash, but was typed in the Fonepay box.', 'It was paid to another QR or account.', 'It was paid for a different amount, without the name of the rider.'],
        first: 'Ask the rider for the payment screenshot. Check the date, the amount and the name on the QR.',
        page: daily,
      });
    case 'fonepay:swapped':
      return say({
        ends: ends('Typed as cash', `Came on ${days(arrived)}`),
        wrong: 'The amount typed as cash came by Fonepay. No money is missing. The mistake is in the entry.',
        shows: ['A Fonepay payment for the cash amount came, with the name of this rider.'],
        causes: ['Cash and Fonepay were typed in the wrong boxes.'],
        first: `Open the entry of ${shortDate(g.date)} and check the two boxes.`,
        page: daily,
      });
    case 'fonepay:short':
    case 'fonepay:over':
      return say({
        ends: ends(rs(g.expected), rs(g.found)),
        wrong: `The payment that came is ${rs(g.difference)} ${less ? 'less' : 'more'} than the entry. The bank fee is already counted.`,
        causes: ['The amount was typed wrong in the entry.', less ? 'The rider sent less, or sent the rest under another name.' : 'The rider also paid for another day.'],
        first: `Compare the entry of ${shortDate(g.date)} with the payment screenshot.`,
        page: daily,
      });
    case 'fonepay:no_entry':
      return say({
        ends: ends('No Fonepay entry', rs(g.found)),
        wrong: `A payment of ${rs(g.found)} came with the name of this rider. No entry has it.`,
        causes: ['The rider did not enter it as Fonepay.', 'The entry has a different date or amount.', 'The payment was for something else.'],
        first: `Ask the rider what the payment on ${days(arrived)} was for.`,
        page: daily,
      });
    case 'settled:not_in_bank':
      return say({
        ends: ends(rs(g.expected), 'Not on the statement'),
        wrong: `Fonepay says it got ${rs(g.expected)}. The bank statement for these days does not show it.`,
        causes: ['The bank put it in late.', 'It went to another bank account. The check looks at one account for Fonepay.', 'Fonepay gave the money back to the payer.'],
        first: `Look for ${number ? `Fonepay number ${number}` : 'the payment'} on the bank statement. If it is not there, ask the bank.`,
        page: PAGES.bank,
      });
    case 'settled:short':
    case 'settled:over':
      return say({
        ends: ends(rs(g.expected), rs(g.found)),
        wrong: `The bank got ${rs(g.difference)} ${less ? 'less' : 'more'} than Fonepay says. The usual fee of Rs 5 is already counted.`,
        causes: ['The bank took a different fee.', 'The line on the statement is for another payment with a number like this one.'],
        first: `Compare ${number ? `Fonepay number ${number}` : 'the payment'} with its line on the bank statement of ${days(arrived)}.`,
        page: PAGES.bank,
      });
    case 'transfer:not_in_bank':
      return say({
        ends: ends(rs(g.expected), 'Not on the statement'),
        wrong: `The books say ${rs(g.expected)} went to the bank. The bank statement does not show it.`,
        causes: ['The money was put in the bank some days later, or not yet.', 'It went to another bank account.', 'The date or the amount was typed wrong, or the transfer was entered two times.'],
        first: `Find the deposit slip for ${shortDate(g.date)}. Then compare it with the transfer.`,
        page: PAGES.contra,
      });
    case 'cashout:paid_twice':
      return say({
        ends: ends('Already paid', `${rs(g.found)} again`),
        wrong: `The bank shows one more payment of ${rs(g.found)} for a settlement that was already paid.`,
        shows: g.detail.arrived?.length ? [`The bank also shows a payment for ${reference ? `settlement ${reference}` : 'this settlement'} on ${days(arrived)}.`] : [],
        causes: ['The vendor was paid two times.', 'The second payment was for another settlement, but has the number of this one.'],
        first: `Open both payments on the bank statement and compare the settlement numbers. Then ask the vendor.`,
        page: PAGES.bank,
      });
    case 'cashout:differs':
      return say({
        ends: ends(rs(g.expected), rs(g.found)),
        wrong: `The bank paid ${rs(g.difference)} ${less ? 'less' : 'more'} than the cashout.`,
        causes: ['The amount was typed wrong in the cashout or in the bank.', 'The charges were changed after the payment.', 'The payment was for more than one settlement.'],
        first: `Open cashout ${reference ?? ''} and compare its amount with the bank statement.`.replace('  ', ' '),
        page: PAGES.cashout,
      });
    case 'cashout:not_paid':
      return say({
        ends: ends('Marked paid', 'Not on the statement'),
        wrong: `The cashout of ${rs(g.expected)} is marked paid. The bank statement does not show the payment.`,
        causes: ['It was marked paid before the money was sent.', 'It was paid in cash or from another account.', 'It was paid with another settlement number, or none.'],
        first: `Look for ${g.subject} and ${rs(g.expected)} on the bank statement. If it is not there, ask who marked it paid.`,
        page: PAGES.cashout,
      });
    case 'payout:failed':
      return say({
        ends: ends('Failed', 'No payment'),
        wrong: `The bank did not send ${rs(g.expected)}. Nothing shows that it was sent again.`,
        shows: marked_paid ? ['The cashout is marked paid, but this payment failed. So the vendor may still be waiting.'] : [],
        causes: ['The mail does not give the reason. A wrong account number or name is one thing to check.'],
        first: 'Open the failed payment in CorporatePAY and read the reason there. Check it was not paid another way before you send it again.',
        page: PAGES.cashout,
      });
    case 'payout:not_in_bank':
      return say({
        ends: ends(`${rs(g.expected)} started`, 'Not on the statement'),
        wrong: `A payment of ${rs(g.expected)} was started. It did not leave the bank in five days.`,
        causes: ['The second person did not approve it.', 'It was cancelled in CorporatePAY.', 'It left from an account whose statement is not here.'],
        first: `Open CorporatePAY and see the status of the payment of ${shortDate(g.date)}.`,
        page: PAGES.bank,
      });
    default:
      return say({
        ends: ends(rs(g.expected), rs(g.found)),
        wrong: `The two do not match. The difference is ${rs(g.difference)}.`,
        causes: [], first: `Compare the two on ${shortDate(g.date)}.`, page: PAGES.bank,
      });
  }
}

/** One line on top: how many, and which place has the most. Null when there is nothing to look at. */
export function whereMost(checks: Check[]): string | null {
  const total = checks.reduce((n, c) => n + c.open, 0);
  if (total === 0) return null;
  const most = Math.max(...checks.map((c) => c.open));
  const at = ORDER.filter((k) => checks.some((c) => c.name === k && c.open === most)).map((k) => PLACES[k].join(' and '));
  if (total === 1) return `The one difference is between ${at[0]}.`;
  if (at.length > 1) return `${total} differences, in ${checks.filter((c) => c.open > 0).length} places.`;
  return most === total ? `All ${total} differences are between ${at[0]}.` : `${most} of ${total} differences are between ${at[0]}.`;
}
