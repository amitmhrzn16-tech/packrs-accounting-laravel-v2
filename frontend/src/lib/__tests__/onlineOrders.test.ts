import { describe, expect, it } from 'vitest';
import { invoiceLine, liveQuestion, modeLine, paidAt, type OnlineOrders, type Settings } from '../onlineOrders';

const none = { count: 0, amount: 0 };
const payments = (to_enter = none) => ({ ...none, sure: none, likely: none, nobody: none, from_statement: none, entered: none, to_enter }) as OnlineOrders['payments'];
const settings = (s: Partial<Settings>) => ({ mode: 'off', connected: true, ...s }) as Settings;

describe('online orders in words', () => {
  it('says how much goes in before it goes live', () => {
    expect(liveQuestion(payments({ count: 456, amount: 689675 }), '2026-12-01')).toMatch(/456 payments since 1 Dec, .*6,89,675.* as pending/);
    expect(liveQuestion(payments(), '2026-12-01')).toMatch(/^New payments are entered in Income from now on, as pending/);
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
