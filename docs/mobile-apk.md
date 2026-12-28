# Building the Android APK

The mobile app is the existing React/Vite frontend (`frontend/`) wrapped with
[Capacitor](https://capacitorjs.com). There is no separate codebase — the APK
ships the same UI as the web app, pointed at the production API.

## How it differs from the web build

| | Web (`npm run build`) | Mobile (`npm run build:mobile`) |
|---|---|---|
| Output | `public/build` (+ manifest, served by Laravel) | `frontend/dist` (standalone bundle) |
| API base URL | relative `/api` (same origin) | `https://accounts.packrscourier.com.np/api` |
| Auth | Sanctum **session cookie** | Sanctum **Bearer token** |

The mobile values live in `frontend/.env.mobile` and are only loaded by the
`--mode mobile` build. The web/Laravel pipeline is untouched.

### Auth — how the token flow works

A packaged app runs cross-origin (WebView origin `https://localhost`), so the
SPA cookie flow doesn't apply. Instead:

1. Login (`POST /api/auth/login` for admins/accountants, or
   `POST /api/auth/staff/login` for riders) sends a `device_name`. The backend
   mints a Sanctum personal-access token and returns it as `token`. Web clients
   omit `device_name` and still get the cookie session — no token.
2. The frontend stores the token (`localStorage`) and sends
   `Authorization: Bearer …` on every request (`src/lib/api.ts`, token mode).
3. `auth:sanctum` (User) routes accept the token automatically. Rider routes use
   the staff session guard, so `AuthenticateStaffToken` middleware resolves a
   Staff token into that guard before `auth:staff` runs. Logout revokes the token.

**Token isolation:** a rider's Staff token is rejected on the admin/accountant
routes (`sanctum.user` middleware), and an admin's User token is rejected on the
rider routes (the staff resolver only accepts Staff-owned tokens). So the two
personas can't cross into each other's API. Covered by `tests/Feature/StaffTokenAuthTest.php`.

> **Production requirement:** `SANCTUM_STATEFUL_DOMAINS` on the server must
> **not** contain a bare `localhost` entry, or Sanctum will treat the WebView
> as a stateful SPA and ignore the Bearer token. It should list only the real
> web domain (`accounts.packrscourier.com.np`). CORS already allows the
> WebView origin via the `localhost` pattern in `config/cors.php`.

## One-time prerequisites (your Mac)

These are already installed on the build machine (kept here for reproducibility
on a fresh Mac). Capacitor 8 requires **JDK 21** — JDK 17 fails with
`invalid source release: 21`.

```bash
brew install openjdk@21                       # JDK 21 (formula = no sudo)
brew install --cask android-commandlinetools  # headless Android SDK tools

export ANDROID_HOME="/opt/homebrew/share/android-commandlinetools"
export JAVA_HOME="/opt/homebrew/opt/openjdk@21/libexec/openjdk.jdk/Contents/Home"

# Accept licenses + install the SDK level the project targets (36):
yes | sdkmanager --licenses
sdkmanager "platform-tools" "platforms;android-36" "build-tools;36.0.0"
```

`frontend/android/local.properties` points Gradle at the SDK
(`sdk.dir=/opt/homebrew/share/android-commandlinetools`). It's git-ignored;
recreate it on a new machine.

> Android Studio is **not** required for the build — the command-line tools
> above are enough. Studio is only handy for running on an emulator/device or
> editing native code.

## Build the APK

From `frontend/` (make sure `JAVA_HOME` points at JDK 21 — the system default
may still be 17):

```bash
export JAVA_HOME="/opt/homebrew/opt/openjdk@21/libexec/openjdk.jdk/Contents/Home"
export ANDROID_HOME="/opt/homebrew/share/android-commandlinetools"
npm run cap:apk
```

That runs `build:mobile` → `cap sync android` → `./gradlew assembleDebug`.
The debug APK lands at:

```
frontend/android/app/build/outputs/apk/debug/app-debug.apk   # ~4.4 MB
```

Install it on a phone: enable "Install unknown apps" for your file manager,
copy the APK over (USB, Drive, etc.), and tap it. Or run on an emulator/device
from Android Studio with `npm run cap:open`.

### Signed APK for riders (GitHub Actions)

Run the **Android app** workflow by hand (Actions > Android app > Run workflow)
and download `packrs-accounting-signed-apk`. It is signed with the key in the
`ANDROID_KEYSTORE_*` / `ANDROID_KEY_*` secrets, the same one as
`public/downloads/packrs-accounting.apk`, so it installs over the app riders
already have. That is **not** `packrs-release.jks` below: an APK signed with that
one will not install as an update to the downloaded app.

To publish it, replace `public/downloads/packrs-accounting.apk`.

### Release (signed) APK / Play Store

Release signing is already wired up. `android/app/build.gradle` reads a
**git-ignored** `android/keystore.properties`, which points at the keystore
`android/app/packrs-release.jks` (also git-ignored). Build:

```bash
npm run cap:apk:release   # → app/build/outputs/apk/release/app-release.apk (signed)
npm run cap:aab:release   # → app/build/outputs/bundle/release/app-release.aab (Play Store)
```

> **⚠️ Back up the keystore + passwords.** `packrs-release.jks` and
> `keystore.properties` are NOT in git. If you lose them you can never push an
> update to the *same* Play Store listing — Google requires the same signing
> key for every release. Store both in a password manager / secure vault. To
> regenerate from scratch (new key = new app identity on Play):
> ```bash
> keytool -genkeypair -v -keystore android/app/packrs-release.jks \
>   -alias packrs -keyalg RSA -keysize 2048 -validity 10000
> ```
> then update `android/keystore.properties` with the new passwords.

### App icon & splash

The icon (white "P" on the indigo→violet brand gradient) and splash are
generated from `frontend/assets/` via `npm run gen:icons` (regenerate after
editing `scripts/gen-icon-assets.mjs`). The script rasterizes the artwork with
`sharp`, then `@capacitor/assets` emits every Android density + adaptive icon.

## Known follow-ups

- The JS bundle is ~1.5 MB (one chunk); consider route-level code splitting if
  startup feels slow on low-end devices.
- Alerts reach the phone with the location posts, during a shift only (see
  `docs/rider-parcels-and-match.md`). Alerts off shift would need Firebase: push
  isn't wired up (no `google-services.json`).
