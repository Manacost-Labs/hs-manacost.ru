import { createHmac, randomBytes, timingSafeEqual } from 'node:crypto';
import { ReaderAuthorizationDenied, ReaderValidationError } from './core.js';
import { createProfileRoutes, verifiedReader, verifiedWriter } from './profile-http.js';
import { createCommentRoutes } from './comments-http.js';
import { createCommunityControlRoutes } from './community-controls-http.js';
import { createArticleReactionRoutes } from './article-reactions-http.js';
import { createCommentAttachmentRoutes } from './comment-attachments-http.js';
import { activityEnabled } from './reading-interests.js';
import { createFavoriteRoutes } from './favorites-http.js';
import { ReaderSessionEnded, SESSION_TTL } from './session-tokens.js';
import { ReaderMetrics } from './metrics.js';

const SESSION_COOKIE = '__Host-manacost_reader';
const accountReads = new Set(['/reader-api/v1/reading-history', '/reader-api/v1/favorites', '/reader-api/v1/community/activity', '/reader-api/v1/community/me']);
const ATTEMPT_COOKIE = '__Host-manacost_reader_login';
const TTL = 300_000;
const securityHeaders = { 'Cache-Control': 'private, no-store', Pragma: 'no-cache',
  'Referrer-Policy': 'no-referrer', 'X-Robots-Tag': 'noindex, nofollow',
  'X-Content-Type-Options': 'nosniff', 'Content-Security-Policy': "default-src 'none'; frame-ancestors 'none'" };
const json = (status, body) => Response.json(body, { status, headers: securityHeaders });
const redirect = location => new Response(null, { status: 303, headers: { ...securityHeaders, Location: String(location) } });
const loginCookie = (value, maxAge = 300) => `${ATTEMPT_COOKIE}=${value}; Max-Age=${maxAge}; Path=/; HttpOnly; Secure; SameSite=Lax`;
function readCookie(request, name) {
  const values = (request.headers.get('cookie') ?? '').split(';').map(part => part.trim()).filter(part => part.startsWith(`${name}=`));
  if (values.length !== 1) return '';
  const value = values[0].slice(name.length + 1);
  return /^[A-Za-z0-9_-]{43}$/.test(value) ? value : '';
}
const matches = (left, right) => typeof left === 'string' && Buffer.byteLength(left) === Buffer.byteLength(right)
  && timingSafeEqual(Buffer.from(left), Buffer.from(right));
const boundedText = (value, limit) => typeof value === 'string' && value.length > 0 && value.length <= limit;
function queueUnusedTokens(store, result, ttlMs) {
  for (const token of [result?.refreshToken, result?.accessToken]) {
    if (boundedText(token, 16384)) store.queueRevocation(token, store.now() + ttlMs);
  }
}

/** Same-origin HTTP boundary; refresh credentials stay encrypted on the server. */
export function createReaderHandler({ origin, store, identity, csrfKey, profiles, community, communityProductionEnabled = false, metrics = new ReaderMetrics(), mcpOAuth = null }) {
  if (new URL(origin).origin !== origin || !origin.startsWith('https://') || csrfKey?.length !== 32) throw new Error('Invalid reader HTTP configuration');
  const csrf = id => createHmac('sha256', csrfKey).update(id).digest('base64url');
  const validWrite = (request, id) => request.headers.get('origin') === origin
    && request.headers.get('sec-fetch-site') !== 'cross-site' && Boolean(id)
    && matches(request.headers.get('x-reader-csrf'), csrf(id));
  const profileRoutes = createProfileRoutes({ store, identity, profiles, community, validWrite, json, securityHeaders });
  const stagingCommunity = origin === 'https://test.hs-manacost.ru'
    && (!community?.boundary || community.boundary.origin === origin && community.boundary.deployment === 'staging');
  const productionCommunity = communityProductionEnabled === true && origin === 'https://hs-manacost.ru'
    && community?.boundary?.origin === origin && community.boundary.deployment === 'production';
  if (community && !stagingCommunity && !productionCommunity) throw new Error('Community boundary invalid');
  const commentRoutes = createCommentRoutes({ community, store, identity, profiles, validWrite, json, securityHeaders });
  const communityControls = createCommunityControlRoutes({ community, store, identity, validWrite, json });
  const attachmentRoutes = createCommentAttachmentRoutes({ community, store, profiles, identity, validWrite, json, securityHeaders });
  const favoriteRoutes = createFavoriteRoutes({ community, store, profiles, identity, validWrite, json, csrf });
  const articleReactionRoutes = createArticleReactionRoutes({ community, store, profiles, identity, origin, validWrite, json, readCookie });
  let windowStart = Date.now();
  const buckets = new Map();
  /** A stored profile already has its name, so only the active subject is verified upstream. */
  async function accountReader(id, signal) {
    const session = store.getSession(id);
    if (profiles && session && profiles.row(session.userId)) {
      const verified = await verifiedWriter(store, identity, id, signal);
      if (!verified) return null;
      const row = profiles.row(verified.session.userId);
      if (row) return { session: verified.session, profile: profiles.dto(row) };
    }
    const verified = await verifiedReader(store, identity, id, signal);
    if (!verified) return null;
    return { session: verified.session, displayName: verified.profile.displayName,
      profile: profiles?.getOrCreate(verified.session.userId, verified.profile.displayName) };
  }
  const account = (id, { profile, displayName }) => ({ user: { displayName: profile?.displayName ?? displayName },
    csrfToken: csrf(id), profileUrl: identity.profileUrl ?? null, ...(profile ? { profile } : {}),
    // Private /me and /bootstrap only. Never include a reader permission in public profiles.
    ...(profile && community?.history && activityEnabled(community.history.db, profile.id) ? { activityEnabled: true } : {}),
    ...([1, 184].includes(profile?.number) ? { canDownloadCards: true } : {}) });
  async function bootstrap(url, id, signal) {
    if ([...url.searchParams.keys()].some(key => key !== 'postId') || url.searchParams.getAll('postId').length > 1) return json(400, { error: 'invalid_request' });
    const postId = url.searchParams.get('postId');
    const numericPostId = Number(postId);
    const lookup = postId !== null && Number.isSafeInteger(numericPostId) && numericPostId > 0
      && community?.favorites && community.favoriteEditorial;
    // The public editorial predicate does not depend on identity. Start it after
    // the local session gate; the session recheck below still lets logout win.
    const editorial = lookup && store.getSession(id) ? community.favoriteEditorial.get([numericPostId], signal) : null;
    editorial?.catch(() => {});
    const verified = await accountReader(id, signal);
    if (!verified) return json(401, { error: 'not_authenticated' });
    const { profile } = verified;
    if (postId === null) return json(200, account(id, verified));
    if (!editorial) return json(404, { error: 'not_found' });
    const articles = await editorial;
    const current = store.getSession(id);
    if (!current || current.userId !== verified.session.userId || current.upstreamToken !== verified.session.upstreamToken) return json(401, { error: 'not_authenticated' });
    if (articles.get(numericPostId)?.allowed !== true) return json(404, { error: 'not_found' });
    return json(200, { ...account(id, verified), favorite: { postId: numericPostId,
      saved: community.favorites.status(current.userId, profile.id, numericPostId) } });
  }
  /** A paid Reader subscription is private; provider trouble must not show ads. */
  async function adStatus(id, signal) {
    if (!store.getSession(id)) return json(200, { adFree: false });
    try {
      const verified = await verifiedWriter(store, identity, id, signal);
      if (!verified) return json(200, { adFree: true });
      const { session } = verified;
      const entitlements = await community?.entitlements?.get([session.userId], signal);
      const current = store.getSession(id);
      if (!current || current.userId !== session.userId || current.upstreamToken !== session.upstreamToken) return json(200, { adFree: true });
      // A valid unpaid result is explicit. Missing/invalid/provider-failed data
      // fails closed so a subscriber cannot receive an ad during an outage.
      return json(200, { adFree: !(entitlements instanceof Map) || !entitlements.has(session.userId)
        || entitlements.get(session.userId) === true });
    } catch { return json(200, { adFree: true }); }
  }
  async function dispatch(request) {
    const url = new URL(request.url);
    if (url.origin !== origin || url.href.length > 8192) return json(400, { error: 'invalid_request' });
    const now = Date.now();
    if (now - windowStart >= 60_000) { windowStart = now; buckets.clear(); store.cleanup(); }
    const imageUpload = request.method === 'PUT'
      && ['/reader-api/v1/comment-attachments', '/reader-api/v1/profile/avatar'].includes(url.pathname);
    const signal = AbortSignal.any([request.signal, AbortSignal.timeout(imageUpload ? 9000 : 5000)]);

    // This path is not proxied by Nginx and the BFF only binds loopback.
    if (url.pathname === '/reader-internal/metrics' && request.method === 'GET') return json(200, metrics.snapshot());
    const id = readCookie(request, SESSION_COOKIE);
    const localSession = store.getSession(id);
    // Anonymous overload must never prevent a valid reader from ending their own session.
    if (url.pathname !== '/reader-auth/logout') {
      const bucket = localSession ? csrf(id) : 'anonymous';
      if (!buckets.has(bucket) && buckets.size >= 4096) return json(503, { error: 'identity_unavailable' });
      const count = (buckets.get(bucket) ?? 0) + 1; buckets.set(bucket, count);
      if (count > (localSession ? 120 : 1000)) return new Response(null, { status: 429, headers: { ...securityHeaders, 'Retry-After': '60' } });
    }
    // A previous tab must neither read a new profile nor clear its valid cookie
    // through the shared 401 handler. Normal authentication still runs on a match.
    const expectedProfile = localSession && request.method === 'GET' && accountReads.has(url.pathname)
      ? request.headers.get('x-reader-profile') : null;
    if (expectedProfile !== null && expectedProfile !== profiles?.row(localSession.userId)?.id) {
      return json(409, { error: 'profile_changed' });
    }
    if (mcpOAuth) {
      const response = await mcpOAuth(request, url, id, signal);
      if (response) return response;
    }
    const email = url.pathname === '/reader-auth/email' && request.method === 'POST';
    if (email || (url.pathname === '/reader-auth/start' && request.method === 'GET')) {
      // Only a same-origin form may prepare a PKCE attempt. Credentials go directly to the issuer.
      if (email && (request.headers.get('origin') !== origin || request.headers.get('x-reader-email') !== '1'
        || (request.headers.has('sec-fetch-site') && request.headers.get('sec-fetch-site') !== 'same-origin')
        || [...url.searchParams.keys()].some(key => key !== 'returnTo') || (await request.text()).length)) {
        return json(403, { error: 'invalid_request' });
      }
      const methods = url.searchParams.getAll('method');
      if (url.searchParams.getAll('returnTo').length > 1 || request.headers.get('sec-fetch-site') === 'cross-site'
        || methods.length > 1 || methods.length && !['telegram', 'google', 'discord', 'yandex', 'register'].includes(methods[0])) {
        return json(400, { error: 'invalid_request' });
      }
      const browserNonce = randomBytes(32).toString('base64url');
      const attempt = store.createLoginAttempt({ returnTo: url.searchParams.get('returnTo') ?? '/account/', browserNonce,
        parentSessionId: localSession ? id : null });
      const { state, nonce, codeChallenge } = attempt;
      const response = email ? json(200, { state, nonce, codeChallenge, intent: randomBytes(32).toString('hex') }) : redirect(identity.authorizationUrl(attempt, methods[0]));
      response.headers.append('Set-Cookie', loginCookie(browserNonce));
      return response;
    }
    if (url.pathname === '/reader-auth/callback' && request.method === 'GET') {
      const state = url.searchParams.get('state') ?? '';
      if (!/^[A-Za-z0-9_-]{43}$/.test(state) || ['state', 'code', 'error', 'iss'].some(key => url.searchParams.getAll(key).length > 1)) return json(400, { error: 'invalid_request' });
      const attempt = store.consumeLoginAttempt(state, readCookie(request, ATTEMPT_COOKIE));
      let result;
      try { result = await identity.exchange(url, { ...attempt, state }, signal); }
      catch (error) {
        if (!(error instanceof ReaderAuthorizationDenied)) throw error;
        const response = redirect(attempt.returnTo); response.headers.append('Set-Cookie', loginCookie('', 0)); return response;
      }
      if (!boundedText(result?.subject, 255) || !boundedText(result?.accessToken, 16384)
        || result.refreshToken !== undefined && !boundedText(result.refreshToken, 16384)
        || !Number.isSafeInteger(result.expiresIn) || result.expiresIn < 1 || result.expiresIn > 300) {
        queueUnusedTokens(store, result, SESSION_TTL); throw new Error('Invalid identity response');
      }
      const accessTtlMs = Math.min(TTL, Math.floor(result.expiresIn * 1000));
      const ttlMs = result.refreshToken ? SESSION_TTL : accessTtlMs;
      const fields = { userId: result.subject, upstreamToken: result.accessToken, refreshToken: result.refreshToken, accessTtlMs, ttlMs };
      let session;
      try {
        signal.throwIfAborted();
        if (attempt.parentSessionId) {
          if (id !== attempt.parentSessionId) throw new ReaderValidationError('session changed during login');
          session = store.rotateSession(attempt.parentSessionId, fields);
        } else {
          if (localSession) throw new ReaderValidationError('session changed during login');
          session = store.createSession(fields);
        }
      } catch (error) {
        queueUnusedTokens(store, result, ttlMs);
        throw error;
      }
      const response = redirect(attempt.returnTo);
      response.headers.append('Set-Cookie', store.serializeCookie(session.id, ttlMs));
      response.headers.append('Set-Cookie', loginCookie('', 0));
      return response;
    }
    if (url.pathname === '/reader-api/v1/me' && request.method === 'GET') {
      const verified = await accountReader(id, signal);
      if (!verified) return json(401, { error: 'not_authenticated' });
      return json(200, account(id, verified));
    }
    if (url.pathname === '/reader-api/v1/ad-status' && request.method === 'GET') return await adStatus(id, signal);
    if (url.pathname === '/reader-api/v1/bootstrap' && request.method === 'GET') return await bootstrap(url, id, signal);
    if (url.pathname === '/reader-auth/logout' && request.method === 'POST') {
      if (!validWrite(request, id)) return json(403, { error: 'invalid_request' });
      store.revokeAndQueue(id);
      const response = new Response(null, { status: 204, headers: securityHeaders });
      response.headers.append('Set-Cookie', store.serializeCookie('', 0));
      return response;
    }
    const response = await profileRoutes(request, url, id, signal)
      ?? await attachmentRoutes(request, url, id, signal)
      ?? await communityControls(request, url, id, signal)
      ?? await favoriteRoutes(request, url, id, signal)
      ?? await articleReactionRoutes(request, url, id, signal)
      ?? await commentRoutes(request, url, id, signal) ?? json(404, { error: 'not_found' });
    // Older servers ignore the request header. A tab needs positive confirmation
    // on every private result, including a rejected cursor before restarting.
    if (expectedProfile !== null && (response.ok || response.status === 400)) {
      const owner = profiles?.row(localSession.userId)?.id;
      if (owner !== expectedProfile) return json(409, { error: 'profile_changed' });
      response.headers.set('X-Reader-Profile', owner);
    }
    return response;
  }
  return async request => {
    const startedAt = metrics.start();
    try {
      const response = await dispatch(request);
      metrics.record(new URL(request.url).pathname, response.status, startedAt);
      if (response.status === 401 && readCookie(request, SESSION_COOKIE)) response.headers.append('Set-Cookie', store.serializeCookie('', 0));
      return response;
    }
    catch (error) {
      if (error instanceof ReaderSessionEnded) {
        const response = json(401, { error: 'not_authenticated' });
        response.headers.append('Set-Cookie', store.serializeCookie('', 0)); return response;
      }
      return json(error instanceof ReaderValidationError ? 400 : 503,
      { error: error instanceof ReaderValidationError ? 'invalid_request' : 'identity_unavailable' }); }
  };
}

export async function drainRevocations(store, identity, signal = AbortSignal.timeout(5000)) {
  for (const entry of store.pendingRevocations()) {
    if (signal.aborted) break;
    try { await identity.revoke(entry.token, signal); store.completeRevocation(entry.id); } catch { break; }
  }
}
