import { describe, expect, it } from 'vitest';
import { sortForChecking, statusLabel, statusTone } from '@/lib/riderCod';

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
});
