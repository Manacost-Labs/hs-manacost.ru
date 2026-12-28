import { ReaderCommentError } from './comments-store.js';
import { verifiedReader } from './profile-http.js';
import { requireSameSession } from './community-session.js';
import { createProfileCards, ProfileCardBusyError } from './profile-card.js';
import { profileLook, visibleNick } from './profile-look.js';

const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
const UUID_VALUE = new RegExp(`^${UUID}$`, 'i');
const DECORATION_TIMEOUT_MS = 350;
const publicRoute = new RegExp(`^/reader-api/v1/readers/(${UUID})(/avatar)?$`, 'i');
const numberRoute = /^\/reader-api\/v1\/readers\/([1-9][0-9]{0,9})(\/avatar|\/card\.jpg)?$/;
const publicNumber = value => Number.isSafeInteger(value) && value > 0 ? value : null;
/** Wire form of the public address: WordPress forwards it to /account/id<number>/. Legacy UUID links still resolve for profiles without a number. */
const profileUrl = author => publicNumber(author.number) ? `/user/${author.number}/` : `/account/?reader=${author.id}`;
const commentRoute = new RegExp(`^/reader-api/v1/comments/(${UUID})$`, 'i');
const fail = (status, code) => { throw new ReaderCommentError(status, code); };

async function input(request, keys) {
  if (!/^application\/json(?:;|$)/i.test(request.headers.get('content-type') ?? '')) fail(400, 'invalid_input');
  const text = await request.text();
  if (Buffer.byteLength(text) > 4096) fail(413, 'request_too_large');
  let body; try { body = JSON.parse(text); } catch { fail(400, 'invalid_input'); }
  const candidates = Array.isArray(keys[0]) ? keys : [keys];
  if (!body || Object.getPrototypeOf(body) !== Object.prototype || !candidates.some(candidate => Object.keys(body).length === candidate.length
    && candidate.every(key => Object.hasOwn(body, key)))) fail(400, 'invalid_input');
  return body;
}

function attachmentDTO(item) {
  const attachment = item?.attachment;
  if (!attachment || !UUID_VALUE.test(attachment.id) || !Number.isSafeInteger(attachment.width)
    || !Number.isSafeInteger(attachment.height) || attachment.width < 1 || attachment.height < 1
    || attachment.width > 1600 || attachment.height > 1600) return null;
  return { ...attachment, url: `/reader-api/v1/comments/${item.id}/attachment` };
}

/** Public DTO decoration never changes authorization and never exposes upstream subjects. */
function authorDTO(author, paid, pending = false, includeSocials = false, administrator = false, authors = new Set()) {
  if (!author) return null;
  const dto = { id: author.id, number: publicNumber(author.number), name: author.name, bio: author.bio, favoriteClass: author.favoriteClass,
    avatarVersion: pending ? null : author.avatarVersion,
    avatarUrl: !pending && author.avatarVersion ? `/reader-api/v1/readers/${author.id}/avatar?v=${author.avatarVersion}` : null,
    profileUrl: pending ? null : profileUrl(author), paidSubscriber: !pending && paid === true,
    hasTwitch: !pending && typeof author.twitchUrl === 'string',
    hasYoutube: !pending && typeof author.youtubeUrl === 'string', administrator: !pending && administrator === true,
    siteAuthor: !pending && authors.has(author.number) };
  if (!pending && author.look) {
    const { nick, title, frame } = profileLook(author.look);
    Object.assign(dto, { nick: visibleNick(nick, paid === true || administrator === true), title, frame });
  }
  // Social links are consented profile data. They belong on the public profile,
  // never on every thread response.
  if (includeSocials) {
    dto.twitchUrl = author.twitchUrl ?? null;
    dto.youtubeUrl = author.youtubeUrl ?? null;
  }
  return dto;
}

function commentDTO(item, paid = false, administrator = false, authors = undefined) {
  return { ...item, attachment: attachmentDTO(item),
    author: authorDTO(item.author, paid, item.status === 'pending', false, administrator, authors) };
}

export function createCommentRoutes({ community, store, profiles, identity, validWrite, json, securityHeaders, profileCards = createProfileCards({ db: profiles?.db }) }) {
  const cards = profileCards;
  if (!community) return async () => null;
  const { comments, editorial, siteAuthors, paidMarks = community.entitlements, administratorMarks = community.permissions } = community;

  async function allowed(postId, signal) {
    const result = await editorial.get([postId], signal);
    signal.throwIfAborted();
    if (result.get(postId)?.allowed !== true) fail(404, 'not_found');
  }

  async function paidFor(ids, signal) {
    if (!ids.length) return new Map();
    const subjects = comments.subjectsForProfiles([...new Set(ids)]);
    try {
      const result = await paidMarks.get([...new Set(subjects.values())], AbortSignal.any([signal, AbortSignal.timeout(DECORATION_TIMEOUT_MS)]));
      return new Map([...subjects].map(([id, subject]) => [id, result.get(subject) === true]));
    } catch { return new Map(); }
  }

  async function adminsFor(ids, signal) {
    if (!ids.length || !administratorMarks) return new Map();
    const subjects = comments.subjectsForProfiles([...new Set(ids)]);
    try {
      const result = await administratorMarks.get([...new Set(subjects.values())], AbortSignal.any([signal, AbortSignal.timeout(DECORATION_TIMEOUT_MS)]));
      return new Map([...subjects].map(([id, subject]) => [id, result.get(subject) === true]));
    } catch { return new Map(); }
  }

  const authorsNow = async signal => siteAuthors ? siteAuthors.get(AbortSignal.any([signal, AbortSignal.timeout(DECORATION_TIMEOUT_MS)])) : undefined;

  async function reader(id, signal) {
    const verified = await verifiedReader(store, identity, id, signal);
    if (!verified) fail(401, 'not_authenticated');
    requireSameSession(store, id, verified.session, signal);
    profiles.getOrCreate(verified.session.userId, verified.profile.displayName);
    return verified.session;
  }

  async function publicProfile(request, url, match, signal) {
    const profileId = match[1]; const avatar = Boolean(match[2]);
    if (request.method !== 'GET') return null;
    if ([...url.searchParams.keys()].some(key => key !== 'v') || url.searchParams.getAll('v').length > 1) fail(400, 'invalid_input');
    const profile = comments.publicProfile(profileId);
    if (!profile) fail(404, 'not_found');
    const ids = comments.postIdsForProfile(profileId);
    if (!ids.length) fail(404, 'not_found');
    const [paid, articles, admins, authors] = await Promise.all([
      avatar ? new Map() : paidFor([profileId], signal),
      editorial.get(ids, signal),
      avatar ? new Map() : adminsFor([profileId], signal),
      avatar ? undefined : authorsNow(signal),
    ]);
    signal.throwIfAborted();
    if (!ids.some(id => articles.get(id)?.allowed === true)) fail(404, 'not_found');
    // Re-read after awaits: erasure/takedown must win over an in-flight public response.
    const current = comments.publicProfile(profileId);
    if (!current || !comments.postIdsForProfile(profileId).some(id => articles.get(id)?.allowed === true)) fail(404, 'not_found');
    if (!avatar) return json(200, { profile: authorDTO(current, paid.get(profileId), false, true, admins.get(profileId), authors) });
    const version = url.searchParams.get('v');
    if (typeof version !== 'string' || !/^[A-Za-z0-9_-]{32}$/.test(version)) fail(404, 'not_found');
    const bytes = comments.publicAvatar(profileId, version);
    return bytes ? new Response(bytes, { headers: { ...securityHeaders, 'Content-Type': 'image/webp' } }) : json(404, { error: 'not_found' });
  }

  /**
   * Every reader profile is public at /account/id<number>/. The page shows the live
   * profile the reader edits in the account; a comment ban hides it.
   */
  async function numberedProfile(request, url, match, signal) {
    if (request.method !== 'GET') return null;
    if ([...url.searchParams.keys()].some(key => key !== 'v') || url.searchParams.getAll('v').length > 1) fail(400, 'invalid_input');
    const number = Number(match[1]); const avatar = match[2] === '/avatar'; const card = match[2] === '/card.jpg';
    const visible = () => { const row = profiles.publicByNumber(number); return row && !comments.bans.isBlocked(row.subject) ? row : null; };
    const row = visible();
    if (!row) fail(404, 'not_found');
    if (card) {
      if (url.search) fail(400, 'invalid_input');
      let image;
      try {
        image = await cards.get({ number, name: row.display_name, favoriteClass: row.favorite_class, avatarVersion: row.avatar_version,
          avatar: row.avatar_version ? profiles.publicAvatar(number, row.avatar_version) : null, comments: comments.publishedCount(row.id) });
      } catch (error) {
        if (error instanceof ProfileCardBusyError) return new Response(null, { status: 503, headers: { ...securityHeaders, 'Retry-After': '5' } });
        throw error;
      }
      // A ban issued while the card waited for its render still wins.
      if (!visible()) fail(404, 'not_found');
      // Public, cookie-free image: link previews may cache it briefly.
      const { Pragma: _pragma, ...headers } = securityHeaders;
      return new Response(image, { headers: { ...headers, 'Cache-Control': 'public, max-age=600', 'Content-Type': 'image/jpeg' } });
    }
    if (avatar) {
      const bytes = profiles.publicAvatar(number, url.searchParams.get('v'));
      return bytes ? new Response(bytes, { headers: { ...securityHeaders, 'Content-Type': 'image/webp' } }) : json(404, { error: 'not_found' });
    }
    const recent = comments.publicRecent(row.id, { limit: 10 });
    const postIds = [...new Set(recent.map(item => item.postId))];
    // The feed is optional: an editorial outage leaves the profile itself up.
    const articles = postIds.length ? editorial.get(postIds, signal).catch(() => null) : Promise.resolve(new Map());
    const [paid, admins, authors, located] = await Promise.all([paidFor([row.id], signal), adminsFor([row.id], signal), authorsNow(signal), articles]);
    signal.throwIfAborted();
    // Re-read after awaits so a ban or edit made meanwhile wins.
    const current = visible();
    if (!current) fail(404, 'not_found');
    const stillPublished = new Set(comments.publicRecent(current.id, { limit: 10 }).map(item => item.id));
    const feed = located && recent.flatMap(item => {
      const article = located.get(item.postId);
      return article?.allowed === true && stillPublished.has(item.id) ? [{ ...item, title: article.title, path: article.path }] : [];
    });
    const author = { id: current.id, number: current.public_number, name: current.display_name, bio: current.bio,
      favoriteClass: current.favorite_class, avatarVersion: current.avatar_version, twitchUrl: current.twitch_url, youtubeUrl: current.youtube_url };
    const dto = authorDTO(author, paid.get(current.id), false, true, admins.get(current.id), authors);
    dto.avatarUrl = current.avatar_version ? `/reader-api/v1/readers/${number}/avatar?v=${current.avatar_version}` : null;
    const look = profileLook(current);
    look.nick = visibleNick(look.nick, dto.paidSubscriber || dto.administrator);
    return json(200, { profile: { ...dto, ...look, comments: comments.publishedCount(current.id) }, ...(feed ? { recent: feed } : {}) });
  }

  async function thread(request, url, postId, id, signal) {
    if (!Number.isSafeInteger(postId) || postId < 1) fail(400, 'invalid_input');
    if (request.method === 'POST') {
      if (!store.getSession(id)) fail(401, 'not_authenticated');
      if (!validWrite(request, id)) fail(403, 'invalid_request');
      const body = await input(request, ['body', 'parentId', 'operationId', 'profileVersion', 'attachmentId']);
      // Editorial permission and identity verification do not depend on one
      // another. Start both after the local CSRF/session gate, then recheck the
      // session below before mutating so a logout or token rotation still wins.
      const [, session] = await Promise.all([allowed(postId, signal), reader(id, signal)]);
      requireSameSession(store, id, session, signal);
      signal.throwIfAborted();
      const comment = comments.submit(session.userId, { postId, ...body });
      return json(201, { comment: { ...commentDTO(comment), reactions: comments.reactions.summaries([comment.id]).get(comment.id) } });
    }
    if (request.method !== 'GET') return null;
    if ([...url.searchParams.keys()].some(key => key !== 'cursor') || url.searchParams.getAll('cursor').length > 1) fail(400, 'invalid_input');
    // New comments publish immediately, so the public thread has no private
    // viewer rows to resolve. Never put the public list behind HearthPulse.
    const options = { cursor: url.searchParams.get('cursor'), viewerSubject: null };
    const initial = comments.list(postId, options);
    const authorIds = initial.items.filter(item => item.status === 'published').map(item => item.author?.id).filter(Boolean);
    const [paid, admins, authors] = await Promise.all([
      paidFor(authorIds, signal), adminsFor(authorIds, signal), authorsNow(signal),
      allowed(postId, signal),
    ]);
    const result = comments.list(postId, options);
    // Counts are public. A viewer's selected reaction is private and is loaded
    // separately only after the Reader session has been verified.
    const reactions = comments.reactions.summaries(result.items.map(item => item.id));
    return json(200, { ...result, items: result.items.map(item => commentDTO({ ...item,
      reactions: reactions.get(item.id) }, paid.get(item.author?.id), admins.get(item.author?.id), authors)) });
  }

  // Private account summary: only articles that are still public are listed.
  async function activity(url, id, signal) {
    if (url.search) fail(400, 'invalid_input');
    if (!store.getSession(id)) fail(401, 'not_authenticated');
    const session = await reader(id, signal);
    const own = comments.activity(session.userId, { limit: 10 });
    const ids = [...new Set([...own.comments, ...own.replies].map(item => item.postId))];
    const articles = ids.length ? await editorial.get(ids, signal) : new Map();
    signal.throwIfAborted();
    requireSameSession(store, id, session, signal);
    const located = item => {
      const article = articles.get(item.postId);
      return article?.allowed === true ? [{ ...item, title: article.title, path: article.path }] : [];
    };
    return json(200, { totals: own.totals, comments: own.comments.flatMap(located), replies: own.replies.flatMap(located) });
  }

  return async (request, url, id, signal) => {
    const publicMatch = url.pathname.match(publicRoute);
    const numberMatch = url.pathname.match(numberRoute);
    const threadMatch = url.pathname.match(/^\/reader-api\/v1\/threads\/([1-9][0-9]{0,15})\/comments$/);
    const removeMatch = url.pathname.match(commentRoute);
    const exportRoute = url.pathname === '/reader-api/v1/community/export';
    const eraseRoute = url.pathname === '/reader-api/v1/community/profile';
    const activityRoute = url.pathname === '/reader-api/v1/community/activity';
    if (!publicMatch && !numberMatch && !threadMatch && !removeMatch && !exportRoute && !eraseRoute && !activityRoute) return null;
    try {
      if (publicMatch) return await publicProfile(request, url, publicMatch, signal);
      if (numberMatch) return await numberedProfile(request, url, numberMatch, signal);
      if (activityRoute) return request.method === 'GET' ? await activity(url, id, signal) : null;
      if (threadMatch) return await thread(request, url, Number(threadMatch[1]), id, signal);
      if (eraseRoute && request.method === 'PUT') {
        if (!store.getSession(id)) fail(401, 'not_authenticated');
        if (!validWrite(request, id)) fail(403, 'invalid_request');
        if (url.search) fail(400, 'invalid_input');
        const body = await input(request, [['profileVersion'], ['profileVersion', 'publicConsent']]);
        const subject = store.getSession(id).userId;
        const profile = profiles.getOrCreate(subject);
        const ids = comments.postIdsForProfile(profile.id);
        if (!ids.length) fail(404, 'public_profile_not_found');
        const articles = await editorial.get(ids, signal);
        const session = await reader(id, signal);
        signal.throwIfAborted();
        if (session.userId !== subject) fail(401, 'not_authenticated');
        if (!comments.postIdsForProfile(profile.id).some(postId => articles.get(postId)?.allowed === true)) fail(404, 'public_profile_not_found');
        comments.refreshProfile(subject, body);
        return json(200, { profile: profiles.getOrCreate(subject) });
      }
      if (request.method !== (exportRoute ? 'GET' : 'DELETE')) return null;
      if (!store.getSession(id)) fail(401, 'not_authenticated');
      if (!exportRoute && !validWrite(request, id)) fail(403, 'invalid_request');
      if (exportRoute) {
        if ([...url.searchParams.keys()].some(key => key !== 'cursor') || url.searchParams.getAll('cursor').length > 1) fail(400, 'invalid_input');
        const session = await reader(id, signal);
        return json(200, { ...comments.ownExport(session.userId, { cursor: url.searchParams.get('cursor'), limit: 100 }), reactions: comments.reactions.ownExport(session.userId).items,
          articleReactions: comments.articleReactions.ownExport(profiles.getOrCreate(session.userId).id) });
      }
      const body = await input(request, eraseRoute ? ['profileId', 'confirm'] : ['version']);
      const session = await reader(id, signal);
      signal.throwIfAborted();
      if (removeMatch) return json(200, comments.remove(session.userId, removeMatch[1], body));
      if (body.confirm !== 'erase-community' || body.profileId !== profiles.getOrCreate(session.userId).id) fail(400, 'invalid_input');
      return json(200, comments.erase(session.userId));
    } catch (error) {
      if (!(error instanceof ReaderCommentError)) return json(503, { error: 'comments_unavailable' });
      const response = json(error.status, { error: error.code });
      if (error.status === 429) response.headers.set('Retry-After', '60');
      return response;
    }
  };
}
