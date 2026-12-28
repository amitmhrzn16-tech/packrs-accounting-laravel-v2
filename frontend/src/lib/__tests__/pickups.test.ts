import { describe, expect, it } from 'vitest';
import { asksInOrder, dayFigures, dmsText, rounds, slotText, type Ask, type Pickup } from '../pickups';

const pickup = (over: Partial<Pickup>): Pickup => ({
  id: '1', vendor_id: 'v', vendor: 'Sample shoes', slot: 'morning', status: 'scheduled', rider_id: 'a', rider: 'Asha',
  rider_why: null, by_hand: false, expected: null, inside: null, outside: null, note: null, picked_at: null, verified_by: null, dms_state: null, dms_note: null, ...over,
});
const ask = (over: Partial<Ask>): Ask => ({
  id: '1', vendor_id: 'v', vendor: 'Sample shoes', status: 'waiting', slots: [], answer: null, answered_by: null,
  asked_at: null, asked_again_at: null, answered_at: null, note: null, ...over,
});

describe('rounds', () => {
  it('puts pickups with no rider first and mornings before afternoons', () => {
    const got = rounds([
      pickup({ id: '1', slot: 'afternoon', vendor: 'A shop' }), pickup({ id: '2', vendor: 'B shop' }),
      pickup({ id: '3', rider_id: null, rider: null }), pickup({ id: '4', status: 'cancelled', rider_id: 'z', rider: 'Zed' }),
    ]);
    expect(got.map((r) => r.name)).toEqual(['No rider yet', 'Asha']);
    expect(got[1].pickups.map((p) => p.id)).toEqual(['2', '1']);
    expect(got[1].left).toBe(2);
  });
});

describe('the day', () => {
  it('counts what is left to do and what came in', () => {
    const f = dayFigures(
      [ask({}), ask({ status: 'silent' }), ask({ status: 'unclear' }), ask({ status: 'no' })],
      [pickup({ status: 'picked', inside: 4, outside: 2 }), pickup({ rider_id: null }), pickup({ status: 'cancelled' })],
    );
    expect(f).toEqual({ pickups: 2, noRider: 1, done: 1, parcels: 6, quiet: 2, toRead: 1 });
  });

  it('shows the answers a person has to read first', () => {
    expect(asksInOrder([ask({ status: 'no' }), ask({ status: 'waiting' }), ask({ status: 'unclear' })]).map((a) => a.status))
      .toEqual(['unclear', 'waiting', 'no']);
  });

  it('says where a checked pickup stands in the DMS', () => {
    expect(dmsText(pickup({}))).toBeNull();
    expect(dmsText(pickup({ dms_state: 'done' }))).toBe('In the DMS');
    expect(dmsText(pickup({ dms_state: 'person', dms_note: 'The DMS says 9 inside and 2 outside.' })))
      .toBe('Not settled in the DMS. The DMS says 9 inside and 2 outside.');
  });

  it('names the part of the day', () => {
    expect(slotText(['morning', 'afternoon'])).toBe('morning and afternoon');
    expect(slotText(['afternoon'])).toBe('afternoon');
    expect(slotText([])).toBe('');
  });
});
