const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../wordpress/mu-plugins/manacost-posthog/bridge.js'), 'utf8');
const KEY = 'phc_testtoken0123456789abcdef';

function element(tag, { attrs = {}, parents = [], href } = {}) {
  const node = {
    tag, attrs, href, children: [], removed: false, id: attrs.id || '',
    getAttribute: name => attrs[name] ?? null,
    setAttribute(name, value) { attrs[name] = value; if (name === 'id') node.id = value; },
    remove() { node.removed = true; },
    // Ancestors are listed nearest first; each entry is a tag, #id, .class or [attribute].
    closest(selector) {
      const chain = [node, ...parents];
      for (const option of selector.split(',').map(s => s.trim())) {
        for (const item of chain) {
          if (item === node ? matches(node, option) : matches(item, option)) return item === node ? node : { tag: item };
        }
      }
      return null;
    },
  };
  return node;
}
function matches(item, selector) {
  if (typeof item === 'string') {
    if (selector.startsWith('[class*="')) return item.startsWith('.') && item.includes(selector.slice(9, -2));
    return item === selector;
  }
  if (selector === 'a[href]') return item.tag === 'a' && Boolean(item.href);
  if (selector === '[data-hs-analytics-consent]') return 'data-hs-analytics-consent' in item.attrs;
  return selector === item.tag;
}

function page({ path = '/', search = '', referrer = '', section = 'home', storage, gpc = false, prerendering = false, plausible, footer = true, copies = 1 } = {}) {
  const sent = [];
  const listeners = {};
  const store = storage || new Map();
  const byId = {};
  const footerNode = footer ? { children: [], appendChild(node) { footerNode.children.push(node); byId[node.id] = node; } } : null;
  const document = {
    readyState: 'complete', referrer, prerendering,
    addEventListener(type, callback) { (listeners[type] ||= []).push(callback); },
    removeEventListener() {},
    getElementById: id => (byId[id] && !byId[id].removed ? byId[id] : null),
    createElement: tag => element(tag),
    body: { children: [], appendChild(node) { document.body.children.push(node); byId[node.id] = node; } },
    querySelector: selector => (selector.includes('.td-sub-footer-copy') ? footerNode : null),
  };
  const window = {
    hsPostHogConfig: { key: KEY, host: 'https://hs-manacost.ru/ph', section },
    localStorage: {
      getItem: key => (store.has(key) ? store.get(key) : null),
      setItem: (key, value) => store.set(key, String(value)),
      removeItem: key => store.delete(key),
    },
    crypto: { randomUUID: () => `00000000-0000-4000-8000-${String(store.size + sent.length + Math.floor(Math.random() * 1e6)).padStart(12, '0')}` },
  };
  if (plausible) window.plausible = plausible;
  const location = { href: `https://hs-manacost.ru${path}${search}`, origin: 'https://hs-manacost.ru', hostname: 'hs-manacost.ru', pathname: path, search };
  const fetch = (url, options) => { sent.push({ url, options, body: JSON.parse(options.body) }); return Promise.resolve({}); };
  window.window = window;
  const context = { window, document, location, navigator: { globalPrivacyControl: gpc }, fetch, URL, URLSearchParams, Uint8Array, Date, JSON, Object, Array, String, Promise };
  for (let i = 0; i < copies; i += 1) runInNewContext(source, context);
  const fire = (type, event) => (listeners[type] || []).forEach(cb => cb(event));
  const click = target => fire('click', { target, preventDefault() {} });
  return { window, document, sent, store, byId, fire, click, footerNode };
}

const consentButton = value => element('button', { attrs: { 'data-hs-analytics-consent': value } });

test('nothing is stored or sent before consent, and the bar is shown', () => {
  const p = page();
  p.window.plausible = function stub() {};
  p.window.plausible('deck_copy_success', { props: { position: 'feed', class: 'mag', mode: 'standard' } });
  assert.equal(p.sent.length, 0);
  assert.equal(p.store.size, 0);
  assert.ok(p.byId['hs-analytics-consent']);
});

test('consent sends an anonymous site_visit without URL, referrer or IP-derived data', () => {
  const p = page({ path: '/deck/secret-path/', search: '?q=private&utm_source=x', referrer: 'https://www.google.com/search?q=private', section: 'decks' });
  p.click(consentButton('granted'));
  assert.equal(p.sent.length, 1);
  const { url, options, body } = p.sent[0];
  assert.equal(url, 'https://hs-manacost.ru/ph/i/v0/e/');
  assert.equal(options.credentials, 'omit');
  assert.equal(options.referrerPolicy, 'no-referrer');
  assert.equal(body.api_key, KEY);
  assert.equal(body.event, 'site_visit');
  assert.match(body.distinct_id, /^[0-9a-f-]{36}$/);
  assert.deepEqual(Object.keys(body.properties).sort(), ['$geoip_disable', '$lib', '$process_person_profile', 'channel', 'section'].sort());
  assert.equal(body.properties.section, 'decks');
  assert.equal(body.properties.channel, 'search');
  assert.equal(body.properties.$process_person_profile, false);
  assert.equal(body.properties.$geoip_disable, true);
  const raw = options.body;
  for (const leak of ['secret-path', 'private', 'google', 'utm_', '$current_url', '$pathname', '$referrer', '$ip']) assert.ok(!raw.includes(leak), leak);
  assert.ok(p.byId['hs-analytics-consent'].removed);
});

test('the anonymous ID is stable across pages for D1/D7/D30 and is deleted on revoke', () => {
  const storage = new Map();
  page({ storage }).click(consentButton('granted'));
  const first = storage.get('hs_ph_id');
  const second = page({ storage, section: 'meta' });
  assert.equal(second.sent.length, 1);
  assert.equal(second.sent[0].body.distinct_id, first);
  assert.ok(!second.byId['hs-analytics-consent']);

  second.window.hsAnalytics.revoke();
  assert.equal(storage.has('hs_ph_id'), false);
  assert.match(storage.get('hs_analytics_consent'), /^denied:/);
  const third = page({ storage });
  assert.equal(third.sent.length, 0);
  assert.ok(!third.byId['hs-analytics-consent']);
  third.window.hsAnalytics.grant();
  assert.notEqual(storage.get('hs_ph_id'), first);
});

test('Global Privacy Control means no bar and no events, and clears an earlier ID', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1'], ['hs_ph_id', '00000000-0000-4000-8000-000000000001']]);
  const p = page({ storage, gpc: true });
  assert.equal(p.sent.length, 0);
  assert.equal(storage.has('hs_ph_id'), false);
  assert.ok(!p.byId['hs-analytics-consent']);
});

test('Plausible keeps every call; only allowlisted events and properties go to PostHog', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const p = page({ storage, section: 'article' });
  p.sent.length = 0;
  // Queue stub as printed by the article and web-vitals scripts.
  p.window.plausible = p.window.plausible || function () { (p.window.plausible.q = p.window.plausible.q || []).push(arguments); };
  p.window.plausible('Article Read', { props: { depth_bucket: '90', author: 'Имя Автора', categories: 'Гайды', content_type: 'article' } });
  p.window.plausible('Web Vital', { props: { metric: 'LCP' } });
  p.window.plausible('vip_cta_click', { u: 'https://hs-manacost.ru/x/?q=1', url: 'https://hs-manacost.ru/x/', props: { position: '2', post_id: '123', article_type: 'locked' } });
  assert.equal(p.window.plausible.q.length, 3);

  // The tracker replays the queue with its own function, then replaces window.plausible.
  const delivered = [];
  const queue = p.window.plausible.q;
  const tracker = function (...args) { delivered.push(args[0]); };
  queue.forEach(args => tracker(...args));
  p.window.plausible = tracker;
  p.window.plausible.l = true;
  p.window.plausible('deck_copy_success', { props: { position: 'feed', class: 'mag', mode: 'standard', deck_id: '77', section: 'decks' } });
  p.window.plausible('bg_filter_apply', { props: { filter: 'hero', sample: '10-49' } });
  p.window.plausible('deck_copy_error', { props: {} });

  assert.deepEqual(delivered, ['Article Read', 'Web Vital', 'vip_cta_click', 'deck_copy_success', 'bg_filter_apply', 'deck_copy_error']);
  assert.deepEqual(p.sent.map(s => s.body.event), ['Article Read', 'vip_cta_click', 'deck_copy_success', 'bg_filter_apply']);
  const props = p.sent.map(s => s.body.properties);
  assert.equal(props[0].depth_bucket, '90');
  assert.equal(props[0].author, undefined);
  assert.equal(props[0].categories, undefined);
  assert.equal(props[1].position, '2');
  assert.equal(props[1].post_id, undefined);
  assert.equal(props[2].class, 'mag');
  assert.equal(props[2].deck_id, undefined);
  assert.equal(props[2].section, 'article');
  assert.equal(props[3].sample, '10-49');
  for (const s of p.sent) assert.ok(!s.options.body.includes('hs-manacost.ru/x'));
});

test('an existing stub is wrapped, and Plausible stays usable without consent', () => {
  const calls = [];
  const p = page({ plausible: (...args) => calls.push(args[0]) });
  p.window.plausible('deck_copy_success', { props: { position: 'feed' } });
  assert.deepEqual(calls, ['deck_copy_success']);
  assert.equal(p.sent.length, 0);
});

test('boosty_click, meta_to_deck and bg_strategy_view', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const meta = page({ storage, section: 'meta', path: '/meta/' });
  meta.click(element('a', { href: 'https://hs-manacost.ru/archetypes/ognennyj-mag/', parents: ['tr', '#hs-meta', 'main'] }));
  meta.click(element('a', { href: 'https://hs-manacost.ru/deck/blood-dk/', parents: ['main'] }));
  meta.click(element('a', { href: 'https://hs-manacost.ru/hearthstone-top-decks/mag/', parents: ['nav', 'header'] }));
  meta.click(element('a', { href: 'https://hs-manacost.ru/archetypes/wild/', parents: ['main'] }));
  meta.click(element('a', { href: 'https://boosty.to/kolodahearthstone', parents: ['.manacost-boosty-promo', 'main'] }));
  meta.click(element('a', { href: 'https://boosty.to/kolodahearthstone', parents: ['footer'] }));
  const events = meta.sent.map(s => [s.body.event, s.body.properties.target || s.body.properties.position || '']);
  assert.deepEqual(events, [['site_visit', ''], ['meta_to_deck', 'archetype'], ['meta_to_deck', 'deck'], ['boosty_click', 'promo'], ['boosty_click', 'footer']]);

  const decks = page({ storage, section: 'decks' });
  decks.click(element('a', { href: 'https://hs-manacost.ru/deck/blood-dk/', parents: ['main'] }));
  assert.deepEqual(decks.sent.map(s => s.body.event), ['site_visit']);

  const detail = page({ storage, section: 'bg_strategies', path: '/battleground/strategies/mehanizmy.html' });
  assert.deepEqual(detail.sent.map(s => [s.body.event, s.body.properties.view]), [['site_visit', undefined], ['bg_strategy_view', 'detail']]);
  assert.ok(!detail.sent[1].options.body.includes('mehanizmy'));
  const list = page({ storage, section: 'bg_strategies', path: '/battleground/strategies/' });
  assert.equal(list.sent[1].body.properties.view, 'list');
});

test('channel is a category only', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const channel = opts => page({ storage, ...opts }).sent[0].body.properties.channel;
  assert.equal(channel({}), 'direct');
  assert.equal(channel({ referrer: 'https://hs-manacost.ru/meta/' }), 'internal');
  assert.equal(channel({ referrer: 'https://yandex.ru/search/?text=x' }), 'search');
  assert.equal(channel({ referrer: 'https://vk.com/manacost' }), 'social');
  assert.equal(channel({ referrer: 'https://example.org/page' }), 'referral');
  assert.equal(channel({ search: '?utm_medium=cpc' }), 'paid');
  assert.equal(channel({ search: '?utm_medium=email' }), 'email');
});

test('a prerendered page sends nothing until it is shown', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const p = page({ storage, prerendering: true });
  assert.equal(p.sent.length, 0);
  p.document.prerendering = false;
  p.fire('prerenderingchange', {});
  assert.deepEqual(p.sent.map(s => s.body.event), ['site_visit']);
});

test('a missing or broken config does nothing', () => {
  const sent = [];
  const window = { plausible: () => {} };
  const before = window.plausible;
  runInNewContext(source, { window, document: {}, location: {}, navigator: {}, fetch: () => sent.push(1) });
  assert.equal(window.plausible, before);
  assert.equal(sent.length, 0);
});

test('the banner names PostHog EU, the browser ID, the actions and the IP, and links the policy', () => {
  const p = page();
  const text = p.byId['hs-analytics-consent'].innerHTML;
  for (const part of ['PostHog', 'ЕС', 'случайный ID', 'копирование колоды', 'IP-адрес', 'Настройки статистики', 'href="/politika-konfidencialnosti/"']) assert.ok(text.includes(part), part);
  assert.ok(!/без[^.]*IP/i.test(text), 'no "without IP" claim');
});

test('a permanent settings control reopens the choice; revoke stops events and deletes the ID', () => {
  const storage = new Map();
  const p = page({ storage });
  const settings = p.byId['hs-analytics-settings'];
  assert.ok(settings && p.footerNode.children.includes(settings), 'in the footer');
  assert.equal(settings.getAttribute('data-hs-analytics-consent'), 'ask');
  p.click(consentButton('granted'));
  assert.equal(p.sent.length, 1);

  p.click(settings);
  assert.ok(p.byId['hs-analytics-consent'] && !p.byId['hs-analytics-consent'].removed);
  assert.ok(p.byId['hs-analytics-consent'].innerHTML.includes('Сейчас: разрешено'));
  p.click(consentButton('granted'));
  assert.equal(p.sent.length, 1, 'granting again does not repeat site_visit');

  p.click(settings);
  p.click(consentButton('denied'));
  assert.equal(storage.has('hs_ph_id'), false);
  p.window.plausible = function stub() {};
  p.window.plausible('deck_copy_success', { props: { position: 'feed' } });
  p.click(element('a', { href: 'https://boosty.to/kolodahearthstone', parents: ['footer'] }));
  assert.equal(p.sent.length, 1, 'nothing after revoke');

  const next = page({ storage });
  assert.ok(next.byId['hs-analytics-settings'], 'control stays after a decision');
  assert.ok(!next.byId['hs-analytics-consent'], 'no bar after a decision');
  assert.equal(next.sent.length, 0);
});

test('without a footer the settings control floats', () => {
  const p = page({ footer: false });
  assert.match(p.byId['hs-analytics-settings'].className, /hs-analytics-settings--floating/);
});

test('a duplicated bridge sends each event once', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const calls = [];
  const p = page({ storage, copies: 2, plausible: name => calls.push(name) });
  assert.deepEqual(p.sent.map(s => s.body.event), ['site_visit']);
  p.window.plausible('deck_copy_success', { props: { position: 'feed' } });
  p.click(element('a', { href: 'https://boosty.to/kolodahearthstone', parents: ['footer'] }));
  assert.deepEqual(p.sent.map(s => s.body.event), ['site_visit', 'deck_copy_success', 'boosty_click']);
  assert.deepEqual(calls, ['deck_copy_success']);
});

test('a stub that already queued calls keeps its queue for the tracker', () => {
  const storage = new Map([['hs_analytics_consent', 'granted:1']]);
  const stub = function () { (stub.q = stub.q || []).push(arguments); };
  stub('Article Read', { props: { depth_bucket: '50' } });
  const p = page({ storage, plausible: stub });
  p.window.plausible('vip_cta_click', { props: { position: '1' } });
  assert.equal(p.window.plausible.q.length, 2);
  assert.equal(p.window.plausible.q, stub.q);
});
