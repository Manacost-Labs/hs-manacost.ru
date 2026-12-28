import { createHmac } from 'node:crypto';

const EDITORIAL_ORIGINS = new Map([
  ['https://test.hs-manacost.ru', 'test.hs-manacost.ru'],
  ['https://hs-manacost.ru', 'hs-manacost.ru'],
]);
const LOCAL_EDITORIAL_ORIGINS = new Map([
  ['https://test.hs-manacost.ru', 'http://127.0.0.1:18185'],
  ['https://hs-manacost.ru', 'http://127.0.0.1:18184'],
]);
const ENTITLEMENTS_URL = 'https://hearthpulse.net/identity/reader-entitlements';
const PERMISSIONS_URL = 'https://hearthpulse.net/identity/reader-permissions';
const basic = (name, password) => `Basic ${Buffer.from(`${name}:${password}`).toString('base64')}`;
const exactKeys = (value, keys) => value && Object.getPrototypeOf(value) === Object.prototype
  && Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key));

async function boundedJSON(response, signal) {
  if (response.status !== 200 || !/^application\/json(?:;|$)/i.test(response.headers.get('content-type') ?? '')
    || Number(response.headers.get('content-length') ?? 0) > 32768 || !response.body) throw new Error('Invalid community upstream response');
  const reader = response.body.getReader();
  const chunks = []; let size = 0;
  try {
    while (true) {
      signal.throwIfAborted();
      const { done, value } = await reader.read();
      if (done) break;
      size += value.byteLength;
      if (size > 32768) throw new Error('Community response too large');
      chunks.push(Buffer.from(value));
    }
    signal.throwIfAborted();
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
  } finally { await reader.cancel().catch(() => {}); }
}

function batch(values, valid) {
  if (!Array.isArray(values) || values.length < 1 || values.length > 20
    || new Set(values).size !== values.length || !values.every(valid)) throw new Error('Invalid community batch');
}

/** Inspect decoded UTF-8 once, but store and return the exact WordPress permalink. */
export function validPublicArticlePath(path) {
  if (typeof path !== 'string' || path.length > 2000 || !/^\/(?!\/)[a-z0-9._~!$&'()*+,;=:@%/-]+$/i.test(path)
    || /%2f/i.test(path)) return false;
  try {
    const decoded = decodeURIComponent(path);
    return !/[\\\s?#%\u0000-\u001f\u007f-\u009f\u180e]/.test(decoded) && !/\/\.{1,2}(?:\/|$)/.test(decoded)
      && !/^\/(?:wp-|reader-|account(?:\/|$))/i.test(decoded);
  } catch { return false; }
}

/** One signed read of the loopback WordPress route; the answer always names its site. */
function createEditorialRead({ key, username, password, origin, editorialOrigin }, route, transport) {
  const site = EDITORIAL_ORIGINS.get(origin);
  const localOrigin = LOCAL_EDITORIAL_ORIGINS.get(origin);
  if (typeof key !== 'string' || key.length < 43 || typeof username !== 'string' || !/^[a-z0-9-]{1,64}$/.test(username)
    || typeof password !== 'string' || password.length < 43 || !site || typeof route !== 'string'
    || (editorialOrigin !== undefined && editorialOrigin !== localOrigin)) throw new Error('Editorial configuration invalid');
  const url = `${localOrigin}/wp-json${route}`;
  return async (input, field, parent = AbortSignal.timeout(2000)) => {
    const signal = AbortSignal.any([parent, AbortSignal.timeout(2000)]);
    const body = JSON.stringify(input); const timestamp = String(Math.floor(Date.now() / 1000));
    const signature = createHmac('sha256', key).update(`POST\n${route}\n${timestamp}\n${body}`).digest('hex');
    const response = await transport(url, { method: 'POST', redirect: 'error', signal, body,
      headers: { authorization: basic(username, password), 'content-type': 'application/json',
        'x-reader-time': timestamp, 'x-reader-signature': signature } });
    const data = await boundedJSON(response, signal);
    if (!exactKeys(data, ['site', field]) || data.site !== site || !Array.isArray(data[field])) throw new Error('Invalid editorial response');
    return data[field];
  };
}

/** Only an authenticated, freshly checked editorial response can permit article data. */
function createArticleClient(config, route, transport = fetch) {
  const read = createEditorialRead(config, route, transport);
  return {
    async get(ids, parent) {
      batch(ids, id => Number.isSafeInteger(id) && id > 0);
      const threads = await read({ ids }, 'threads', parent);
      if (threads.length !== ids.length) throw new Error('Invalid editorial response');
      const result = new Map();
      for (let index = 0; index < ids.length; index++) {
        const item = threads[index];
        if (item?.postId !== ids[index] || typeof item.allowed !== 'boolean'
          || !exactKeys(item, item.allowed ? ['postId', 'allowed', 'title', 'path'] : ['postId', 'allowed'])) throw new Error('Invalid editorial record');
        if (item.allowed && (typeof item.title !== 'string' || item.title.length > 1000
          || !validPublicArticlePath(item.path))) throw new Error('Invalid article location');
        result.set(item.postId, item);
      }
      return result;
    },
  };
}

/** Discussion eligibility is independent of whether the post can be bookmarked. */
export function createEditorialClient(config, transport = fetch) {
  return createArticleClient(config, '/manacost-reader/v1/threads', transport);
}

/** Saving an article uses its own editorial predicate and never trusts a browser title/path. */
export function createFavoriteEditorialClient(config, transport = fetch) {
  return createArticleClient(config, '/manacost-reader/v1/favorites', transport);
}

/**
 * Profile numbers of the people who write for the site, set in their WordPress user cards.
 *
 * A mark beside a name and nothing more: it never grants a right. The list is read again in the background, and a
 * failed read keeps the last good list, so comments wait for it only right after a start of the service.
 */
export function createSiteAuthorsClient(config, transport = fetch, now = Date.now) {
  const read = createEditorialRead(config, '/manacost-reader/v1/threads', transport);
  let numbers = new Set(), due = 0, ready = false, loading = null;
  async function load() {
    due = now() + 60000;
    try {
      const authors = await read({ authors: true }, 'authors');
      if (authors.length > 200 || !authors.every(number => Number.isSafeInteger(number) && number > 0)) return;
      numbers = new Set(authors); ready = true; due = now() + 600000;
    } catch { /* The next read is in a minute. */ } finally { loading = null; }
  }
  return {
    async get(signal = AbortSignal.timeout(2000)) {
      if (!loading && now() >= due) loading = load();
      if (loading && !ready && !signal.aborted) {
        await Promise.race([loading, new Promise(resolve => signal.addEventListener('abort', resolve, { once: true }))]);
      }
      return numbers;
    },
  };
}

/** Current canonical roles, never a cached token/browser claim. Failure denies privileged operations. */
export function createReaderPermissionsClient({ clientId, clientSecret }, transport = fetch) {
  if (!['manacost-reader-staging', 'manacost-reader-production'].includes(clientId)
    || typeof clientSecret !== 'string' || clientSecret.length < 43) throw new Error('Permissions configuration invalid');
  return {
    async get(subjects, parent = AbortSignal.timeout(2000)) {
      batch(subjects, subject => typeof subject === 'string' && /^[A-Za-z0-9_-]{1,128}$/.test(subject));
      const signal = AbortSignal.any([parent, AbortSignal.timeout(2000)]);
      const response = await transport(PERMISSIONS_URL, { method: 'POST', redirect: 'error', signal,
        headers: { authorization: basic(clientId, clientSecret), 'content-type': 'application/json' }, body: JSON.stringify({ subjects }) });
      const data = await boundedJSON(response, signal);
      if (!exactKeys(data, ['permissions']) || !Array.isArray(data.permissions) || data.permissions.length !== subjects.length) throw new Error('Invalid permissions response');
      const result = new Map();
      for (let index = 0; index < subjects.length; index++) {
        const item = data.permissions[index];
        if (!exactKeys(item, ['subject', 'canModerateComments']) || item.subject !== subjects[index]
          || typeof item.canModerateComments !== 'boolean') throw new Error('Invalid permissions record');
        result.set(item.subject, item.canModerateComments);
      }
      return result;
    },
  };
}

/** The title is optional decoration, never access control; an answer past its own validity counts as unknown. */
export function createPaidTitleClient({ clientId, clientSecret }, transport = fetch) {
  if (!['manacost-reader-staging', 'manacost-reader-production'].includes(clientId)
    || typeof clientSecret !== 'string' || clientSecret.length < 43) throw new Error('Paid title configuration invalid');
  async function read(subjects, parent = AbortSignal.timeout(2000)) {
    batch(subjects, subject => typeof subject === 'string' && /^[A-Za-z0-9_-]{1,128}$/.test(subject));
    const signal = AbortSignal.any([parent, AbortSignal.timeout(2000)]);
    const response = await transport(ENTITLEMENTS_URL, { method: 'POST', redirect: 'error', signal,
      headers: { authorization: basic(clientId, clientSecret), 'content-type': 'application/json' }, body: JSON.stringify({ subjects }) });
    const data = await boundedJSON(response, signal); const now = Date.now();
    if (!exactKeys(data, ['entitlements']) || !Array.isArray(data.entitlements) || data.entitlements.length !== subjects.length) throw new Error('Invalid entitlements response');
    return data.entitlements.map((item, index) => {
      if (!exactKeys(item, ['subject', 'paid', 'checkedAt', 'validUntil']) || item.subject !== subjects[index]
        || typeof item.paid !== 'boolean') throw new Error('Invalid entitlements record');
      const fresh = Number.isSafeInteger(item.checkedAt) && Number.isSafeInteger(item.validUntil)
        && item.checkedAt <= now && item.checkedAt > now - 1800000 && item.validUntil > now
        && item.validUntil <= item.checkedAt + 1800000;
      return { subject: item.subject, paid: item.paid, fresh };
    });
  }
  return {
    async get(subjects, parent) {
      try {
        const records = await read(subjects, parent);
        // Unknown subscription evidence must not enable ads for a paid reader.
        return new Map(records.every(item => item.fresh) ? records.map(item => [item.subject, item.paid]) : []);
      } catch { return new Map(); }
    },
    /** For the crown: a reader without a confirmed subscription has none, and does not hide the crowns of others. */
    async shown(subjects, parent) {
      return new Map((await read(subjects, parent)).map(item => [item.subject, item.fresh && item.paid]));
    },
  };
}

/**
 * Roles for display only: the crown, the administrator mark and the name styles of other readers.
 *
 * The identity service is on another host and may answer slower than comments can wait. An answer is kept, and one
 * older than five minutes is shown once more while a new one is read. Rights never use it: moderation, profile saves
 * and advertising ask the client itself every time.
 *
 * @param ask Reads the roles of up to 20 readers; it throws when the answer is not known.
 */
export function createRoleMarks(ask, now = Date.now) {
  const known = new Map(), reading = new Map();
  const age = subject => known.has(subject) ? now() - known.get(subject).at : Infinity;
  async function read(subjects) {
    await null; // The caller notes this read before it can end.
    try {
      for (const [subject, value] of await ask(subjects, AbortSignal.timeout(2000))) {
        known.delete(subject); known.set(subject, { value, at: now() });
      }
      // The oldest answers come first.
      for (const subject of known.keys()) {
        if (known.size <= 5000 && age(subject) <= 21600000) break;
        known.delete(subject);
      }
    } catch { /* The next view asks again. */ } finally { for (const subject of subjects) reading.delete(subject); }
  }
  return {
    async get(subjects, signal = AbortSignal.timeout(2000)) {
      const due = subjects.filter(subject => age(subject) > 300000 && !reading.has(subject));
      if (due.length) { const task = read(due); for (const subject of due) reading.set(subject, task); }
      const shown = subject => age(subject) <= 21600000;
      const missing = new Set(subjects.filter(subject => !shown(subject)).map(subject => reading.get(subject)).filter(Boolean));
      if (missing.size && !signal.aborted) {
        await Promise.race([Promise.all(missing), new Promise(resolve => signal.addEventListener('abort', resolve, { once: true }))]);
      }
      return new Map(subjects.filter(shown).map(subject => [subject, known.get(subject).value]));
    },
  };
}
