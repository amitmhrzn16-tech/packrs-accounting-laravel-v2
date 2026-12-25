import { describe, expect, it } from 'vitest';
import { codLine, dmsLine, dmsSummary, liveQuestion, practiceLine, slackPlain, wayLine } from '../labelEntry';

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

  it('says for every label whether it is in the DMS', () => {
    const row = { state: 'staff' as const, client: 'Shop', package_number: null, compared: null };
    expect(dmsLine({ ...row, in_dms: null })).toBe('');
    expect(dmsLine({ ...row, in_dms: 'missing' })).toBe('Not in the DMS yet');
    expect(dmsLine({ ...row, in_dms: 'missing', compared: { found: false, differs: [] } })).toBe('The office never entered it');
    expect(dmsLine({ ...row, in_dms: 'unknown' })).toBe('Not looked for in the DMS yet');
    expect(dmsLine({ ...row, in_dms: 'unknown', client: null })).toContain('Choose the DMS client');
    expect(dmsLine({ ...row, in_dms: 'in', package_number: 'AB1' })).toBe('In the DMS: AB1');
    expect(dmsLine({ ...row, in_dms: 'differs', compared: { found: true, differs: ['phone', 'COD'], tracking: ['AB1'] } }))
      .toBe('In the DMS: AB1, with another phone and COD');
    expect(dmsLine({ ...row, in_dms: 'in', compared: { found: true, differs: [], tracking: ['AB1', 'AB2'] } }))
      .toBe('In the DMS 2 times: AB1, AB2');
  });

  it('shows a Slack message as plain words', () => {
    expect(slackPlain('*2 new parcels aren\'t in the DMS.* A &amp; B\n<https://x.test/p|Open the page>'))
      .toBe('2 new parcels aren\'t in the DMS. A & B\nOpen the page');
    expect(slackPlain('Size 2*3 &lt;b&gt;')).toBe('Size 2*3 <b>');
  });

  it('says what to collect, and where the amount is from', () => {
    expect(codLine({ amount: null, from_chat: false })).toBe('No COD on the label');
    expect(codLine({ amount: 0, from_chat: false })).toBe('Paid');
    expect(codLine({ amount: 3600, from_chat: true })).toBe('COD Rs 3,600, from the chat');
  });

  it('counts what is in the DMS, without the labels nobody looked for', () => {
    const rows = (...states: ('in' | 'differs' | 'missing' | 'unknown' | null)[]) => states.map((in_dms) => ({ in_dms }));
    expect(dmsSummary(rows('in', 'in', 'differs', 'missing', 'unknown', null)))
      .toBe('3 of 4 labels are in the DMS, 1 of them not the same. 1 not in it yet. 1 not looked for yet.');
    expect(dmsSummary(rows('in'))).toBe('1 of 1 labels are in the DMS. 0 not in it yet.');
    expect(dmsSummary(rows('unknown'))).toBe('1 not looked for yet.');
  });
});
