/* Google tag settings for Office Hours: Google Ads conversion measurement
   (AW-16753267045) and Google Analytics traffic reports (G-GZ0R7FPPRR).
   Loaded on every student-facing page, right after gtag.js.

   Only conversion counting and traffic measurement are wanted: no
   remarketing, no enhanced conversions, no Google signals, and no personal
   data is ever passed to gtag().

   Consent (Consent Mode v2):
   - Ad personalization is off for everyone; the audience includes minors.
   - Visitors in the EEA, the UK and Switzerland default to "denied" for all
     ad and analytics storage. There is no consent banner, so it stays denied
     for them, and Analytics shows modelled numbers for those regions.
   The consent calls must stay above the 'js' and 'config' calls. */
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}

gtag('consent', 'default', {
  'ad_storage': 'granted',
  'ad_user_data': 'granted',
  'ad_personalization': 'denied',
  'analytics_storage': 'granted'
});
gtag('consent', 'default', {
  'ad_storage': 'denied',
  'ad_user_data': 'denied',
  'ad_personalization': 'denied',
  'analytics_storage': 'denied',
  'region': [
    'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR',
    'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK',
    'SI', 'ES', 'SE',
    'IS', 'LI', 'NO',
    'GB', 'CH'
  ]
});
gtag('set', 'allow_ad_personalization_signals', false);
gtag('set', 'allow_google_signals', false);

gtag('js', new Date());
// Ads now land on actualeducation.net and send students here. The linker carries
// the ad click across the two domains (as a _gl= parameter on the link), so an
// upload here can still be tied to the ad. The Tag Manager container on
// actualeducation.net must list actualofficehours.com in its Conversion Linker.
gtag('set', 'linker', { 'domains': ['actualeducation.net', 'actualofficehours.com'] });
gtag('config', 'AW-16753267045');
gtag('config', 'G-GZ0R7FPPRR');

/* Outbound click conversions.
   Discord, Kudu and Outsmart are other people's sites, so Google Ads cannot
   see a sign-up there. The click that sends a visitor onward is what counts.
   One listener covers every link on every page that loads this file.
   It never touches the click itself: if gtag is blocked, links still work.
   These links open in a new tab, so this page stays open while the event sends. */
(function () {
  var OUTBOUND = [
    { name: 'Discord join',  sendTo: 'AW-16753267045/bncdCMrkg84dEOWiyrQ-',
      match: function (u) {
        // The invite itself, or our own short address that forwards to a Discord invite.
        return (u.hostname === 'discord.gg' && u.pathname.replace(/\/$/, '') === '/s7R9zjSxrA')
            || u.hostname === 'discord.actual.education';
      } },
    { name: 'Math Bootcamp', sendTo: 'AW-16753267045/hSDICM3kg84dEOWiyrQ-',
      match: function (u) { return u.hostname === 'kudu.com' || u.hostname === 'www.kudu.com'; } },
    { name: 'College credit', sendTo: 'AW-16753267045/Nz9kCNDkg84dEOWiyrQ-',
      match: function (u) { return u.hostname === 'go.joinoutsmart.com' && u.pathname.replace(/\/$/, '') === '/actual'; } }
  ];

  function onClick(e) {
    try {
      if (e.type === 'auxclick' && e.button !== 1) return;   // middle click only
      var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
      if (!a) return;
      var u = new URL(a.href, location.href);
      for (var i = 0; i < OUTBOUND.length; i++) {
        if (OUTBOUND[i].match(u)) {
          gtag('event', 'conversion', { 'send_to': OUTBOUND[i].sendTo });
          return;
        }
      }
    } catch (err) { /* tracking must never break a link */ }
  }

  document.addEventListener('click', onClick, true);
  document.addEventListener('auxclick', onClick, true);
})();
