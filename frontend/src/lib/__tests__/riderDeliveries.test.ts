import { describe, expect, it } from 'vitest';
import { codText, dayText, roughAnswer, wantsDeliveries, type ClaimDeliveries } from '@/lib/riderDeliveries';
import { formatCurrency } from '@/lib/utils';

const found = (
  day: Partial<ClaimDeliveries['day']> = {},
  usual: Partial<ClaimDeliveries['usual']> = {},
): ClaimDeliveries => ({
  label: 'Petrol',
  linked: true,
  day: { date: '2026-12-30', claimed: 700, delivered: 35, returned: 2, still_out: 0, per_parcel: 20, ...day },
  read_whole: true,
  usual: { claimed: 350, delivered: 25, per_parcel: 14, days: 10, ...usual },
  earlier: [],
  parcels: null,
});

describe('deliveries beside a claim', () => {
  it('is wanted above usual, or over the limit with a reason, and never without a rider', () => {
    const line = { type: 'petrol', label: 'Petrol', claimed: 1, day_total: 1, usual: 1, days: 9, above: false };
    const usual_check = { above_usual: false, lines: [line] };

    expect(wantsDeliveries({ usual_check: { ...usual_check, above_usual: true } })).toBe(true);
    expect(wantsDeliveries({ usual_check, above_usual_reason: 'Two trips' })).toBe(true);
    expect(wantsDeliveries({ usual_check })).toBe(false);
    expect(wantsDeliveries({ usual_check: null, above_usual_reason: 'Two trips' })).toBe(false);
    expect(wantsDeliveries(null)).toBe(false);
  });

  it('puts the day beside the usual day', () => {
    expect(dayText(found())).toBe(
      `Delivered 35 parcels that day, usually 25. That is ${formatCurrency(20)} for each parcel, usually ${formatCurrency(14)}.`,
    );
    expect(dayText(found({ delivered: 1, per_parcel: 700 }, { delivered: null, per_parcel: null }))).toBe(
      `Delivered 1 parcel that day. That is ${formatCurrency(700)} for each parcel.`,
    );
    expect(dayText(found({ delivered: 0, per_parcel: null }))).toBe('Delivered 0 parcels that day, usually 25.');
  });

  it('says a day was not read, and does not call it a day without parcels', () => {
    const unread = found({ delivered: null, returned: null, still_out: null, per_parcel: null });
    expect(dayText(unread)).toBe('The DMS has not been read for this day yet.');
    expect(roughAnswer(unread)).toBeNull();
  });

  it('says whether the parcels explain the amount', () => {
    expect(roughAnswer(found({ delivered: 50, per_parcel: 14 }))).toContain('they explain the higher amount');
    expect(roughAnswer(found())).toContain('only part');
    expect(roughAnswer(found({ delivered: 25, per_parcel: 28 }))).toContain('do not explain');
    expect(roughAnswer(found({ delivered: 0, per_parcel: null }))).toContain('do not explain');
    expect(roughAnswer(found({}, { delivered: null, per_parcel: null }))).toContain('too few');
  });

  it('gives the COD of the day only when it was sent', () => {
    expect(codText(found())).toBeNull();
    expect(codText(found({ cod: { delivered: 5000, handed_in: 4500, difference: -500 } }))).toBe(
      `COD delivered ${formatCurrency(5000)}, handed in ${formatCurrency(4500)}: ${formatCurrency(500)} short.`,
    );
    expect(codText(found({ cod: { delivered: 5000, handed_in: 5000, difference: 0 } }))).toContain('matched');
  });
});
