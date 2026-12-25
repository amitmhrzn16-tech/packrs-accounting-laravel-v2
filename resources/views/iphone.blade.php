<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Install Packrs on an iPhone</title>
    <meta name="robots" content="noindex" />
    @include('partials.iphone-app')
    {{-- Only here, not on the app's own page: there it would make Chrome on
         Android offer to install the website beside the Android app. --}}
    <link rel="manifest" href="/iphone-install/manifest.json" />
    <link rel="stylesheet" href="/iphone-install/page.css" />
    {{-- Separate files, so a strict content policy on the server can't block them. --}}
    <script src="/iphone-install/page.js" defer></script>
  </head>
  <body>
    <main>
      <header>
        <img src="/iphone-install/icon-180.png" alt="" width="56" height="56" />
        <div>
          <h1>Install Packrs on an iPhone</h1>
          <p>Free, with no App Store and no file to download.</p>
        </div>
      </header>

      <section id="not-safari" class="panel pad notice" hidden>
        <p><strong>Open this page in Safari first.</strong> Copy the link, then paste it into Safari.</p>
        <button type="button" class="link" data-copy>Copy the link</button>
      </section>

      <section id="not-iphone" class="panel pad notice" hidden>
        <p><strong>This page is for iPhones.</strong> Send the link to the iPhone and open it there in Safari.</p>
        <button type="button" class="link" data-copy>Copy the link</button>
      </section>

      <section class="panel" aria-label="Steps">
        <ol>
          <li><div>
            In Safari, tap <strong>•••</strong> at the bottom right, then <strong>Share</strong>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M8 7l4-4 4 4M7 11H5v10h14V11h-2"/></svg>
            <span>On an older iPhone there is no •••. Share is at the bottom of the screen.</span>
          </div></li>
          <li><div>
            Scroll down and tap <strong>Add to Home Screen</strong>
            <span>If you don't see it, tap View More first.</span>
          </div></li>
          <li><div>
            Leave <strong>Open as Web App</strong> on, then tap <strong>Add</strong>
            <span>Older iPhones don't show that switch. Just tap Add.</span>
          </div></li>
          <li><div>
            Open <strong>Packrs</strong> from your Home Screen and sign in
            <span>Use the same email and password as on the website.</span>
          </div></li>
        </ol>
      </section>

      <section class="panel pad">
        <h2>If you deliver parcels</h2>
        <p>When Packrs asks for your location, tap <strong>Allow</strong>.</p>
        <p>The office sees you on the map only while Packrs is open on your screen. An iPhone stops sharing when you lock it or switch to another app, and starts again when you come back.</p>
      </section>

      <a class="link" href="/">Open Packrs in Safari instead</a>
    </main>
  </body>
</html>
