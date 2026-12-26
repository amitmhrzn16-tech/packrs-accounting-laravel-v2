# Packrs iPhone app: how to upload it to Apple

For the person who uploads the app. The project is finished; what is left needs
an Apple Developer account and a Mac.

- **App:** Packrs, for riders and office staff of Packrs Courier. Sign-in only; accounts are made by the office.
- **Bundle ID:** `np.com.packrscourier.accounting`
- **Version:** 1.5.2, build 7. Runs on iOS 15 and later, iPhone only.
- **Address it talks to:** `https://accounts.packrscourier.com.np`

Tested on a simulated iPhone 17 Pro with iOS 26.5 and a made-up rider, through a whole shift: signing in, both location questions, positions sent with the app open, off screen and closed, still signed in when reopened, and nothing sent after check-out. It also builds for a real iPhone. It has not run on a real iPhone yet, so do the test below before riders get it.

## Before you start

1. **A Mac with Xcode 26 or later.** Apple refuses uploads made with an older one.
2. **An Apple Developer Program membership in Packrs' name**, 99 USD a year. The app belongs to whoever owns the account, so it should not be the uploader's own. Packrs enrols and pays, and accepts Apple's terms.
   - As a company: Apple asks for a D-U-N-S number, a website and an email address on the company's own domain.
   - As a person: quicker, but the app shows that person's legal name.
3. **Your own invitation.** The account owner adds you in App Store Connect under Users and Access, as App Manager. Nobody needs to share an Apple password.
4. **The server change is live.** The accounting server must accept the iPhone app's address (`capacitor://localhost`, in `config/cors.php`). Until then signing in shows a network error.

## Upload it

1. Unzip the project and open `ios/App/App.xcodeproj` in Xcode. Wait while it fetches one package, Capacitor, from GitHub.
2. Select **App** on the left, then **Signing & Capabilities**. Tick **Automatically manage signing** and pick the Packrs team. Xcode registers the bundle ID.
3. In App Store Connect, make a new iOS app with that bundle ID. If the name Packrs is taken, use Packrs Rider. The name on the phone stays Packrs.
4. In Xcode, choose **Any iOS Device** at the top, then **Product > Archive**.
5. When the archive opens, choose **Distribute App > App Store Connect > Upload**.
6. After some minutes the build shows in App Store Connect under **TestFlight**.

For every later upload, raise **Build** by one under **General** first.

## Give it to people

Start with TestFlight. It is the shortest way to a real phone.

| Way | Who can install | Apple checks it | Good to know |
|---|---|---|---|
| TestFlight, internal | Up to 100 people added to the account | No | Each build stops after 90 days |
| TestFlight, external | Up to 10,000 people by link | Yes, the first build | Each build stops after 90 days |
| Unlisted App Store app | Anyone with the link | Yes | Never expires; ask Apple for unlisted when submitting |

An unlisted app fits Packrs best in the end: staff install it from a link, and it does not show in App Store search.

## What Apple will ask

- **A test sign-in.** Ask Packrs for a rider account made for this, with no real customer data. Without it the review stops.
- **A privacy policy address.** Packrs gives you one.
- **Why it uses location in the background.** You can send this: "Riders start a shift by opening the app. During the shift the office sees the rider's position to assign parcels and follow the route. iOS shows its location mark the whole time. Sharing ends when the rider checks out, signs out, or the day ends."
- **What data it collects.** Location, name, email, phone, photos of receipts and parcels, and expense and collection amounts. All are linked to the person and used to run the app. None is used for tracking or ads. Packrs confirms these answers, since they are its statement.
- **Encryption.** The app only uses the iPhone's own HTTPS. Packrs answers Apple's question.

## Test on a real iPhone before riders get it

1. Sign in as a test rider and allow location **While Using the App**.
2. Open **Attendance** and tap **Allow location all the time**, then **Change to Always Allow**.
3. Lock the phone and move for 20 minutes. The office's Live Locations page should keep up, about one position every 30 seconds.
4. Swipe the app away and move more than 500 metres. The app should wake and carry on. iOS decides when, so there can be a gap. Without "Always", it waits until the rider opens the app.
5. Tap **Check out**. The iPhone asks once more, in the name of "localhost", which is the app itself: tap **Allow**. The location mark goes away.

## Change the app later

The pages are inside the app, so a change on the website reaches iPhones only with a new upload. In the accounting repository, folder `frontend`:

```bash
npm ci
npm run cap:ios     # builds the pages and copies them into ios/
npx cap open ios
```

The tracking is in `ios/App/App/RiderTracker.swift`, the twin of Android's `RiderTrackingService.java`. A change to one usually belongs in both.

## Known gaps

- The Attendance page speaks of a "Packrs — location on" notification. That is Android's. An iPhone shows its own location mark instead.
- Printing and downloading reports are meant for the website, not the app.
