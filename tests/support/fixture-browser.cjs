const { chromium, webkit } = require('playwright');

// Only loopback may reach the network by default. Send everything else to a closed local
// port. Applying this at launch also covers popups, redirects, route.continue()
// and context.request, without disabling the browser cache for performance tests.
const fixtureProxy = Object.freeze({ server: 'http://127.0.0.1:1', bypass: '127.0.0.1,localhost' });

function launchFixtureBrowser({ cardArt = false, engine = 'chromium', ...options } = {}) {
  // The Battlegrounds suites check real portrait dimensions and image decoding.
  const proxy = cardArt
    ? { ...fixtureProxy, bypass: fixtureProxy.bypass + ',art.hearthstonejson.com' }
    : fixtureProxy;
  const browser = engine === 'webkit' ? webkit : chromium;
  return browser.launch({ ...options, proxy });
}

// The authenticated staging smoke loads deployed pages, never local fixture HTML.
function launchStagingBrowser(options) {
  return chromium.launch({ ...options, proxy: { ...fixtureProxy, bypass: 'test.hs-manacost.ru' } });
}

module.exports = { fixtureProxy, launchFixtureBrowser, launchStagingBrowser };
