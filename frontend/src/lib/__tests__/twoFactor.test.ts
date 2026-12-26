import { describe, expect, it } from 'vitest';
import {
  backupCodesLeftWords,
  backupCodesText,
  codeDigits,
  groupKey,
  isLockedOut,
  isWholeCode,
  mayBeRider,
  needsSecondStep,
  refusalWords,
} from '../twoFactor';

const refusal = (status: number, data: object) => ({ response: { status, data } });

describe('the code', () => {
  it('takes it as the app shows it, or pasted with words around it', () => {
    expect(codeDigits('123 456')).toBe('123456');
    expect(codeDigits('Code: 123-456.')).toBe('123456');
    expect(codeDigits('12345678')).toBe('123456');
  });

  it('is whole only at six digits', () => {
    expect(isWholeCode('123 45')).toBe(false);
    expect(isWholeCode('012 345')).toBe(true);
    expect(isWholeCode('abcdef')).toBe(false);
  });
});

describe('the setup key', () => {
  it('comes in fours with no space at the end', () => {
    expect(groupKey('ABCDEFGH')).toBe('ABCD EFGH');
    expect(groupKey('ABCDEFGHIJ')).toBe('ABCD EFGH IJ');
  });
});

describe('which list a refused sign-in is tried on next', () => {
  it('tries the riders after a refused password', () => {
    expect(mayBeRider(422)).toBe(true);
    expect(mayBeRider(401)).toBe(true);
  });

  it('stops at a wrong code, a throttle and a broken server', () => {
    expect(mayBeRider(422, { totp_code: '123456' })).toBe(false);
    expect(mayBeRider(422, { recovery_code: 'abcde-fghjk' })).toBe(false);
    expect(mayBeRider(429)).toBe(false);
    expect(mayBeRider(500)).toBe(false);
    expect(mayBeRider(undefined)).toBe(false);
  });

  it('knows a locked account from a wrong password', () => {
    expect(isLockedOut(refusal(422, { errors: { email: ['Account is temporarily locked. Try again in a few minutes.'] } }))).toBe(true);
    expect(isLockedOut(refusal(422, { errors: { email: ['Invalid email or password.'] } }))).toBe(false);
    expect(isLockedOut(new Error('offline'))).toBe(false);
  });
});

describe('why it was refused', () => {
  it("gives the server's reason for the code before its summary", () => {
    const err = refusal(422, { message: 'The given data was invalid.', errors: { totp_code: ['That code is wrong.'] } });
    expect(refusalWords(err, 'No')).toBe('That code is wrong.');
  });

  it('reads the older answers that carry only `error`', () => {
    expect(refusalWords(refusal(403, { error: 'Password incorrect.' }), 'No')).toBe('Password incorrect.');
  });

  it('has something to say when nothing came back', () => {
    expect(refusalWords(new Error('Network Error'), 'Could not reach the server.')).toBe('Could not reach the server.');
    expect(refusalWords(undefined, 'No')).toBe('No');
  });
});

describe('a device already signed in', () => {
  it("tells the second step's 423 from attendance's", () => {
    expect(needsSecondStep(423, { two_factor_required: true })).toBe(true);
    expect(needsSecondStep(423, { message: 'This month is locked.' })).toBe(false);
    expect(needsSecondStep(401, { two_factor_required: true })).toBe(false);
  });
});

describe('backup codes', () => {
  it('make a file that says whose they are and lists every one', () => {
    const text = backupCodesText(['aaaaa-bbbbb', 'ccccc-ddddd'], 'asha@example.test', new Date('2026-12-26T20:00:00Z'));
    expect(text).toContain('For asha@example.test, made 27 December 2026');
    expect(text.split('\n')).toEqual(expect.arrayContaining(['aaaaa-bbbbb', 'ccccc-ddddd']));
  });

  it('warn as they run out', () => {
    expect(backupCodesLeftWords(undefined)).toBeNull();
    expect(backupCodesLeftWords(8)).toBe('Backup code used. You have 8 left.');
    expect(backupCodesLeftWords(1)).toContain('1 backup code left');
    expect(backupCodesLeftWords(0)).toContain('last backup code');
  });
});
