import { describe, expect, it } from 'vitest';

import { actorLabel } from '../entryLogActor';

describe('actorLabel', () => {
  /*
   * Every row written before connectors existed has no `via`, and must read
   * exactly as it always did. A log that suddenly says something new about
   * history that did not change is its own kind of wrong.
   */
  it('reads as it always did for somebody at the screen', () => {
    expect(actorLabel({ performed_by_name: 'Amit' })).toBe('Amit');
    expect(actorLabel({ performed_by_name: 'Ram', performed_by_type: 'staff' }))
      .toBe('Ram (staff)');
    expect(actorLabel({})).toBe('System');
    expect(actorLabel({}, 'system')).toBe('system');
  });

  /*
   * The point of the whole change: an action taken through a connector is the
   * person's, and still says what it came through.
   */
  it('names the connector when there was one', () => {
    expect(actorLabel({
      performed_by_name: 'Amit', via: 'mcp', via_name: 'Amit laptop',
    })).toBe('Amit via Claude connector "Amit laptop"');
  });

  it('still names the channel when the connector has no name', () => {
    expect(actorLabel({ performed_by_name: 'Amit', via: 'mcp' }))
      .toBe('Amit via Claude connector');
  });

  it('keeps the staff marker alongside the channel', () => {
    expect(actorLabel({
      performed_by_name: 'Ram', performed_by_type: 'staff',
      via: 'mcp', via_name: 'Rider phone',
    })).toBe('Ram (staff) via Claude connector "Rider phone"');
  });

  /*
   * A channel this does not recognise is shown as itself rather than hidden.
   * Dropping it would be the one outcome worse than an ugly label: an action
   * that came through something, reading as though it did not.
   */
  it('shows an unknown channel rather than swallowing it', () => {
    expect(actorLabel({ performed_by_name: 'Amit', via: 'webhook', via_name: 'NCM' }))
      .toBe('Amit via webhook "NCM"');
  });

  it('treats a null via as no channel', () => {
    expect(actorLabel({ performed_by_name: 'Amit', via: null, via_name: null }))
      .toBe('Amit');
  });
});
