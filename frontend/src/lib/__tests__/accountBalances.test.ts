import { describe, expect, it } from 'vitest';
import { bankGap, inOrder, totalBalance, type AccountBalance } from '../accountBalances';

const account = (label: string, balance: number, bank?: number): AccountBalance => ({
  key: label.toLowerCase(),
  label,
  balance,
  bank: bank === undefined ? null : { balance: bank, date: '2026-12-01' },
});

describe('account balances', () => {
  it('says how far the books are from the bank', () => {
    expect(bankGap(account('Cash', 100))).toBeNull();
    expect(bankGap(account('First', 100, 100.4))).toBe(0);
    expect(bankGap(account('First', 100, 350.25))).toBe(250.25);
    expect(bankGap(account('First', 100, -50))).toBe(-150);
  });

  it('adds up without losing paisa', () => {
    expect(totalBalance([account('A', 0.1), account('B', 0.2), account('C', -5)])).toBe(-4.7);
    expect(totalBalance([])).toBe(0);
  });

  it('puts the largest first and leaves the list it was given alone', () => {
    const list = [account('Wallet', 0), account('Cash', 0), account('Owed', -10), account('Bank', 500)];
    expect(inOrder(list).map((a) => a.label)).toEqual(['Bank', 'Cash', 'Wallet', 'Owed']);
    expect(list[0].label).toBe('Wallet');
  });
});
