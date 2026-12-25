# Packrs on an iPhone

An iPhone does not install a file the way Android installs the APK. What an
iPhone user gets instead is a link: `/iphone` on the live site. It shows how to
add Packrs to the Home Screen, where it opens on its own, without Safari's bars.

- **Cost:** none, and no Apple account is needed.
- **Updates:** by themselves. It is the website, so a deploy reaches it at once.
- **Sign-in:** the website's session, so it ends after `SESSION_LIFETIME` minutes
  without use. The Android app keeps a token instead.
- **Rider location:** only while Packrs is open on the screen. Safari gives a web
  app no location in the background, and WebKit has no plan for it
  (https://bugs.webkit.org/show_bug.cgi?id=193946).

## Where it is

- `resources/views/iphone.blade.php`: the steps.
- `resources/views/partials/iphone-app.blade.php`: icon and name, in both pages.
- `public/iphone-install/`: icons, styles and the web app manifest. The icons are
  `frontend/assets/icon-foreground.png` on `icon-background.png`, square, because
  the iPhone rounds the corners itself.

The manifest is linked from `/iphone` only. On the app's own page it would make
Chrome on Android offer the website as a second Packrs app beside the APK.

## If riders with iPhones must be tracked with the screen locked

That takes a native app, and so the Apple Developer Program (99 USD a year,
https://developer.apple.com/help/account/membership/program-enrollment/).
Capacitor can wrap the same frontend for iOS, but `RiderTrackingService` is
Android code and has to be written again for iPhone with Apple's "Location
updates" background mode. Even then, a rider who swipes the app away stops
precise updates until they open it again.
