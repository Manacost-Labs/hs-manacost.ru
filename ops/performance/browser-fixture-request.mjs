// Retry only a browser-level network-change failure on idempotent navigation.
// Forms, uploads, fetch mutations and HTTP/authentication failures are not retried.
export async function navigateWithNetworkRecovery(page, url, options) {
  for (let retries = 0; ; retries++) {
    try {
      return { response: await page.goto(url, options), retries };
    } catch (error) {
      if (retries >= 2 || !String(error?.message).includes('net::ERR_NETWORK_CHANGED')) throw error;
      await page.waitForTimeout((retries + 1) * 1000);
    }
  }
}

// A lost read can be repeated on the same authenticated document. A mutation is sent once.
export async function fixtureRequest(method, send, page) {
  for (let attempt = 0; ; attempt++) {
    try {
      return await send();
    } catch (error) {
      if (method !== 'GET' || attempt >= 2 || !/Failed to fetch|ERR_NETWORK_CHANGED|ERR_CONNECTION_RESET/.test(error.message)) throw error;
      await page.waitForTimeout(500 * (attempt + 1));
    }
  }
}

// Keep Chromium's host resolver, user agent and authenticated cookies for cleanup.
// The caller owns this separate, static nonce document and closes it afterwards.
export async function createBrowserFixtureRequest(page, baseURL) {
  const nonceURL = new URL('/wp-admin/admin-ajax.php?action=rest-nonce', baseURL).href;
  const { response: initial } = await navigateWithNetworkRecovery(page, nonceURL, { waitUntil: 'domcontentloaded', timeout: 30_000 });
  if (!initial) throw new Error('Fixture nonce response unavailable');
  return {
    async fetch(url, options) {
      if (url === nonceURL && options.method === 'GET') return initial;
      const result = await fixtureRequest(options.method, () => page.evaluate(async ({ url, method, headers, timeout }) => {
        const response = await fetch(url, {
          method, headers, redirect: 'manual', cache: 'no-store', signal: AbortSignal.timeout(timeout),
        });
        return { status: response.status, body: await response.text() };
      }, { url, method: options.method, headers: options.headers, timeout: options.timeout }), page);
      return {
        status: () => result.status,
        ok: () => result.status >= 200 && result.status < 300,
        text: async () => result.body,
        json: async () => JSON.parse(result.body),
      };
    },
  };
}

// Stable labels explain failures without exporting URLs, credentials or response text.
export function classifyDiagnosticFailure(error) {
  const message = typeof error?.message === 'string' ? error.message : '';
  const patterns = [
    [/ERR_NETWORK_CHANGED/, 'network-change'],
    [/Execution context was destroyed/, 'navigation-context-lost'],
    [/interrupted by another navigation/, 'navigation-interrupted'],
    [/performance probe is unavailable/, 'probe-unavailable'],
    [/returned HTTP/, 'http-error'],
    [/round-trip|content changed|content was modified/, 'roundtrip-mismatch'],
  ];
  return patterns.find(([pattern]) => pattern.test(message))?.[1]
    ?? (error?.name === 'TimeoutError' ? 'timeout' : 'other');
}

// Observe one browser mutation. Never replay a POST with an unknown outcome.
// The caller retains only bounded metadata, never a request, URL or response body.
export async function observePost(page, endpoint, trigger, trace, onResponse = () => {}) {
  let sent;
  const onRequest = request => {
    if (request.method() !== 'POST' || request.url().split('?')[0] !== endpoint) return;
    trace.requests++;
    sent ??= request;
  };
  const onFailure = request => {
    if (request !== sent) return;
    trace.transport = request.failure()?.errorText?.match(/^net::ERR_[A-Z_]{1,60}$/)?.[0] ?? 'failed';
  };
  trace.requests = 0;
  page.on('request', onRequest);
  page.on('requestfailed', onFailure);
  try {
    const [response] = await Promise.all([
      page.waitForResponse(result => sent && result.request() === sent, { timeout: 60_000 })
        .then(result => {
          onResponse();
          trace.status = result.status();
          return result;
        }),
      trigger(),
    ]);
    if (trace.requests !== 1) throw new Error('Unexpected duplicate POST');
    return response;
  } finally {
    page.off('request', onRequest);
    page.off('requestfailed', onFailure);
  }
}
