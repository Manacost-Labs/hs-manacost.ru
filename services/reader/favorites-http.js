import { interestSettings, recordActivity, setInterests, trackInterest } from './reading-interests.js';
import { readControlInput } from './community-controls-http.js';
import { ReaderCommentError, fail } from './community-errors.js';
import { verifiedReader, verifiedWriter } from './profile-http.js';
import { requireSameSession } from './community-session.js';

const favoriteRoute = /^\/reader-api\/v1\/favorites\/([1-9][0-9]{0,15})$/;
const listRoute = '/reader-api/v1/favorites';
const maxEditorialBatches = 2;

async function noBody(request) {
  if (Number(request.headers.get('content-length') ?? 0) > 0) return false;
  const reader = request.body?.getReader();
  if (!reader) return true;
  try {
    const { done, value } = await reader.read();
    return done || !value?.byteLength;
  } finally {
    await reader.cancel().catch(() => {});
    reader.releaseLock();
  }
}

/** Private favorites API. Article identity comes exclusively from signed WordPress metadata. */
export function createFavoriteRoutes({ community, store, profiles, identity, validWrite, json, csrf }) {
  if (!community?.favorites || !community.favoriteEditorial) return async () => null;
  const { favorites, favoriteEditorial, history } = community;
  async function reader(id, signal, writer = false) {
    const verified = writer ? await verifiedWriter(store, identity, id, signal) : await verifiedReader(store, identity, id, signal);
    if (!verified) fail(401, 'not_authenticated');
    requireSameSession(store, id, verified.session, signal);
    const profile = profiles.getOrCreate(verified.session.userId, writer ? undefined : verified.profile.displayName);
    return { session: verified.session, profile };
  }
  // The account opts into one editorial batch. The homepage only needs IDs.
  async function historyPage(offset, id, session, profile, signal) {
    if (!/^(0|20|40|60|80)$/.test(offset)) fail(400, 'invalid_input');
    const start = Number(offset);
    const postIds = profile ? history.list(profile.id) : [];
    const page = postIds.slice(start, start + 20);
    const articles = page.length ? await favoriteEditorial.get(page, signal) : new Map();
    requireSameSession(store, id, session, signal);
    const items = [];
    for (const postId of page) {
      const article = articles.get(postId);
      if (article?.allowed !== true) continue;
      items.push({ postId, title: article.title, path: article.path, saved: favorites.status(session.userId, profile.id, postId) });
    }
    return json(200, { items, nextOffset: postIds.length > start + 20 ? start + 20 : null });
  }
  async function readingHistory(request, url, id, signal) {
    const { method } = request;
    if (!['GET', 'PUT', 'DELETE'].includes(method)) return null;
    if (!store.getSession(id)) fail(401, 'not_authenticated');
    if (method !== 'GET' && !validWrite(request, id)) fail(403, 'invalid_request');
    if (url.search || method === 'DELETE' && !await noBody(request)) fail(400, 'invalid_input');
    const view = request.headers.get('x-reader-interests');
    const offset = request.headers.get('x-reader-history-offset');
    if (view !== null && (offset !== null || !(
      (view === 'v1' && method !== 'DELETE') || (view === 'home' && method === 'GET')
      || (['signal', 'time'].includes(view) && method === 'PUT')
    ))) fail(400, 'invalid_input');
    const field = { v1: 'enabled', signal: 'signal', time: 'seconds' }[view] ?? 'postId';
    const input = method === 'PUT' ? await readControlInput(request, field) : null;
    if (field === 'enabled' && input && typeof input.enabled !== 'boolean') fail(400, 'invalid_input');
    if (view === 'time' && (!Number.isInteger(input.seconds) || input.seconds < 1 || input.seconds > 30)) fail(400, 'invalid_input');
    const postId = input?.postId;
    if (method === 'PUT' && field === 'postId' && (!Number.isSafeInteger(postId) || postId < 1)) fail(400, 'invalid_input');
    const verified = await verifiedWriter(store, identity, id, signal);
    if (!verified) fail(401, 'not_authenticated');
    const { session } = verified;
    const articles = postId ? await favoriteEditorial.get([postId], signal) : null;
    requireSameSession(store, id, session, signal);
    const profile = profiles.row(session.userId);
    if (view === 'time') {
      if (!profile || request.headers.get('x-reader-profile') !== profile.id) fail(409, 'profile_changed');
      recordActivity(history.db, profile.id, input.seconds, history.now());
      return json(200, { ok: true });
    }
    if (view === 'signal') {
      if (!profile) fail(404, 'not_found');
      trackInterest(history.db, profile.id, input.signal, history.now());
      return json(200, { ok: true });
    }
    if (view === 'v1') {
      if (!profile) fail(404, 'not_found');
      const owner = request.headers.get('x-reader-profile');
      if (owner !== null && owner !== profile.id) fail(409, 'profile_changed');
      if (input) setInterests(history.db, profile.id, input.enabled, history.now());
      return json(200, interestSettings(history.db, profile.id, history.now()));
    }
    if (method === 'GET' && offset !== null) return historyPage(offset, id, session, profile, signal);
    if (method === 'GET') {
      const data = { postIds: profile ? history.list(profile.id) : [], favoriteClass: profile?.favorite_class ?? null, csrfToken: csrf(id) };
      if (view === 'home') data.weights = profile ? interestSettings(history.db, profile.id, history.now()).weights : {};
      return json(200, data);
    }
    if (method === 'DELETE') {
      if (profile) history.clear(profile.id);
    } else {
      if (articles.get(postId)?.allowed !== true) fail(404, 'not_found');
      const interestKey = history.record(profile?.id ?? profiles.getOrCreate(session.userId).id, postId);
      return json(200, { ok: true, interestKey });
    }
    return json(200, { ok: true });
  }
  return async (request, url, id, signal) => {
    const match = url.pathname.match(favoriteRoute);
    const list = url.pathname === listRoute;
    try {
      if (history && url.pathname === '/reader-api/v1/reading-history') return await readingHistory(request, url, id, signal);
      if (!match && !list) return null;
      if (list) {
        if (request.method !== 'GET' || [...url.searchParams.keys()].some(key => key !== 'cursor') || url.searchParams.getAll('cursor').length > 1) return null;
        if (!store.getSession(id)) fail(401, 'not_authenticated');
        const { session, profile } = await reader(id, signal);
        const supportsPosition = request.headers.get('x-reader-favorites-cursor') === 'v1';
        // Keep private search terms out of URLs and access logs.
        let search;
        try { search = decodeURIComponent(request.headers.get('x-reader-favorites-search') ?? '').trim(); }
        catch { fail(400, 'invalid_input'); }
        let cursor = url.searchParams.get('cursor');
        const items = [];
        // Skip a fully withdrawn batch without letting a large list monopolize the request.
        for (let batch = 0; batch < maxEditorialBatches; batch++) {
          const page = favorites.list(session.userId, profile.id, { cursor, search });
          cursor = page.nextCursor;
          if (!page.items.length) break;
          const articles = await favoriteEditorial.get(page.items.map(item => item.postId), signal);
          requireSameSession(store, id, session, signal);
          for (const favorite of page.items) {
            const article = articles.get(favorite.postId);
            if (article?.allowed === false) {
              // A newer bookmark for the same post may have replaced this one during the request.
              favorites.remove(session.userId, profile.id, favorite.postId, favorite.id);
            } else if (article?.allowed === true) {
              const reconciled = favorites.reconcile(session.userId, profile.id, favorite.id, article);
              // Older tabs reject the entire page for one percent-encoded permalink.
              if (reconciled && (supportsPosition || !reconciled.path.includes('%'))) items.push(reconciled);
            } else {
              fail(503, 'comments_unavailable');
            }
          }
          if (items.length || !cursor) break;
        }
        // Older open account pages validate every continuation as a bookmark UUID.
        // Never substitute the ID of an unpublished or concurrently removed row.
        const nextCursor = cursor && !supportsPosition ? items.at(-1)?.id ?? null : cursor;
        return json(200, { items, nextCursor });
      }
      const postId = Number(match[1]);
      if (!Number.isSafeInteger(postId) || postId < 1 || url.search) fail(400, 'invalid_input');
      if (!['GET', 'PUT', 'DELETE'].includes(request.method)) return null;
      if (!store.getSession(id)) fail(401, 'not_authenticated');
      if (request.method !== 'GET' && !validWrite(request, id)) fail(403, 'invalid_request');
      if (request.method !== 'GET' && !await noBody(request)) fail(400, 'invalid_input');
      const current = await reader(id, signal, request.method !== 'GET');
      if (request.method === 'GET') {
        const articles = await favoriteEditorial.get([postId], signal);
        requireSameSession(store, id, current.session, signal);
        if (articles.get(postId)?.allowed !== true) fail(404, 'not_found');
        return json(200, { saved: favorites.status(current.session.userId, current.profile.id, postId), csrfToken: csrf(id) });
      }
      if (request.method === 'DELETE') {
        return json(200, favorites.remove(current.session.userId, current.profile.id, postId));
      }
      const articles = await favoriteEditorial.get([postId], signal);
      requireSameSession(store, id, current.session, signal);
      const article = articles.get(postId);
      if (!article?.allowed) fail(404, 'not_found');
      return json(201, { postId, saved: true, favorite: favorites.save(current.session.userId, current.profile.id, article) });
    } catch (error) {
      const response = json(error instanceof ReaderCommentError ? error.status : 503,
        { error: error instanceof ReaderCommentError ? error.code : 'comments_unavailable' });
      if (response.status === 429) response.headers.set('Retry-After', '60');
      return response;
    }
  };
}
