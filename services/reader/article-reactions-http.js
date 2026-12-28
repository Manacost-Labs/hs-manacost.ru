import { createHash, randomBytes } from 'node:crypto';
import { guestMark, readerMark } from './article-reactions.js';
import { readControlInput } from './community-controls-http.js';
import { ReaderCommentError, fail } from './community-errors.js';
import { requireSameSession } from './community-session.js';
import { verifiedWriter } from './profile-http.js';

const route = /^\/reader-api\/v1\/threads\/([1-9][0-9]{0,15})\/reactions$/;
const VISITOR_COOKIE = '__Host-manacost_visitor';
const HOUR = 3_600_000;
/** How long the counts wait for the account before they go out without the reader's own choice. */
const OWN_CHOICE_MS = 1500;
const sha256 = value => createHash('sha256').update(value).digest('hex');

/**
 * Counts attempts in memory only. Addresses are hashed with a salt that dies with the process and are
 * never written down. The numbers are wide: one mobile network or one of our own nodes is many readers.
 * A full memory forgets its oldest name: strangers must not be able to switch the reactions off for all.
 */
export function createReactionLimits({ now = Date.now, capacity = 20_000 } = {}) {
  const salt = randomBytes(16), seen = new Map();
  let swept = now();
  return function take(key, most, windowMs) {
    const at = now();
    if (at - swept > HOUR) { swept = at; for (const [name, entry] of seen) if (entry.until <= at) seen.delete(name); }
    const name = createHash('sha256').update(salt).update(key).digest('base64url');
    const entry = seen.get(name);
    if (entry && entry.until > at) { if (++entry.n > most) fail(429, 'reaction_rate_limited'); return; }
    seen.delete(name);
    if (seen.size >= capacity) seen.delete(seen.keys().next().value);
    seen.set(name, { n: 1, until: at + windowMs });
  };
}

/** Reactions at the end of an article. A guest may react too; the cookie appears with the first reaction. */
export function createArticleReactionRoutes({ community, store, profiles, identity, origin, validWrite, json, readCookie,
  readers = createReactionLimits(), guests = createReactionLimits(), days = createReactionLimits() }) {
  const reactions = community?.comments?.articleReactions;
  if (!reactions || !profiles) return async () => null;
  const { editorial } = community;

  async function read(request, postId, id, signal) {
    const visitor = readCookie(request, VISITOR_COOKIE);
    const who = visitor ? [guestMark(sha256(visitor))] : [];
    if (store.getSession(id)) {
      // The counts are public. Trouble or delay with the account hides only the reader's own choice.
      const soon = AbortSignal.any([signal, AbortSignal.timeout(OWN_CHOICE_MS)]);
      const late = new Promise((resolve, reject) => soon.addEventListener('abort', () => reject(soon.reason), { once: true }));
      signal.throwIfAborted();
      const verified = await Promise.race([verifiedWriter(store, identity, id, soon), late]).catch(() => null);
      signal.throwIfAborted();
      const profile = verified && profiles.row(verified.session.userId);
      if (profile) who.unshift(readerMark(profile.id));
    }
    return json(200, { reactions: reactions.summary(postId, who) });
  }

  async function write(request, postId, id, signal) {
    const signedIn = Boolean(store.getSession(id));
    const site = request.headers.get('sec-fetch-site');
    if (signedIn ? !validWrite(request, id) : request.headers.get('origin') !== origin
      || (site !== null && site !== 'same-origin') || request.headers.get('x-reader-reaction') !== '1') fail(403, 'invalid_request');
    const address = request.headers.get('x-real-ip') ?? '';
    if (signedIn) readers(id, 120, HOUR); else guests(`write ${address}`, 600, HOUR);
    const { reaction } = await readControlInput(request, 'reaction');
    const [articles, verified] = await Promise.all([editorial.get([postId], signal),
      signedIn ? verifiedWriter(store, identity, id, signal) : null]);
    signal.throwIfAborted();
    if (signedIn && !verified) fail(401, 'not_authenticated');
    if (articles.get(postId)?.allowed !== true) fail(404, 'not_found');
    if (signedIn) requireSameSession(store, id, verified.session, signal);

    let visitor = readCookie(request, VISITOR_COOKIE);
    const fresh = !signedIn && !visitor && reaction !== null;
    if (fresh) visitor = randomBytes(32).toString('base64url');
    const who = [...(signedIn ? [readerMark(profiles.getOrCreate(verified.session.userId).id)] : []),
      ...(visitor ? [guestMark(sha256(visitor))] : [])];
    // Nothing was chosen here before, so there is nothing to take back.
    if (!who.length) return json(200, { reactions: reactions.summary(postId) });
    const response = json(200, { reactions: reactions.set(postId, reaction, who, () => {
      // Whoever drops the cookie each time is still one address.
      if (signedIn) return;
      // The day comes first and has a memory of its own: the names of articles must not push it out.
      days(address, 300, 24 * HOUR);
      guests(`article ${postId} ${address}`, 60, 24 * HOUR);
    }) });
    if (fresh) response.headers.append('Set-Cookie', `${VISITOR_COOKIE}=${visitor}; Max-Age=31536000; Path=/; HttpOnly; Secure; SameSite=Lax`);
    return response;
  }

  return async (request, url, id, signal) => {
    const match = url.pathname.match(route);
    if (!match || !['GET', 'PUT'].includes(request.method)) return null;
    try {
      const postId = Number(match[1]);
      if (!Number.isSafeInteger(postId) || url.search) fail(400, 'invalid_input');
      return await (request.method === 'GET' ? read : write)(request, postId, id, signal);
    } catch (error) {
      const known = error instanceof ReaderCommentError;
      const response = json(known ? error.status : 503, { error: known ? error.code : 'comments_unavailable' });
      if (response.status === 429) response.headers.set('Retry-After', '60');
      return response;
    }
  };
}
