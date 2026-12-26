import { describe, expect, it } from 'vitest';
import { invoiceLine, liveQuestion, modeLine, paidAt, refundLine, refundOf, type OnlineOrders, type Payment, type Settings } from '../onlineOrders';

const none = { count: 0, amount: 0 };
const payments = (to_enter = none, waiting = none) => ({ ...none, sure: none, likely: none, nobody: none, from_statement: none, entered: none, to_enter, waiting }) as OnlineOrders['payments'];
const settings = (s: Partial<Settings>) => ({ mode: 'off', connected: true, ...s }) as Settings;

describe('online orders in words', () => {
  it('says how much goes in before it goes live', () => {
    expect(liveQuestion(payments({ count: 456, amount: 689675 }), '2026-12-01')).toMatch(/456 payments since 1 Dec, .*6,89,675.* as pending/);
    expect(liveQuestion(payments(), '2026-12-01')).toMatch(/^New payments are entered in Income from now on, as pending/);
  });

  it('leaves the payments with an open refund out of what goes in', () => {
    const q = liveQuestion(payments({ count: 10, amount: 5000 }, { count: 1, amount: 3000 }), '2026-12-01');
    expect(q).toMatch(/9 payments since 1 Dec, .*2,000/);
    expect(q).toMatch(/1 payment with a refund waits until you say how much/);
  });

  it('takes only a refund the customer paid for', () => {
    expect(refundOf('27,000', 30180)).toBe(27000);
    expect(refundOf('', 100)).toMatch(/how much/);
    expect(refundOf('abc', 100)).toMatch(/how much/);
    expect(refundOf('101', 100)).toMatch(/more than/);
  });

  it('says what a refund leaves as the sale', () => {
    const p = { amount: 3000, refund: 2700, refund_paid_on: null, sale_whole: false } as Payment;
    expect(refundLine(p)).toMatch(/2,700.* to pay back, .*300.* is the sale/);
    expect(refundLine({ ...p, refund: 3000 })).toMatch(/no sale/);
    expect(refundLine({ ...p, sale_whole: true })).toMatch(/stays whole/);
    expect(refundLine({ ...p, refund_paid_on: '2026-12-27' })).toMatch(/paid back on 27 Dec/);
  });

  it('says what each position does', () => {
    expect(modeLine(settings({ connected: false }))).toMatch(/Not connected/);
    expect(modeLine(settings({ mode: 'practice' }))).toMatch(/nothing is entered/);
    expect(modeLine(settings({ mode: 'live' }))).toMatch(/once, as pending/);
  });

  it('keeps Kathmandu time in any browser', () => {
    expect(paidAt('2026-12-08T00:05:00')).toBe('8 Dec, 12:05 AM');
    expect(paidAt('2026-12-08T15:30:00')).toBe('8 Dec, 3:30 PM');
  });

  it('says what an invoice holds', () => {
    const i = { number: '27157', orders: 1, cod: 10, first: '2026-12-01', last: '2026-12-01', paid: false, paid_by: null };
    expect(invoiceLine(i)).toBe('1 order, 1 Dec');
    expect(invoiceLine({ ...i, orders: 22, last: '2026-12-04' })).toBe('22 orders, 1 Dec to 4 Dec');
  });
});
