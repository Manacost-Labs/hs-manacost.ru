import { fixtureProxy } from '../../tests/support/fixture-browser.cjs';

// The integration runner generates a fresh password and publishes this post on its own port.
// Refuse URL overrides and verify the actual fixture before submitting credentials or writing.
export async function integrationOrigin(env = process.env) {
  const origin = 'http://127.0.0.1:' + env.WP_TEST_PORT;
  const id = env.WP_TEST_POST_ID;
  if (env.WP_TEST_BASE_URL !== undefined || env.HS_MEDIA_TEST_DISPOSABLE !== '1'
    || !isIntegrationOrigin(origin)
    || !/^[1-9]\d*$/.test(id) || !Number.isSafeInteger(Number(id))
    || env.WP_TEST_ADMIN_USER !== 'integration-admin' || !env.WP_TEST_ADMIN_PASSWORD) {
    throw new Error('Disposable integration WordPress required');
  }
  const response = await fetch(origin + '/wp-json/wp/v2/posts/' + id + '?_fields=id,link,status', {
    redirect: 'error', signal: AbortSignal.timeout(10000),
  });
  const post = response.ok && await response.json();
  if (post?.id !== Number(id) || post.status !== 'publish' || post.link !== origin + '/integration-article/') {
    throw new Error('Integration article missing or mismatched');
  }
  return origin;
}

export function isIntegrationOrigin(value) {
  return /^http:\/\/127\.0\.0\.1:[1-9]\d{3,4}$/.test(value)
    && Number(value.split(':').at(-1)) >= 1024 && Number(value.split(':').at(-1)) <= 65535;
}

export async function fixtureContext(browser, origin, options = {}) {
  if (!isIntegrationOrigin(origin)) throw new Error('Disposable loopback origin required');
  // Playwright routing turns off the HTTP cache. Narrow the fixture proxy bypass
  // to this single port instead, including redirects and popup navigations.
  return browser.newContext({
    viewport: { width: 1440, height: 900 }, locale: 'ru-RU', timezoneId: 'Europe/Moscow',
    reducedMotion: 'reduce', serviceWorkers: 'block', ...options,
    proxy: { ...fixtureProxy, bypass: '<-loopback>,' + new URL(origin).host },
  });
}
