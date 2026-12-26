// The words and small decisions behind signing in with an authenticator app,
// kept out of the pages so they can be tested without a browser.

export const CODE_LENGTH = 6;

/** What goes with the password: the app's code, or a backup code when the phone is not at hand. */
export type SecondFactor = { totp_code: string } | { recovery_code: string };

/** The digits of what was typed or pasted. Google Authenticator shows "123 456". */
export function codeDigits(typed: string): string {
  return typed.replace(/\D/g, '').slice(0, CODE_LENGTH);
}

export function isWholeCode(code: string): boolean {
  return codeDigits(code).length === CODE_LENGTH;
}

/** The setup key in fours, as the authenticator apps show it, for typing by hand. */
export function groupKey(key: string): string {
  return key.replace(/\s/g, '').replace(/(.{4})(?=.)/g, '$1 ');
}

/** Each line of the file somebody keeps in a drawer. It says what it opens and nothing about the password. */
export function backupCodesText(codes: string[], email: string, made: Date): string {
  const day = new Intl.DateTimeFormat('en-GB', { dateStyle: 'long', timeZone: 'Asia/Kathmandu' }).format(made);
  return [
    'Packrs Accounting backup codes',
    `For ${email}, made ${day}`,
    '',
    ...codes,
    '',
    'Each code signs you in once, in place of the code on your phone.',
    'Making new codes ends all of these.',
    '',
  ].join('\n');
}

type Refusal = {
  message?: string;
  userMessage?: string;
  response?: { status?: number; data?: { message?: string; error?: string; errors?: Record<string, string[]> } };
};

/** The server's own words on why it said no, or a plain sentence when there are none. */
export function refusalWords(err: unknown, otherwise: string): string {
  const { userMessage, response } = (err ?? {}) as Refusal;
  const fields = response?.data?.errors;
  return (
    userMessage ??
    fields?.totp_code?.[0] ??
    fields?.recovery_code?.[0] ??
    fields?.email?.[0] ??
    fields?.password?.[0] ??
    response?.data?.error ??
    response?.data?.message ??
    otherwise
  );
}

/**
 * Whether a refused sign-in may still be a rider's, who is on another list.
 *
 * Never once a second factor was sent: only an account on this list is asked
 * for one, and trying the riders' list would answer a mistyped code with
 * "Invalid email or password". 429 stays out too, since a second try spends
 * from the same allowance.
 */
export function mayBeRider(status: number | undefined, secondFactor?: SecondFactor): boolean {
  if (secondFactor) return false;
  return status === 401 || status === 403 || status === 422;
}

/** Said in place of the riders' list's "Invalid email or password", which would hide it. */
export function isLockedOut(err: unknown): boolean {
  return /temporarily locked/i.test((err as Refusal)?.response?.data?.errors?.email?.[0] ?? '');
}

/** A server that wants the second step from a browser or phone already signed in. Attendance has a 423 of its own. */
export function needsSecondStep(status: number | undefined, data: unknown): boolean {
  return status === 423 && (data as { two_factor_required?: boolean } | undefined)?.two_factor_required === true;
}

/** What to say after a backup code was used, or null when there is nothing to say. */
export function backupCodesLeftWords(left: number | undefined): string | null {
  if (left === undefined) return null;
  if (left === 0) return 'That was your last backup code. Make new ones on your Account page.';
  if (left <= 3) return `You have ${left} backup code${left === 1 ? '' : 's'} left. Make new ones on your Account page.`;
  return `Backup code used. You have ${left} left.`;
}
