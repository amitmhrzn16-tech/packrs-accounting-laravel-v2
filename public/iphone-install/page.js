// Opened from the Home Screen: this is the app now, not the instructions.
if (window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches) {
  window.location.replace('/');
}

(function () {
  var ua = navigator.userAgent;
  // An iPad says it is a Mac, and gives itself away by its touch screen.
  var apple = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  // Chrome, Firefox and Edge name themselves. A page opened inside another app
  // (Instagram, Messenger) carries no "Safari" at all.
  var safari = apple && /Safari\//.test(ua) && !/CriOS|FxiOS|EdgiOS|OPT\/|OPiOS|FBAN|FBAV|Instagram/.test(ua);

  if (!apple) document.getElementById('not-iphone').hidden = false;
  else if (!safari) document.getElementById('not-safari').hidden = false;

  document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var address = window.location.origin + window.location.pathname;
      var done = function () { button.textContent = 'Link copied'; };
      var failed = function () { button.textContent = address; };
      if (navigator.clipboard) navigator.clipboard.writeText(address).then(done, failed);
      else failed();
    });
  });
})();
