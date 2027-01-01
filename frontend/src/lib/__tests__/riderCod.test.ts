import { describe, expect, it } from 'vitest';
import { differenceBefore, needsRecheck, sortForChecking, statusCounts, statusLabel, statusTone, submittedText, type Lowered } from '@/lib/riderCod';

describe('rider COD check helpers', () => {
  it('puts the biggest shortfall first and matched riders last', () => {
    const rows = [
      { rider_name: 'Ram', status: 'matched', difference: 0 },
      { rider_name: 'Sita', status: 'short', difference: -300 },
      { rider_name: 'Hari', status: 'short', difference: -1200 },
      { rider_name: 'Gita', status: 'not_handed_in', difference: -500 },
      { rider_name: 'cancellation departs', status: 'unknown_rider', difference: 0 },
    ];

    expect(sortForChecking(rows).map((r) => r.rider_name)).toEqual([
      'Hari',
      'Sita',
      'Gita',
      'cancellation departs',
      'Ram',
    ]);
  });

  it('reads a status in plain words and colours missing money red', () => {
    expect(statusLabel('not_handed_in')).toBe('Not handed in');
    expect(statusTone('short')).toBe('destructive');
    expect(statusTone('matched')).toBe('success');
    expect(statusLabel('something_new')).toBe('something_new');
  });

  it('says how many parcels were submitted, and each status that has some', () => {
    expect(submittedText(40, 45)).toBe('40 of 45 submitted');
    expect(submittedText(0, 45)).toBe('0 of 45 submitted');
    expect(submittedText(null, 45)).toBe('Not submitted, 45 in the DMS');
    expect(statusCounts({ delivered: 38, online_pay: 3, online_pay_vendor: 0, cancelled: 4, prepaid: 0 })).toBe(
      'Delivered 38 · Online Pay 3 · Cancelled 4',
    );
  });

  it('puts a matched day with a lowered amount first, and works out the difference before', () => {
    const lowered: Lowered[] = [
      { package_number: 'A', vendor_name: null, status: 'Delivered', before: 1000, now: 0, missing: 1000, seen_at: null, after_submission: true },
    ];
    const rows = [
      { rider_name: 'Sita', status: 'short', difference: -300 },
      { rider_name: 'Ram', status: 'matched', difference: 0, lowered },
    ];

    expect(sortForChecking(rows).map((r) => r.rider_name)).toEqual(['Ram', 'Sita']);
    expect(needsRecheck(rows[0])).toBe(false);
    expect(differenceBefore({ difference: '0.00', lowered })).toBe(-1000);
  });
});
