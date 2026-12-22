import { describe, expect, it } from 'vitest';
import { balanceLinkState, LATE_AFTER_MS, nepalTime, type BalanceLink } from '../ncmBalanceLink';

const READ = '2026-12-22T11:43:00Z';
const NOW = Date.parse(READ) + 60_000;

const link = (over: Partial<BalanceLink> = {}): BalanceLink => ({
  enabled: true,
  goal: 700000,
  pending_cod: 697450.9,
  pending_cod_parcels: 623,
  pending_value: 747675,
  pending_value_parcels: 555,
  read_at: READ,
  issued_at: '2026-12-22T10:00:00Z',
  last_payout: null,
  ...over,
});

describe('balanceLinkState', () => {
  it('names each state', () => {
    expect(balanceLinkState(null, NOW)).toBe('none');
    expect(balanceLinkState(link(), NOW)).toBe('on');
    expect(balanceLinkState(link({ read_at: null }), NOW)).toBe('waiting');
    expect(balanceLinkState(link({ enabled: false }), NOW)).toBe('off');
  });

  it('is late only once two hourly syncs brought nothing', () => {
    const at = Date.parse(READ);
    expect(balanceLinkState(link(), at + LATE_AFTER_MS)).toBe('on');
    expect(balanceLinkState(link(), at + LATE_AFTER_MS + 1)).toBe('late');
  });
});

describe('nepalTime', () => {
  it("uses Nepal's clock", () => {
    expect(nepalTime(READ)).toContain('5:28');
  });
});
