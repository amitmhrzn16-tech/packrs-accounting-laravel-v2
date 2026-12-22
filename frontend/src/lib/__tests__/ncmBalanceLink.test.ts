import { describe, expect, it } from 'vitest';
import { balanceLinkState, nepalTime, type BalanceLink } from '../ncmBalanceLink';

const link = (over: Partial<BalanceLink> = {}): BalanceLink => ({
  enabled: true,
  goal: 700000,
  pending_cod: 697450.9,
  pending_cod_parcels: 623,
  pending_value: 747675,
  pending_value_parcels: 555,
  read_at: '2026-12-22T11:43:00Z',
  last_attempted_at: '2026-12-22T11:43:00Z',
  last_error: null,
  stopped_at: null,
  issued_at: '2026-12-22T10:00:00Z',
  ...over,
});

describe('balanceLinkState', () => {
  it('names each state', () => {
    expect(balanceLinkState(null)).toBe('none');
    expect(balanceLinkState(link())).toBe('on');
    expect(balanceLinkState(link({ read_at: null }))).toBe('waiting');
    expect(balanceLinkState(link({ last_error: 'timeout' }))).toBe('failing');
  });

  it('says stopped rather than failing, and off before either', () => {
    const stopped = { last_error: 'rejected', stopped_at: '2026-12-22T12:00:00Z' };
    expect(balanceLinkState(link(stopped))).toBe('stopped');
    expect(balanceLinkState(link({ ...stopped, enabled: false }))).toBe('off');
  });
});

describe('nepalTime', () => {
  it("uses Nepal's clock", () => {
    expect(nepalTime('2026-12-22T11:43:00Z')).toContain('5:28');
  });
});
