const { chromium, firefox, webkit } = require('playwright');

// Only loopback may reach the network by default. Send everything else to a closed local
// port. Applying this at launch also covers popups, redirects, route.continue()
// and context.request, without disabling the browser cache for performance tests.
const fixtureProxy = Object.freeze({ server: 'http://127.0.0.1:1', bypass: '127.0.0.1,localhost' });

function launchFixtureBrowser({ cardArt = false, engine = 'chromium', ...options } = {}) {
  // The Battlegrounds suites check real portrait dimensions and image decoding.
  const proxy = cardArt
    ? { ...fixtureProxy, bypass: fixtureProxy.bypass + ',art.hearthstonejson.com' }
    : fixtureProxy;
  const engines = { firefox, webkit };
  return (engines[engine] || chromium).launch({ ...options, proxy });
}

module.exports = { fixtureProxy, launchFixtureBrowser };
