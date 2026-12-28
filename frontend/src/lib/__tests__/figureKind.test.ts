import { describe, expect, it } from 'vitest';
import { kindOf } from '../figureKind';

const hue = (title: string, value = 'Rs 5.00') => /emerald|red|amber|primary|muted/.exec(kindOf(title, value))![0];

describe('the mark beside a figure', () => {
  it('tells money in from money out', () => {
    for (const t of ['Total Income', 'COD Collected', 'Released COD', 'Total Received', 'COD transferred']) expect(hue(t), t).toBe('emerald');
    for (const t of ['Total Expenses', 'Total COD Cashout', 'Cashed Out', 'Monthly Payroll', 'Salaries Paid']) expect(hue(t), t).toBe('red');
  });

  it('puts what waits before what was paid', () => {
    for (const t of ['Pending Cashout', 'Awaiting approval', 'Unpaid Staff', 'Advances Outstanding', 'COD Payment Due', 'Unmatched', 'Missed submissions']) expect(hue(t), t).toBe('amber');
  });

  it('leaves the rest in the brand colour', () => {
    for (const t of ['Opening Balance', 'Net Balance', 'Net Profit / Loss', 'Companies', 'Total Entries', 'Salary so far']) expect(hue(t), t).toBe('primary');
  });

  it('stays quiet when nothing waits or went wrong', () => {
    expect(hue('Rejected', '0')).toBe('muted');
    expect(hue('Pending', 'Rs 0.00')).toBe('muted');
    expect(hue('Rejected', '1')).toBe('red');
  });
});
