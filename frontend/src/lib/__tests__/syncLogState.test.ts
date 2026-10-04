import { describe, expect, it } from 'vitest';

import { ABANDONED_AFTER_MS, isAbandonedRun } from '../syncLogState';

const NOW = Date.parse('2026-10-04T12:00:00Z');
const ago = (ms: number) => new Date(NOW - ms).toISOString();

describe('isAbandonedRun', () => {
  it('leaves a run that started a moment ago alone', () => {
    expect(isAbandonedRun({ status: 'running', started_at: ago(30_000) }, NOW)).toBe(false);
  });

  it('leaves a run alone right up to the cutoff', () => {
    expect(isAbandonedRun({ status: 'running', started_at: ago(ABANDONED_AFTER_MS) }, NOW))
      .toBe(false);
  });

  it('calls a run past the cutoff abandoned', () => {
    expect(isAbandonedRun({ status: 'running', started_at: ago(ABANDONED_AFTER_MS + 1_000) }, NOW))
      .toBe(true);
  });

  it('calls a run from last week abandoned', () => {
    expect(isAbandonedRun({ status: 'running', started_at: ago(7 * 24 * 3600_000) }, NOW))
      .toBe(true);
  });

  // A completion time means something wrote an ending, whatever the status says.
  it('believes a completion time over the status', () => {
    expect(isAbandonedRun(
      { status: 'running', started_at: ago(7 * 24 * 3600_000), completed_at: ago(6 * 24 * 3600_000) },
      NOW,
    )).toBe(false);
  });

  it('says nothing about runs that already have a verdict', () => {
    for (const status of ['completed', 'failed', 'success', 'error']) {
      expect(isAbandonedRun({ status, started_at: ago(7 * 24 * 3600_000) }, NOW)).toBe(false);
    }
  });

  // A missing or unreadable start time is not evidence the run died; guessing
  // would mean telling someone a live sync is dead on the strength of nothing.
  it('does not guess without a usable start time', () => {
    expect(isAbandonedRun({ status: 'running' }, NOW)).toBe(false);
    expect(isAbandonedRun({ status: 'running', started_at: null }, NOW)).toBe(false);
    expect(isAbandonedRun({ status: 'running', started_at: '' }, NOW)).toBe(false);
    expect(isAbandonedRun({ status: 'running', started_at: 'not a date' }, NOW)).toBe(false);
  });

  // MySQL hands these back as 'Y-m-d H:i:s' through Laravel's serializer; the
  // page must not decide a run is dead because of how its date was spelled.
  it('reads the timestamp shape the API actually sends', () => {
    expect(isAbandonedRun({ status: 'running', started_at: '2026-10-04T11:59:30.000000Z' }, NOW))
      .toBe(false);
    expect(isAbandonedRun({ status: 'running', started_at: '2026-09-20T08:00:00.000000Z' }, NOW))
      .toBe(true);
  });

  it('defaults to the current clock when none is given', () => {
    expect(isAbandonedRun({ status: 'running', started_at: new Date().toISOString() })).toBe(false);
    expect(isAbandonedRun({ status: 'running', started_at: '2020-01-01T00:00:00Z' })).toBe(true);
  });
});
