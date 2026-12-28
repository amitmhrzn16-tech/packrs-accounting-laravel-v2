import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ago, badge, takeNew, type RiderAlert } from '../riderAlerts';

const alert = (id: string, read = false): RiderAlert => ({
  id, kind: 'pickup', title: id, body: '', link: null, read_at: read ? '2026-12-28T04:00:00Z' : null, created_at: '2026-12-28T04:00:00Z',
});

beforeEach(() => {
  const store: Record<string, string> = {};
  vi.stubGlobal('localStorage', { getItem: (k: string) => store[k] ?? null, setItem: (k: string, v: string) => { store[k] = v; } });
});

describe('takeNew', () => {
  it('pops each unread alert up once, oldest first', () => {
    const list = [alert('c'), alert('b'), alert('a', true)];
    expect(takeNew('r1', list).map((a) => a.id)).toEqual(['b', 'c']);
    expect(takeNew('r1', list)).toEqual([]);
    expect(takeNew('r1', [alert('d'), ...list]).map((a) => a.id)).toEqual(['d']);
  });

  it('pops up only the newest three and leaves the rest under the bell', () => {
    const list = ['e', 'd', 'c', 'b', 'a'].map((id) => alert(id));
    expect(takeNew('r1', list).map((a) => a.id)).toEqual(['c', 'd', 'e']);
    expect(takeNew('r1', list)).toEqual([]);
  });

  it('keeps riders who share a phone apart', () => {
    takeNew('r1', [alert('a')]);
    expect(takeNew('r2', [alert('a')])).toHaveLength(1);
  });
});

it('badge', () => {
  expect([badge(0), badge(3), badge(9), badge(12)]).toEqual([null, '3', '9', '9+']);
});

it('ago', () => {
  const now = Date.parse('2026-12-28T10:00:00Z');
  expect(['2026-12-28T10:00:30Z', '2026-12-28T09:48:00Z', '2026-12-28T07:10:00Z', '2026-12-27T09:00:00Z', '2026-12-20T09:00:00Z'].map((t) => ago(t, now)))
    .toEqual(['Just now', '12 min ago', '2 h ago', '1 day ago', '8 days ago']);
});
