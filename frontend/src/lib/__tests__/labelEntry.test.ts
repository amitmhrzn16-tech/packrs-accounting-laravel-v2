import { describe, expect, it } from 'vitest';
import { comparedLine, liveQuestion, practiceLine, wayLine } from '../labelEntry';

describe('WhatsApp labels', () => {
  it('says how a parcel goes', () => {
    expect(wayLine({ side: 'inside', town: null, delivery: null })).toBe('Packrs, inside the valley');
    expect(wayLine({ side: 'outside', town: 'POKHARA', delivery: 'home' })).toBe('NCM to POKHARA, home delivery');
    expect(wayLine({ side: null, town: null, delivery: null })).toBe('');
  });

  it('never rounds the practice score up to all of them', () => {
    expect(practiceLine({ checked: 0, same: 0, not_in_dms: 0 })).toBe('Nothing to compare yet.');
    expect(practiceLine({ checked: 300, same: 299, not_in_dms: 2 }))
      .toBe('299 of 300 the same as the office entered (99%). 2 never reached the DMS.');
    expect(liveQuestion({ checked: 4, same: 3, not_in_dms: 0 })).toContain('3 of 4');
  });

  it('names what the DMS has differently', () => {
    expect(comparedLine({ compared: null })).toBe('Not in the DMS yet');
    expect(comparedLine({ compared: { found: true, differs: ['COD', 'town'] } })).toBe('The DMS has another COD and town');
  });
});
