import { describe, expect, it } from 'vitest';
import { dayEntries, initials, riderState, stateLabel } from '../liveMap';

const base = new Date('2026-12-25T04:00:00Z').getTime();
const at = (sec: number) => new Date(base + sec * 1000).toISOString();

describe('riderState', () => {
  it('reads not sharing, moving and stopped', () => {
    expect(riderState({ is_live: false, age_minutes: 40, motion: 'moving' })).toBe('not_sharing');
    expect(riderState({ is_live: true, age_minutes: 0, motion: 'moving' })).toBe('moving');
    expect(riderState({ is_live: true, age_minutes: 0, motion: 'stopped' })).toBe('stopped');
  });

  it('says how long a rider has been stopped', () => {
    const now = new Date(base + 12 * 60_000);
    expect(stateLabel({ is_live: true, age_minutes: 0, motion: 'stopped', stopped_since: at(0) }, now)).toBe('Stopped 12 min');
  });
});

describe('initials', () => {
  it('takes first and last name', () => {
    expect(initials('Bikash Kumar Tamang')).toBe('BT');
    expect(initials('amiit')).toBe('A');
    expect(initials(null)).toBe('?');
  });
});

describe('dayEntries', () => {
  it('splits a day into drives, a stop and a break in sharing', () => {
    const pts = [];
    // Drive north for 4 minutes, a fix every 30 s, ~100 m apart.
    for (let i = 0; i <= 8; i++) pts.push({ lat: 27.7 + i * 0.0009, lng: 85.3, recorded_at: at(i * 30) });
    // Stay put for 10 minutes.
    for (let i = 1; i <= 20; i++) pts.push({ lat: 27.7072, lng: 85.3, recorded_at: at(240 + i * 30) });
    // Phone silent for 40 minutes, then two more fixes elsewhere.
    pts.push({ lat: 27.72, lng: 85.31, recorded_at: at(840 + 2400) });
    pts.push({ lat: 27.721, lng: 85.31, recorded_at: at(840 + 2430) });

    const kinds = dayEntries(pts).map((e) => e.kind);
    expect(kinds).toEqual(['start', 'drive', 'stop', 'gap', 'drive']);

    const stop = dayEntries(pts).find((e) => e.kind === 'stop');
    expect(stop && stop.kind === 'stop' && stop.minutes).toBeGreaterThanOrEqual(10);
    const gap = dayEntries(pts).find((e) => e.kind === 'gap');
    expect(gap && gap.kind === 'gap' && gap.minutes).toBe(40);
  });

  it('copes with no fixes', () => {
    expect(dayEntries([])).toEqual([]);
  });
});
