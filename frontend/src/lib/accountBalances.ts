export interface AccountBalance {
  key: string;
  label: string;
  /** What the entries in the books add up to. */
  balance: number;
  /** What the bank last reported, where its lines carry a balance. */
  bank?: { balance: number; date: string } | null;
}

/** Under a rupee is rounding. Anything else is entries still to be made. */
export function bankGap(account: AccountBalance): number | null {
  if (!account.bank) return null;
  const gap = Math.round((account.bank.balance - account.balance) * 100) / 100;
  return Math.abs(gap) < 1 ? 0 : gap;
}

export function totalBalance(accounts: AccountBalance[]): number {
  return Math.round(accounts.reduce((sum, a) => sum + a.balance, 0) * 100) / 100;
}

/** The largest balance first, and by name where they are the same. */
export function inOrder(accounts: AccountBalance[]): AccountBalance[] {
  return [...accounts].sort((a, b) => b.balance - a.balance || a.label.localeCompare(b.label));
}
