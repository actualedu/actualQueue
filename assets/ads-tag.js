/* Google Ads conversion measurement for Office Hours.
   Loaded on every student-facing page, right after gtag.js.

   Only conversion counting is wanted: no remarketing, no enhanced
   conversions, and no personal data is ever passed to gtag().

   Consent (Consent Mode v2):
   - Ad personalization is off for everyone; the audience includes minors.
   - Visitors in the EEA, the UK and Switzerland default to "denied" for all
     ad storage. There is no consent banner, so it stays denied for them.
   The consent calls must stay above the 'js' and 'config' calls. */
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}

gtag('consent', 'default', {
  'ad_storage': 'granted',
  'ad_user_data': 'granted',
  'ad_personalization': 'denied',
  'analytics_storage': 'denied'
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

gtag('js', new Date());
gtag('config', 'AW-16753267045');
