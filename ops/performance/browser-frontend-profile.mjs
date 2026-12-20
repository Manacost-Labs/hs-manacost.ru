// Discover a current public permalink from the fixture, never follow a supplied origin.
export function findDetailPath(links, kind, origin = 'http://127.0.0.1:8888') {
  const shape = kind === 'deck' ? /^\/deck\/[a-z0-9-]{1,160}\/$/ : /^\/[a-z0-9-]{1,200}\/$/;
  for (const link of links) {
    let url;
    try { url = new URL(link); } catch { continue; }
    if (url.origin !== origin
      || url.username || url.password || url.search || url.hash || !shape.test(url.pathname)
      || url.pathname === '/deck/' || /^\/(?:wp-|account\/|library\/|hearthstone-top-decks\/|reader-api\/)/.test(url.pathname)) continue;
    return url.pathname;
  }
  return null;
}

export function matchesDetailPage(expected, actual, kind, bodyClasses) {
  const requiredClass = kind === 'deck' ? 'single-hs_deck' : 'single-post';
  return expected === actual && bodyClasses.includes(requiredClass);
}

// The first shift starts a session even if it happens during the first second.
export function layoutShiftScore(shifts) {
  let maximum = 0, score = 0, start = null, last = 0;
  for (const { time, value } of shifts) {
    if (start === null || time - last >= 1000 || time - start >= 5000) {
      start = time;
      score = 0;
    }
    last = time;
    score += value;
    maximum = Math.max(maximum, score);
  }
  return maximum;
}

// Serialized into the browser by Playwright; never return element text or URL queries.
export function collectFrontendProfile() {
  const hosts = new Set(['hs-manacost.ru', 'hs-manacost.com',
    'fonts.googleapis.com', 'fonts.gstatic.com', 'api.kolodahs.ru',
    'cards.hearthstonejson.com', 'blz-contentstack-assets.akamaized.net', 'api.hs-manacost.ru', 'art.hearthstonejson.com']);
  const safeResource = value => {
    try {
      const url = new URL(value);
      const local = url.origin === (globalThis.location?.origin ?? 'http://127.0.0.1:8888');
      if (url.username || url.password || (!local && (url.protocol !== 'https:' || !hosts.has(url.hostname)))
        || url.pathname.length > 512
        || (!/\.(?:avif|webp|png|jpe?g|gif|svg|woff2?|ttf|css|js)$/i.test(url.pathname)
          && !/^\/site-media\/(?:(?:primary|secondary)-mark|mark\/\d+(?:\/webp)?)\/$/.test(url.pathname))) return null;
      return { origin: url.origin, path: url.pathname };
    } catch { return null; }
  };
  const timing = entry => ({
    start_ms: Math.round(entry.startTime), response_end_ms: Math.round(entry.responseEnd),
    duration_ms: Math.round(entry.duration), transfer_bytes: entry.transferSize,
    encoded_body_bytes: entry.encodedBodySize,
  });
  // Match the collector's existing vertical image gate without changing it.
  const visibleImages = Array.from(globalThis.document?.querySelectorAll?.('img') ?? [])
    .filter(image => {
      const rect = image.getBoundingClientRect();
      return rect.top < globalThis.innerHeight && rect.bottom > 0 && rect.width > 0 && rect.height > 0;
    });
  const imageResources = predicate => visibleImages.filter(predicate)
    .map(image => safeResource(image.currentSrc || image.src)).filter(Boolean).slice(0, 12);
  const lcp = globalThis.__hsFrontend?.lcpEntry;
  const resources = performance.getEntriesByType('resource');
  const transfer = { images: 0, fonts: 0, styles: 0, scripts: 0 };
  for (const entry of resources) {
    const asset = safeResource(entry.name);
    if (!asset) continue;
    const kind = /\.(?:woff2?|ttf)$/i.test(asset.path) ? 'fonts' : /\.css$/i.test(asset.path) ? 'styles'
      : /\.js$/i.test(asset.path) ? 'scripts' : 'images';
    transfer[kind] += entry.transferSize || 0;
  }
  const match = lcp?.url ? resources.find(entry => entry.name === lcp.url) : null;
  const tag = lcp?.tag;
  return {
    lcp_tag: typeof tag === 'string' && /^[A-Z][A-Z0-9]{0,15}$/.test(tag) ? tag : null,
    lcp_kind: ['text', 'img', 'background-image', 'detached', 'video', 'svg-image'].includes(lcp?.kind) ? lcp.kind : null,
    lcp_loading: ['lazy', 'eager', 'auto'].includes(lcp?.loading) ? lcp.loading : null,
    lcp_fetchpriority: ['high', 'low', 'auto'].includes(lcp?.fetchpriority) ? lcp.fetchpriority : null,
    lcp_resource: safeResource(lcp?.url),
    transfer_by_type: transfer,
    failed_visible_resources: imageResources(image => image.complete && !image.naturalWidth),
    pending_visible_resources: imageResources(image => !image.complete),
    // Cross-origin timing/byte fields may be zero when Timing-Allow-Origin is absent.
    lcp_timing: match && safeResource(match.name) ? timing(match) : null,
    slowest_resources: resources.filter(entry => safeResource(entry.name))
      .sort((left, right) => right.duration - left.duration).slice(0, 12)
      .map(entry => ({ resource: safeResource(entry.name), ...timing(entry) })),
  };
}

// Self-contained for Playwright serialization. Export only geometry and owned
// CSS classes: element text, IDs and arbitrary attributes may contain private data.
export function installFrontendObservers() {
  window.__hsFrontend = { shifts: [], lcp: 0, longTasks: 0 };
  const rectangle = rect => ({ x: rect.x, y: rect.y, width: rect.width, height: rect.height });
  for (const [type, collect] of [
    ['layout-shift', entry => {
      if (entry.hadRecentInput) return;
      window.__hsFrontend.shifts.push({
        time: entry.startTime, value: entry.value,
        sources: Array.from(entry.sources ?? []).slice(0, 8).map(source => ({
          tag: source.node?.tagName ?? null,
          classes: Array.from(source.node?.classList ?? [])
            .filter(name => /^(?:site-|td-|mc-|manacost-)[a-z0-9_-]+$/i.test(name)).slice(0, 8),
          previous: rectangle(source.previousRect), current: rectangle(source.currentRect),
        })),
      });
    }],
    ['largest-contentful-paint', entry => {
      window.__hsFrontend.lcp = entry.startTime;
      window.__hsFrontend.lcpEntry = {
        startTime: entry.startTime, url: entry.url, tag: entry.element?.tagName,
        kind: !entry.element ? 'detached' : !entry.url ? 'text' : entry.element.tagName === 'IMG' ? 'img' : 'background-image',
        loading: entry.element?.getAttribute('loading'), fetchpriority: entry.element?.getAttribute('fetchpriority'),
      };
    }],
    ['longtask', () => { window.__hsFrontend.longTasks++; }],
  ]) {
    try { new PerformanceObserver(list => list.getEntries().forEach(collect)).observe({ type, buffered: true }); } catch {}
  }
}
