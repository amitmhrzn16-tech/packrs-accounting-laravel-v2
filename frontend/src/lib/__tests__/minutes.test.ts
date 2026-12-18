import { describe, expect, it } from 'vitest';
import { formatMinutes } from '../minutes';

describe('formatMinutes', () => {
  it('writes hours and minutes only when there are any', () => {
    expect([0, 45, 60, 105].map(formatMinutes)).toEqual(['0m', '45m', '1h', '1h 45m']);
  });
});
