import { describe, expect, it } from 'vitest';
import { aboveUsualText, usualRange, type UsualLine } from '@/lib/riderUsual';
import { formatCurrency } from '@/lib/utils';

const line = (over: Partial<UsualLine>): UsualLine => ({
  type: 'petrol',
  label: 'Petrol',
  claimed: 350,
  day_total: 350,
  usual: 350,
  days: 10,
  above: false,
  ...over,
});

describe('rider usual amounts', () => {
  it('says nothing about a voucher at or below the usual', () => {
    expect(aboveUsualText(null)).toBeNull();
    expect(aboveUsualText({ above_usual: false, lines: [line({})] })).toBeNull();
  });

  it('names only the lines that are above, with the day and the usual', () => {
    const text = aboveUsualText({
      above_usual: true,
      lines: [
        line({ day_total: 700, above: true }),
        line({ type: 'parking', label: 'Parking', day_total: 20, usual: 20 }),
      ],
    });

    expect(text).toBe(`Petrol ${formatCurrency(700)} for the day, usually ${formatCurrency(350)}`);
  });

  it('shows one figure when the usual range is a single amount', () => {
    expect(usualRange({ usual_low: 390, usual_high: 390 })).toBe(formatCurrency(390));
    expect(usualRange({ usual_low: 300, usual_high: 600 })).toBe(
      `${formatCurrency(300)} to ${formatCurrency(600)}`,
    );
  });
});
