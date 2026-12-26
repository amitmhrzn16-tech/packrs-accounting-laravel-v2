# Two-step sign-in (Google Authenticator)

After the password, a person types the six-digit code their phone shows. It is
optional: each person turns it on for themselves under **Account Settings**.

The code is worked out on the phone and on this server from one shared key and
the clock (TOTP, RFC 6238). Nothing is sent to Google, so there is no Google
account to connect, no key to buy and no cost. Any authenticator app that reads
the same QR code works too.

## For the person

1. **Account Settings > Two-Step Sign-In > Set up.** Scan the QR code, or type
   the key, then type the code the app shows.
2. Save the ten backup codes. They are shown once. Each signs in once.
3. Next time: e-mail and password, then the code.

Browsers and phones that were already signed in are asked to sign in again,
except the one it was turned on from.

## Who it covers

Everyone in **User Management**, vendors' portal logins included. Riders sign
in from the staff list, which has no second step, and nothing changes for them.

The Claude connector, the phone balance link and the other keys in Settings
have their own credentials and do not ask for a code.

## Lost phone

1. A backup code signs them in. They turn it off and set it up on the new phone.
2. No backup codes: a super admin presses the key button beside their name in
   **User Management**. That turns it off and signs them out everywhere. Make
   sure it is really them asking.
3. The only super admin: `php artisan two-factor:reset someone@example.com` on
   the server. Keep a second super admin, or the backup codes, so it never
   comes to that.

## The phone app

The app carries its own copy of the screens, so the code step reaches phones
only with a new APK (`docs/mobile-apk.md`). **Publish it before anybody who
uses the app turns this on.** In the old one they cannot get past the password.

## Limits

- A code works once, for its own half minute and the one on either side of it.
- Wrong codes count with wrong passwords: five lock the account for 15 minutes.
- The server's clock has to be right. A phone's should set itself.

## Making it compulsory later

Not built. The place for it is `EnsureTwoFactorVerified`: for the chosen roles,
answer a person who has not set it up with a flag that sends them to the setup
screen and nowhere else, from a date given to everybody beforehand.
